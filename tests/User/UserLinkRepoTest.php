<?php
namespace Tests\User;

// tests/User/UserLinkRepoTest.php — #135 task 1: the user_links peer
// table's repo contract. A link row pairs two users rows directly
// (structural link + union, no merging); canonical storage is
// user_a = min(id), user_b = max(id) so the pair is symmetric with
// exactly one row, enforced by the user_links_pair_uniq unique index.
// The scratch DB is built fresh under testenv/run/ (gitignored) via
// EnvStore::dbPath(), same recipe as tests/Settings/MinAccessTest.php;
// migrations run inside the test (user_links included), the dev sqlite
// is never touched. All tests share the class-level fixture: user ids
// are assigned by flush order (alice 1 .. hank 8) and every test uses
// the EM's identity map, so assertSame pins "the same row" exactly.
// Tests run in declaration order (PHPUnit default): the partnersOf
// test relies on the alice-dave row created by the canonical-ordering
// test being dave's oldest link row.

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\YamlFile;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use library\testenv\EnvStore;
use library\user\DoctrineUserLinkRepo;
use library\user\UserLinkRepo;
use lolbot\entities\Network;
use lolbot\entities\User;
use lolbot\entities\UserLink;
use PHPUnit\Framework\TestCase;

class UserLinkRepoTest extends TestCase
{
    private const PROFILE = 'userlink_test';

    private static EntityManager $em;
    private static UserLinkRepo $links;

    /** @var array<string, User> */
    private static array $users = [];

    public static function setUpBeforeClass(): void
    {
        EnvStore::wipe(self::PROFILE);
        $root = dirname(__DIR__, 2);
        // keep in sync with bootstrap.php: script entities live in separate
        // dirs so the script files are not autoloaded at the wrong time
        $paths = [
            $root . '/entities',
            $root . '/scripts/linktitles/entities',
            $root . '/scripts/weather/entities',
            $root . '/scripts/lastfm/entities',
            $root . '/scripts/remindme/entities',
        ];
        $ormConfig = ORMSetup::createAttributeMetadataConfiguration($paths, true);
        $conn = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'path' => EnvStore::dbPath(self::PROFILE),
        ], $ormConfig);
        if ($conn->getDatabasePlatform()::class === SqlitePlatform::class) {
            $conn->executeStatement('PRAGMA foreign_keys=ON');
        }
        self::$em = new EntityManager($conn, $ormConfig);

        $df = DependencyFactory::fromEntityManager(
            new YamlFile($root . '/migrations.yml'),
            new ExistingEntityManager(self::$em)
        );
        $df->getMetadataStorage()->ensureInitialized();
        $plan = $df->getMigrationPlanCalculator()->getPlanUntilVersion(
            $df->getVersionAliasResolver()->resolveVersionAlias('latest')
        );
        $df->getMigrator()->migrate($plan, new MigratorConfiguration());

        // the #135 world: two networks, eight account rows to pair
        // across them. Persist order fixes the ids (alice 1 .. hank 8)
        // so canonical min/max ordering is observable in every test.
        $netA = new Network();
        $netA->name = 'userlink-net-a';
        self::$em->persist($netA);
        $netB = new Network();
        $netB->name = 'userlink-net-b';
        self::$em->persist($netB);
        self::$em->flush();

        foreach (['alice', 'bob', 'carol', 'dave', 'erin', 'frank', 'gina', 'hank'] as $i => $name) {
            $u = new User();
            $u->network_id = $i < 4 ? $netA->id : $netB->id;
            $u->name = $name;
            $u->nameLowered = $name;
            self::$em->persist($u);
            self::$users[$name] = $u;
        }
        self::$em->flush();

        self::$links = new DoctrineUserLinkRepo(self::$em);
    }

    public function testLinkStoresTheCanonicalPairOrder(): void
    {
        // caller passes the ids high-low; the row must be stored
        // low-high (user_a = min, user_b = max) so the pair key is
        // symmetric no matter which side initiated
        $row = self::$links->link(self::$users['dave']->id, self::$users['alice']->id, 'pairing-test');
        $this->assertInstanceOf(UserLink::class, $row);
        $this->assertSame(self::$users['alice']->id, $row->user_a);
        $this->assertSame(self::$users['dave']->id, $row->user_b);
        // a freshly created row carries its audit fields
        $this->assertSame('pairing-test', $row->createdBy);
        $this->assertNotNull($row->created);
    }

    public function testDuplicateLinkInEitherOrderReturnsTheExistingRow(): void
    {
        // first request arrives reversed from canonical
        $first = self::$links->link(self::$users['carol']->id, self::$users['bob']->id, 'cli');
        $this->assertInstanceOf(UserLink::class, $first);
        // second request arrives in canonical order: same row back,
        // never a second one
        $again = self::$links->link(self::$users['bob']->id, self::$users['carol']->id, 'cli');
        $this->assertSame($first, $again);
        $this->assertSame(1, self::$em->getRepository(UserLink::class)->count([
            'user_a' => self::$users['bob']->id,
            'user_b' => self::$users['carol']->id,
        ]));

        // mirror direction: the FIRST request is already canonical, the
        // duplicate arrives reversed
        $third = self::$links->link(self::$users['gina']->id, self::$users['hank']->id, 'pairing-test');
        $this->assertInstanceOf(UserLink::class, $third);
        $fourth = self::$links->link(self::$users['hank']->id, self::$users['gina']->id, 'pairing-test');
        $this->assertSame($third, $fourth);
        $this->assertSame(1, self::$em->getRepository(UserLink::class)->count([
            'user_a' => self::$users['gina']->id,
            'user_b' => self::$users['hank']->id,
        ]));
    }

    public function testAreLinkedAnswersForBothOrders(): void
    {
        // an unlinked pair reads false from either side
        $this->assertFalse(self::$links->areLinked(self::$users['frank']->id, self::$users['erin']->id));
        $this->assertFalse(self::$links->areLinked(self::$users['erin']->id, self::$users['frank']->id));

        self::$links->link(self::$users['frank']->id, self::$users['erin']->id, 'pairing-test');

        // the linked pair reads true from either side
        $this->assertTrue(self::$links->areLinked(self::$users['frank']->id, self::$users['erin']->id));
        $this->assertTrue(self::$links->areLinked(self::$users['erin']->id, self::$users['frank']->id));
    }

    public function testUnlinkIsIdempotentAndFlipsAreLinked(): void
    {
        self::$links->link(self::$users['alice']->id, self::$users['erin']->id, 'pairing-test');
        $this->assertTrue(self::$links->areLinked(self::$users['alice']->id, self::$users['erin']->id));

        // unlink accepts either order; the link is gone immediately
        self::$links->unlink(self::$users['erin']->id, self::$users['alice']->id);
        $this->assertFalse(self::$links->areLinked(self::$users['alice']->id, self::$users['erin']->id));
        $this->assertFalse(self::$links->areLinked(self::$users['erin']->id, self::$users['alice']->id));

        // repeated unlink calls in both orders are no-ops, not errors
        self::$links->unlink(self::$users['erin']->id, self::$users['alice']->id);
        self::$links->unlink(self::$users['alice']->id, self::$users['erin']->id);
        $this->assertSame(0, self::$em->getRepository(UserLink::class)->count([
            'user_a' => self::$users['alice']->id,
            'user_b' => self::$users['erin']->id,
        ]));
    }

    public function testPartnersOfOrdersByLinkRowIdAndExcludesSelf(): void
    {
        $dave = self::$users['dave'];

        // alice is dave's oldest partner (row created by the
        // canonical-ordering test above); the three below are created
        // here in this order. dave sits on the min side of two rows and
        // the max side of one, so both sides of the row lookup are
        // exercised.
        self::$links->link($dave->id, self::$users['gina']->id, 'pairing-test');
        self::$links->link($dave->id, self::$users['bob']->id, 'pairing-test');
        self::$links->link(self::$users['hank']->id, $dave->id, 'pairing-test');
        // a link dave is not part of must not leak into his partners
        self::$links->link(self::$users['erin']->id, self::$users['carol']->id, 'pairing-test');

        $partners = self::$links->partnersOf($dave->id);
        $this->assertSame(
            [self::$users['alice'], self::$users['gina'], self::$users['bob'], self::$users['hank']],
            $partners,
        );
        foreach ($partners as $partner) {
            $this->assertInstanceOf(User::class, $partner);
        }
        // a row's own user never appears as its own partner
        $this->assertNotContains($dave, $partners);
    }

    public function testSelfLinkIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('self-link');
        try {
            self::$links->link(self::$users['carol']->id, self::$users['carol']->id, 'pairing-test');
        } finally {
            // refused means refused: not even a degenerate (x, x) row
            $this->assertSame(0, self::$em->getRepository(UserLink::class)->count([
                'user_a' => self::$users['carol']->id,
                'user_b' => self::$users['carol']->id,
            ]));
        }
    }
}
