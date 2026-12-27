<?php

namespace Tests\User;

// tests/User/UserAttributeCliTest.php — user attribute admin commands
// (user:hostmask_add / user:hostmask_del / user:hostmask_list /
// user:paranoid / user:pass) driven through StringInput exactly like
// UserFlagsCliTest/UserLifecycleCliTest so arguments tokenize the way
// the real command line does.
//
// The scratch DB is built under testenv/run/ (gitignored) via
// EnvStore::dbPath with REAL migrations, the same recipe as
// UserLinkRepoTest/UserLifecycleCliTest — not the ConfigTestCase
// in-memory SchemaTool schema: user:hostmask_del's removal proof
// wants the same real table shapes the migrations define, and the
// association-less entities cannot give SchemaTool any FK to build.
// SQLite only enforces those FKs with PRAGMA foreign_keys=ON, set
// right after connect.
//
// Every test starts from an empty user world (setUp DELETEs users,
// which cascades the dependent rows through the migration FKs; no
// test here seeds Bots, so no Bots cleanup is needed). Tests run in
// declaration order (PHPUnit default) but rely on nothing from a
// previous test.

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\YamlFile;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use library\testenv\EnvStore;
use library\user\DoctrineUserRepo;
use library\user\engines\ManualEngine;
use lolbot\entities\Network;
use lolbot\entities\User;
use lolbot\entities\UserHostmask;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__ . '/../../vendor/autoload.php';

class UserAttributeCliTest extends TestCase
{
    private const PROFILE = 'userattr_test';

    private static EntityManager $em;
    private static int $scratchNetId;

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
            // the hostmask removal proof rides on the migrations' real
            // table shapes, which SQLite only enforces FKs on with the
            // pragma on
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

        $scratch = new Network();
        $scratch->name = 'ScratchNet';
        self::$em->persist($scratch);
        self::$em->flush();
        self::$scratchNetId = $scratch->id;
    }

    protected function setUp(): void
    {
        // clear first so the identity map never serves a row the DELETEs
        // are about to remove; deleting users cascades every dependent
        // row (hostmasks included) through the migration FKs
        self::$em->clear();
        self::$em->getConnection()->executeStatement('DELETE FROM users');
    }

    /**
     * Run the command with a real tokenized command line (including the
     * command name, consumed by the synthetic 'command' argument exactly
     * like the application does).
     *
     * @return array{0: int, 1: string} exit code and output
     */
    private function runCli(string $commandLine, Command $command): array
    {
        $GLOBALS['entityManager'] = self::$em;
        $command->setApplication(new Application('test'));
        $output = new BufferedOutput();
        $code = $command->run(new StringInput($commandLine), $output);
        return [$code, $output->fetch()];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runHostmaskAdd(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_hostmask_add());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runHostmaskDel(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_hostmask_del());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runHostmaskList(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_hostmask_list());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runParanoid(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_paranoid());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runPass(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_pass());
    }

    /**
     * @param list<string> $flags
     */
    private function makeUser(int $netId, string $name, array $flags = []): User
    {
        $user = new User();
        $user->network_id = $netId;
        $user->name = $name;
        $user->nameLowered = mb_strtolower($name);
        $user->flags = $flags;
        self::$em->persist($user);
        self::$em->flush();
        return $user;
    }

    /**
     * Fresh lookup through the repo's exact (network_id, nameLowered)
     * index path, with a cleared identity map so a staged-but-uncommitted
     * row can never satisfy it.
     */
    private function findUser(int $netId, string $name): ?User
    {
        self::$em->clear();
        $ref = (new DoctrineUserRepo(self::$em))->findForNetwork($netId, mb_strtolower($name));
        if ($ref === null) {
            return null;
        }
        $user = self::$em->find(User::class, $ref->id);
        return $user instanceof User ? $user : null;
    }

    private function makeHostmask(int $userId, string $mask, string $addedBy): UserHostmask
    {
        $hostmask = new UserHostmask();
        $hostmask->user_id = $userId;
        $hostmask->mask = $mask;
        $hostmask->addedBy = $addedBy;
        self::$em->persist($hostmask);
        self::$em->flush();
        return $hostmask;
    }

    /**
     * Fresh lookup on the (user_id, mask) pair the commands key on, with
     * a cleared identity map so a staged-but-uncommitted row can never
     * satisfy it.
     */
    private function findHostmask(int $userId, string $mask): ?UserHostmask
    {
        self::$em->clear();
        $row = self::$em->getRepository(UserHostmask::class)->findOneBy([
            'user_id' => $userId,
            'mask' => $mask,
        ]);
        return $row instanceof UserHostmask ? $row : null;
    }

    // ---- user:hostmask_add ----

    public function test_hostmask_add_persists_row_with_cli_added_by(): void
    {
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey');

        [$code, $out] = $this->runHostmaskAdd('user:hostmask_add ScratchNet Knivey *!*@example.com');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Added hostmask *!*@example.com for Knivey on ScratchNet', $out);

        // fresh identity map: the row exists with the CLI provenance
        $row = $this->findHostmask($knivey->id, '*!*@example.com');
        $this->assertNotNull($row);
        $this->assertSame('cli', $row->addedBy);
        $this->assertSame($knivey->id, $row->user_id);
        $this->assertInstanceOf(\DateTimeImmutable::class, $row->created);
    }

    public function test_hostmask_add_duplicate_is_friendly(): void
    {
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey');
        $this->makeHostmask($knivey->id, '*!*@example.com', 'self');

        // duplicates are friendly no-ops like user:link's already-linked,
        // never errors
        [$code, $out] = $this->runHostmaskAdd('user:hostmask_add ScratchNet Knivey *!*@example.com');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Hostmask *!*@example.com already exists for Knivey on ScratchNet', $out);

        // exactly one row, original provenance untouched
        $this->assertSame(1, self::$em->getRepository(UserHostmask::class)->count(['user_id' => $knivey->id]));
        $row = $this->findHostmask($knivey->id, '*!*@example.com');
        $this->assertNotNull($row);
        $this->assertSame('self', $row->addedBy);
    }

    public function test_hostmask_add_unknown_network_and_account_error(): void
    {
        [$code, $out] = $this->runHostmaskAdd('user:hostmask_add NopeNet Knivey *!*@example.com');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);

        $this->makeUser(self::$scratchNetId, 'Knivey');
        [$code, $out] = $this->runHostmaskAdd('user:hostmask_add ScratchNet Ghost *!*@example.com');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Ghost on network ScratchNet', $out);
    }

    // ---- user:hostmask_del ----

    public function test_hostmask_del_removes_only_the_named_mask(): void
    {
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey');
        $this->makeHostmask($knivey->id, '*!*@example.com', 'cli');
        $this->makeHostmask($knivey->id, '*!*@other.example', 'self');

        [$code, $out] = $this->runHostmaskDel('user:hostmask_del ScratchNet Knivey *!*@example.com');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Removed hostmask *!*@example.com for Knivey on ScratchNet', $out);

        $this->assertNull($this->findHostmask($knivey->id, '*!*@example.com'));
        // the sibling mask survives untouched
        $row = $this->findHostmask($knivey->id, '*!*@other.example');
        $this->assertNotNull($row);
        $this->assertSame('self', $row->addedBy);
    }

    public function test_hostmask_del_not_present_is_friendly(): void
    {
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey');

        // removal is idempotent: a missing row is a friendly no-op,
        // never an error (user:unlink precedent)
        [$code, $out] = $this->runHostmaskDel('user:hostmask_del ScratchNet Knivey *!*@example.com');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Hostmask *!*@example.com is not stored for Knivey on ScratchNet', $out);
        $this->assertSame(0, self::$em->getRepository(UserHostmask::class)->count(['user_id' => $knivey->id]));
    }

    public function test_hostmask_del_unknown_network_and_account_error(): void
    {
        [$code, $out] = $this->runHostmaskDel('user:hostmask_del NopeNet Knivey *!*@example.com');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);

        $this->makeUser(self::$scratchNetId, 'Knivey');
        [$code, $out] = $this->runHostmaskDel('user:hostmask_del ScratchNet Ghost *!*@example.com');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Ghost on network ScratchNet', $out);
    }

    // ---- user:hostmask_list ----

    public function test_hostmask_list_shows_mask_added_by_and_created(): void
    {
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey');
        $this->makeHostmask($knivey->id, '*!*@example.com', 'self');
        $this->makeHostmask($knivey->id, '*!*@zzz.example', 'cli');

        [$code, $out] = $this->runHostmaskList('user:hostmask_list ScratchNet Knivey');
        $this->assertSame(0, $code, $out);

        $this->assertStringContainsString('Hostmasks for Knivey on ScratchNet', $out);
        // every line carries mask + added_by + created
        $this->assertStringContainsString('*!*@example.com (added by self, ', $out);
        $this->assertStringContainsString('*!*@zzz.example (added by cli, ', $out);
        $this->assertMatchesRegularExpression('/\(added by (self|cli), \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\)/', $out);
    }

    public function test_hostmask_list_empty_is_friendly(): void
    {
        $this->makeUser(self::$scratchNetId, 'Knivey');

        [$code, $out] = $this->runHostmaskList('user:hostmask_list ScratchNet Knivey');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('No hostmasks for Knivey on ScratchNet', $out);
    }

    public function test_hostmask_list_unknown_network_and_account_error(): void
    {
        [$code, $out] = $this->runHostmaskList('user:hostmask_list NopeNet Knivey');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);

        $this->makeUser(self::$scratchNetId, 'Knivey');
        [$code, $out] = $this->runHostmaskList('user:hostmask_list ScratchNet Ghost');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Ghost on network ScratchNet', $out);
    }

    // ---- user:paranoid ----

    public function test_paranoid_on_flips_property_true(): void
    {
        $this->makeUser(self::$scratchNetId, 'Knivey');

        [$code, $out] = $this->runParanoid('user:paranoid ScratchNet Knivey on');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Paranoid is now on for Knivey on ScratchNet', $out);

        $fresh = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($fresh);
        $this->assertTrue($fresh->paranoid);
    }

    public function test_paranoid_on_purges_stored_hostmasks(): void
    {
        // mirrors the IRC .paranoid on: the property flips AND every
        // stored mask is dropped, so none keeps resolving through the
        // hostmask engine on the user's next connect
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey');
        $this->makeHostmask($knivey->id, '*!*@example.com', 'self');
        $this->makeHostmask($knivey->id, '*!*@zzz.example', 'cli');

        [$code, $out] = $this->runParanoid('user:paranoid ScratchNet Knivey on');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Paranoid is now on for Knivey on ScratchNet', $out);
        // the success line reports the purge count
        $this->assertStringContainsString('(2 hostmask(s) removed)', $out);

        $fresh = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($fresh);
        $this->assertTrue($fresh->paranoid);
        $this->assertSame(0, self::$em->getRepository(UserHostmask::class)->count(['user_id' => $knivey->id]));
    }

    public function test_paranoid_off_flips_property_back(): void
    {
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey');
        $knivey->paranoid = true;
        self::$em->persist($knivey);
        self::$em->flush();

        [$code, $out] = $this->runParanoid('user:paranoid ScratchNet Knivey off');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Paranoid is now off for Knivey on ScratchNet', $out);

        $fresh = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($fresh);
        $this->assertFalse($fresh->paranoid);
    }

    public function test_paranoid_off_leaves_stored_hostmasks_untouched(): void
    {
        // mirrors the IRC .paranoid off: the property clears but stored
        // masks are never touched by the off branch
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey');
        $knivey->paranoid = true;
        self::$em->persist($knivey);
        self::$em->flush();
        $this->makeHostmask($knivey->id, '*!*@example.com', 'self');
        $this->makeHostmask($knivey->id, '*!*@zzz.example', 'cli');

        [$code, $out] = $this->runParanoid('user:paranoid ScratchNet Knivey off');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Paranoid is now off for Knivey on ScratchNet', $out);

        $fresh = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($fresh);
        $this->assertFalse($fresh->paranoid);
        // both masks survive the off flip with provenance intact
        $this->assertSame(2, self::$em->getRepository(UserHostmask::class)->count(['user_id' => $knivey->id]));
        $row = $this->findHostmask($knivey->id, '*!*@example.com');
        $this->assertNotNull($row);
        $this->assertSame('self', $row->addedBy);
    }

    public function test_paranoid_state_is_case_insensitive(): void
    {
        // the IRC .paranoid parser lowercases the state before matching
        $this->makeUser(self::$scratchNetId, 'Knivey');
        [$code, $out] = $this->runParanoid('user:paranoid ScratchNet Knivey ON');
        $this->assertSame(0, $code, $out);
        $fresh = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($fresh);
        $this->assertTrue($fresh->paranoid);

        [$code, $out] = $this->runParanoid('user:paranoid ScratchNet Knivey OFF');
        $this->assertSame(0, $code, $out);
        $fresh = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($fresh);
        $this->assertFalse($fresh->paranoid);
    }

    public function test_paranoid_invalid_state_is_usage_error(): void
    {
        $this->makeUser(self::$scratchNetId, 'Knivey');

        [$code, $out] = $this->runParanoid('user:paranoid ScratchNet Knivey maybe');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('usage: user:paranoid <network> <name> <on|off>', $out);

        // the property must not have been touched
        $fresh = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($fresh);
        $this->assertFalse($fresh->paranoid);
    }

    public function test_paranoid_unknown_network_and_account_error(): void
    {
        [$code, $out] = $this->runParanoid('user:paranoid NopeNet Knivey on');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);

        $this->makeUser(self::$scratchNetId, 'Knivey');
        [$code, $out] = $this->runParanoid('user:paranoid ScratchNet Ghost on');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Ghost on network ScratchNet', $out);
    }

    // ---- user:pass ----

    public function test_pass_sets_verifiable_hash_without_old_pass(): void
    {
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey');
        // the row already carries a pass set the old way; the CLI reset
        // is an operator override: NO old-pass check by design
        $knivey->passHash = ManualEngine::hashPassword('oldsecret');
        self::$em->persist($knivey);
        self::$em->flush();

        [$code, $out] = $this->runPass('user:pass ScratchNet Knivey newsecret');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Password updated for Knivey on ScratchNet', $out);

        $fresh = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($fresh);
        $this->assertNotNull($fresh->passHash);
        // the stored value is a hash, never the plaintext
        $this->assertStringNotContainsString('newsecret', $fresh->passHash);
        // ManualEngine's own verifier is the proof of the reset
        $this->assertTrue(ManualEngine::verifyPassword('newsecret', $fresh->passHash));
        $this->assertFalse(ManualEngine::verifyPassword('oldsecret', $fresh->passHash));
    }

    public function test_pass_on_account_without_hash_sets_one(): void
    {
        // services auto-registration rows carry no pass hash
        $this->makeUser(self::$scratchNetId, 'Knivey');

        [$code, $out] = $this->runPass('user:pass ScratchNet Knivey brandnew');
        $this->assertSame(0, $code, $out);

        $fresh = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($fresh);
        $this->assertNotNull($fresh->passHash);
        $this->assertTrue(ManualEngine::verifyPassword('brandnew', $fresh->passHash));
    }

    public function test_pass_min_length_matches_register_rule(): void
    {
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey');
        $knivey->passHash = ManualEngine::hashPassword('oldsecret');
        self::$em->persist($knivey);
        self::$em->flush();

        // the register command's rule: strlen < 6 is refused with this
        // exact line
        [$code, $out] = $this->runPass('user:pass ScratchNet Knivey short');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('password must be at least 6 characters', $out);

        // refused, so the stored hash is untouched
        $fresh = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($fresh);
        $this->assertTrue(ManualEngine::verifyPassword('oldsecret', $fresh->passHash));
        $this->assertFalse(ManualEngine::verifyPassword('short', $fresh->passHash));
    }

    public function test_pass_unknown_network_and_account_error(): void
    {
        [$code, $out] = $this->runPass('user:pass NopeNet Knivey newsecret');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);

        $this->makeUser(self::$scratchNetId, 'Knivey');
        [$code, $out] = $this->runPass('user:pass ScratchNet Ghost newsecret');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Ghost on network ScratchNet', $out);
    }
}
