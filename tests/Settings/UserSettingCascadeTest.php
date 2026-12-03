<?php
namespace Tests\Settings;

// tests/Settings/UserSettingCascadeTest.php — #135 task 2: user-tier
// setting reads cascade across linked identities. Resolution: local
// row first, then direct partners in link-creation order (ascending
// user_links.id), first partner WITH a row for the key wins, then the
// definition default (spec §Link semantics). A local .set always
// overrides. Adapter-backed settings never cascade (adapters own
// their storage — local account only). Scratch testenv DB via
// EnvStore, same recipe as tests/User/UserLinkRepoTest.php; the same
// profile is shared with LinkedFlagUnionTest — each class wipes and
// seeds its own world in setUpBeforeClass so neither depends on run
// order. Tests run in declaration order (PHPUnit default).

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\YamlFile;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use library\settings\Setting;
use library\settings\SettingsRegistry;
use library\settings\SettingsStore;
use library\settings\SettingStorage;
use library\testenv\EnvStore;
use library\user\DoctrineUserLinkRepo;
use lolbot\entities\Network;
use lolbot\entities\User as UserEntity;
use lolbot\entities\UserSetting;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../vendor/autoload.php';

/**
 * Recording fake for adapter-backed settings: get() returns $getValue
 * (null models the adapter's NOT_FOUND sentinel), set()/clear() record
 * their calls. get calls are recorded too so tests can pin WHICH user
 * the adapter was asked about.
 */
class CascadeFakeStorage implements SettingStorage
{
    /** @var list<array<string, mixed>> */
    public array $getCalls = [];
    /** @var list<array<string, mixed>> */
    public array $setCalls = [];
    /** @var list<array<string, mixed>> */
    public array $clearCalls = [];

    public function __construct(private mixed $getValue = null)
    {
    }

    public function get(string $name, ?int $networkId = null, ?int $channelId = null, ?int $userId = null): mixed
    {
        $this->getCalls[] = [
            'name' => $name, 'networkId' => $networkId,
            'channelId' => $channelId, 'userId' => $userId,
        ];
        return $this->getValue;
    }

    public function set(string $name, mixed $value, ?int $networkId = null, ?int $channelId = null, ?int $userId = null): void
    {
        $this->setCalls[] = [
            'name' => $name, 'value' => $value,
            'networkId' => $networkId, 'channelId' => $channelId, 'userId' => $userId,
        ];
    }

    public function clear(string $name, ?int $networkId = null, ?int $channelId = null, ?int $userId = null): void
    {
        $this->clearCalls[] = [
            'name' => $name,
            'networkId' => $networkId, 'channelId' => $channelId, 'userId' => $userId,
        ];
    }
}

class UserSettingCascadeTest extends TestCase
{
    private const PROFILE = 'linkunion_test';

    private static EntityManager $em;
    private static UserEntity $u;
    private static UserEntity $pOld;
    private static UserEntity $pNew;
    private static UserEntity $pLate;
    private static UserEntity $solo;
    private static DoctrineUserLinkRepo $links;

    private SettingsStore $store;
    private CascadeFakeStorage $fake;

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

        // the #135 world: u (the reader) with three partners. Persist
        // order fixes ids: pOld 1, pNew 2, u 3, solo 4, pLate 5 — so u
        // sits on the MAX side of the pOld/pNew pair rows and the MIN
        // side of the pLate pair row, covering both storage directions
        // of the canonical (min, max) link rows.
        $net = new Network();
        $net->name = 'casc-net';
        self::$em->persist($net);
        self::$em->flush();
        foreach (['pOld' => 'pold', 'pNew' => 'pnew', 'u' => 'reader', 'solo' => 'solo', 'pLate' => 'plate'] as $name => $lowered) {
            $user = new UserEntity();
            $user->network_id = $net->id;
            $user->name = $name;
            $user->nameLowered = $lowered;
            self::$em->persist($user);
        }
        self::$em->flush();
        $byName = [];
        foreach (self::$em->getRepository(UserEntity::class)->findAll() as $user) {
            $byName[$user->name] = $user;
        }
        self::$pOld = $byName['pOld'];
        self::$pNew = $byName['pNew'];
        self::$u = $byName['u'];
        self::$solo = $byName['solo'];
        self::$pLate = $byName['pLate'];

        self::$links = new DoctrineUserLinkRepo(self::$em);
        // link-creation order (ascending link row id): pOld, pNew, pLate
        self::$links->link(self::$u->id, self::$pOld->id, 'cascade-test');
        self::$links->link(self::$u->id, self::$pNew->id, 'cascade-test');
        self::$links->link(self::$u->id, self::$pLate->id, 'cascade-test');
    }

    protected function setUp(): void
    {
        // 'casc.' prefix keeps these fixtures clear of anything the lazy
        // attribute scan picks up from other test files' fixtures.
        SettingsRegistry::reset();
        SettingsRegistry::define(new Setting('casc.plain', type: 'string', default: 'fallback', scope: 'account'));
        SettingsRegistry::define(new Setting('casc.adapted', type: 'string', default: 'fallback', scope: 'account'));
        $this->fake = new CascadeFakeStorage();
        SettingsRegistry::attachStorage('casc.adapted', $this->fake);

        // every test starts from empty settings tables (clear first so
        // the identity map never serves a row the DELETE just removed)
        self::$em->clear();
        self::$em->getConnection()->executeStatement('DELETE FROM user_settings');

        $this->store = new SettingsStore(self::$em);
    }

    protected function tearDown(): void
    {
        SettingsRegistry::reset();
    }

    public function test_local_row_always_wins(): void
    {
        // a .set on the local row overrides anything partners carry
        $this->store->setUserSetting(self::$u->id, 'casc.plain', 'mine');
        $this->store->setUserSetting(self::$pOld->id, 'casc.plain', 'theirs');
        $got = $this->store->getUserSetting(self::$u->id, 'casc.plain');
        $this->assertSame(['value' => 'mine', 'source' => 'user'], $got);
    }

    public function test_unlinked_user_reads_are_byte_identical(): void
    {
        // no links, local row: the exact pre-#135 shape
        $this->store->setUserSetting(self::$solo->id, 'casc.plain', 'mine');
        $got = $this->store->getUserSetting(self::$solo->id, 'casc.plain');
        $this->assertSame(['value' => 'mine', 'source' => 'user'], $got);
        // no links, no row: the definition default
        $this->store->clearUserSetting(self::$solo->id, 'casc.plain');
        $got = $this->store->getUserSetting(self::$solo->id, 'casc.plain');
        $this->assertSame(['value' => 'fallback', 'source' => 'default'], $got);
    }

    public function test_cascade_follows_link_creation_order(): void
    {
        // all three partners carry rows; the OLDEST link row's partner
        // (pOld — u sits on the max side of that pair row) wins
        $this->store->setUserSetting(self::$pOld->id, 'casc.plain', 'older');
        $this->store->setUserSetting(self::$pNew->id, 'casc.plain', 'newer');
        $this->store->setUserSetting(self::$pLate->id, 'casc.plain', 'latest');
        $got = $this->store->getUserSetting(self::$u->id, 'casc.plain');
        $this->assertSame(['value' => 'older', 'source' => 'user (linked)'], $got);
    }

    public function test_first_partner_with_a_row_wins(): void
    {
        // pOld and pNew (older links) carry no row; the first partner
        // WITH a row is pLate — found from the min side of its pair row
        $this->store->setUserSetting(self::$pLate->id, 'casc.plain', 'latest');
        $got = $this->store->getUserSetting(self::$u->id, 'casc.plain');
        $this->assertSame(['value' => 'latest', 'source' => 'user (linked)'], $got);
    }

    public function test_no_row_anywhere_falls_to_default(): void
    {
        // linked, but neither u nor any partner has a row for the key
        $got = $this->store->getUserSetting(self::$u->id, 'casc.plain');
        $this->assertSame(['value' => 'fallback', 'source' => 'default'], $got);
    }

    public function test_unlink_stops_the_cascade_immediately(): void
    {
        // the only partner with a row is pOld; unlink either side and
        // the very next read resolves to the default
        $this->store->setUserSetting(self::$pOld->id, 'casc.plain', 'older');
        $got = $this->store->getUserSetting(self::$u->id, 'casc.plain');
        $this->assertSame(['value' => 'older', 'source' => 'user (linked)'], $got);

        self::$links->unlink(self::$u->id, self::$pOld->id);

        $got = $this->store->getUserSetting(self::$u->id, 'casc.plain');
        $this->assertSame(['value' => 'fallback', 'source' => 'default'], $got);
    }

    public function test_adapter_backed_settings_do_not_cascade(): void
    {
        // adapters own their storage entirely: a partner's row must be
        // invisible — the adapter is asked about the LOCAL account and
        // its null (NOT_FOUND) falls straight to the default. The
        // partner row is seeded directly through the EM because the
        // store itself would route a setUserSetting to the adapter;
        // if the cascade ever ran for adapter-backed keys this row
        // would surface instead of the default.
        $row = new UserSetting();
        $row->user_id = self::$pOld->id;
        $row->settingKey = 'casc.adapted';
        $row->value = 'partnerrow';
        self::$em->persist($row);
        self::$em->flush();
        $got = $this->store->getUserSetting(self::$u->id, 'casc.adapted');
        $this->assertSame(['value' => 'fallback', 'source' => 'default'], $got);
        // pin that the adapter path was actually taken with u's id
        $this->assertSame([[
            'name' => 'casc.adapted', 'networkId' => null,
            'channelId' => null, 'userId' => self::$u->id,
        ]], $this->fake->getCalls);
    }
}
