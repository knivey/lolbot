<?php

namespace Tests\User;

// tests/User/UserLifecycleCliTest.php — user account lifecycle commands
// (user:create / user:list / user:show / user:del) driven through
// StringInput exactly like UserFlagsCliTest/UserLinkCliTest so dash-form
// flag ops tokenize the way the real command line does.
//
// The scratch DB is built under testenv/run/ (gitignored) via
// EnvStore::dbPath with REAL migrations, the same recipe as
// UserLinkRepoTest — not the ConfigTestCase in-memory SchemaTool
// schema: user:del's cascade proof needs the ON DELETE CASCADE foreign
// keys the migrations define on user_hostmasks, channel_flags,
// user_links and user_settings, and the association-less entities
// cannot give SchemaTool any FK to build. SQLite only enforces those
// FKs with PRAGMA foreign_keys=ON, set right after connect.
//
// Every test starts from an empty user world (setUp DELETEs users,
// which cascades the dependent rows through the migration FKs; Bots go
// too since only the cascade test seeds them and Bot.name is unique).
// Tests run in declaration order (PHPUnit default) but rely on nothing
// from a previous test.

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
use library\user\DoctrineUserRepo;
use library\user\Flags;
use lolbot\entities\Bot;
use lolbot\entities\Channel;
use lolbot\entities\ChannelFlag;
use lolbot\entities\Network;
use lolbot\entities\User;
use lolbot\entities\UserHostmask;
use lolbot\entities\UserLink;
use lolbot\entities\UserSetting;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__ . '/../../vendor/autoload.php';

class UserLifecycleCliTest extends TestCase
{
    private const PROFILE = 'userlifecycle_test';

    private static EntityManager $em;
    private static int $scratchNetId;
    private static int $otherNetId;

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
            // the del cascade proof rides on the migrations' ON DELETE
            // CASCADE foreign keys, which SQLite only enforces with the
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
        $other = new Network();
        $other->name = 'OtherNet';
        self::$em->persist($other);
        self::$em->flush();
        self::$scratchNetId = $scratch->id;
        self::$otherNetId = $other->id;
    }

    protected function setUp(): void
    {
        // the flag-op tests need a second registered flag; scripts
        // register their own flags at load time the same way
        Flags::reset();
        Flags::define('trusted', []);

        // clear first so the identity map never serves a row the DELETEs
        // are about to remove; deleting users cascades every dependent
        // row through the migration FKs, Bots cascade Channels
        self::$em->clear();
        self::$em->getConnection()->executeStatement('DELETE FROM users');
        self::$em->getConnection()->executeStatement('DELETE FROM Bots');
    }

    protected function tearDown(): void
    {
        Flags::reset();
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
    private function runCreate(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_create());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runList(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_list());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runShow(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_show());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runDel(string $commandLine): array
    {
        return $this->runCli($commandLine, new \lolbot\cli_cmds\user_del());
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

    /**
     * Rows in user_links involving a user (either side of the pair).
     */
    private function linksInvolving(int $userId): int
    {
        $count = self::$em->createQuery(
            'SELECT COUNT(l.id) FROM ' . UserLink::class . ' l WHERE l.user_a = :uid OR l.user_b = :uid'
        )->setParameter('uid', $userId)->getSingleScalarResult();
        return (int) $count;
    }

    // ---- user:create ----

    public function test_create_persists_row_with_name_and_flag_ops(): void
    {
        // +flag and bare flag both add, in argument order
        [$code, $out] = $this->runCreate('user:create ScratchNet Knivey +admin trusted');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Created Knivey on ScratchNet', $out);
        $this->assertStringContainsString('admin, trusted', $out);

        $user = $this->findUser(self::$scratchNetId, 'Knivey');
        $this->assertNotNull($user);
        // the account name is kept as seen on the command line with its
        // lowered twin, exactly like services auto-registration
        $this->assertSame('Knivey', $user->name);
        $this->assertSame('knivey', $user->nameLowered);
        $this->assertSame(self::$scratchNetId, $user->network_id);
        $this->assertSame(['admin', 'trusted'], $user->flags);
    }

    public function test_create_without_flags_shows_none(): void
    {
        [$code, $out] = $this->runCreate('user:create ScratchNet Knivey');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Created Knivey on ScratchNet: (none)', $out);
        $this->assertSame([], $this->findUser(self::$scratchNetId, 'Knivey')->flags ?? ['sentinel']);
    }

    public function test_create_removal_spelling_works_on_create(): void
    {
        // '^flag' removal must parse on create too (same batch grammar
        // as user:flags): net result of add+remove is the empty list
        [$code, $out] = $this->runCreate('user:create ScratchNet Knivey +admin ^admin');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('(none)', $out);
        $this->assertSame([], $this->findUser(self::$scratchNetId, 'Knivey')->flags ?? ['sentinel']);
    }

    public function test_create_resolves_network_and_name_case_insensitively(): void
    {
        [$code, $out] = $this->runCreate('user:create scratchnet KNIVEY +admin');
        $this->assertSame(0, $code, $out);
        $this->assertNotNull($this->findUser(self::$scratchNetId, 'Knivey'));
    }

    public function test_create_unknown_network_errors_no_row(): void
    {
        [$code, $out] = $this->runCreate('user:create NopeNet Knivey +admin');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);
        $this->assertNull($this->findUser(self::$scratchNetId, 'Knivey'));
    }

    public function test_create_duplicate_is_friendly_and_case_insensitive(): void
    {
        $this->makeUser(self::$scratchNetId, 'Knivey');

        // same spelling
        [$code, $out] = $this->runCreate('user:create ScratchNet Knivey');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('User Knivey already exists on network ScratchNet', $out);

        // different case resolves to the same lowered index entry
        [$code, $out] = $this->runCreate('user:create SCRATCHNET knivey');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('User knivey already exists on network ScratchNet', $out);

        // exactly one row, flags untouched
        $this->assertSame(1, self::$em->getRepository(User::class)->count([]));
        $this->assertSame([], $this->findUser(self::$scratchNetId, 'Knivey')->flags ?? ['sentinel']);
    }

    public function test_create_unknown_flag_refuses_whole_batch_no_partial_row(): void
    {
        // the ops batch must validate BEFORE the row is created: a bad
        // op leaves no half-created account behind
        [$code, $out] = $this->runCreate('user:create ScratchNet Knivey +admin +bogus');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('unknown flag(s): bogus', $out);
        $this->assertStringContainsString('valid:', $out);
        $this->assertNull($this->findUser(self::$scratchNetId, 'Knivey'));
        $this->assertSame(0, self::$em->getRepository(User::class)->count([]));
    }

    // ---- user:list ----

    public function test_list_shows_every_user_sorted_by_name(): void
    {
        $this->makeUser(self::$scratchNetId, 'Zed', ['trusted']);
        $this->makeUser(self::$scratchNetId, 'alice');
        $bob = $this->makeUser(self::$scratchNetId, 'Bob', ['admin']);
        $zed = $this->findUser(self::$scratchNetId, 'Zed');
        Assert::assertInstanceOf(User::class, $zed);
        $zed->paranoid = true;
        self::$em->persist($zed);
        self::$em->flush();

        [$code, $out] = $this->runList('user:list ScratchNet');
        $this->assertSame(0, $code, $out);

        // one line per row: id, name, flags via Flags::formatList,
        // paranoid marker
        $this->assertStringContainsString("id: {$bob->id} name: Bob flags: admin", $out);
        $this->assertStringContainsString('name: Zed flags: trusted [paranoid]', $out);
        $this->assertStringContainsString('name: alice flags: (none)', $out);

        // sorted by name (byte order: uppercase sorts before lowercase)
        $this->assertLessThan(strpos($out, 'name: Zed'), strpos($out, 'name: Bob'));
        $this->assertLessThan(strpos($out, 'name: alice'), strpos($out, 'name: Zed'));
    }

    public function test_list_is_scoped_to_the_named_network(): void
    {
        $this->makeUser(self::$scratchNetId, 'Knivey');
        $this->makeUser(self::$otherNetId, 'OtherGuy');

        [$code, $out] = $this->runList('user:list ScratchNet');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('name: Knivey', $out);
        $this->assertStringNotContainsString('OtherGuy', $out);
    }

    public function test_list_empty_network_is_friendly(): void
    {
        [$code, $out] = $this->runList('user:list OtherNet');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('No users on network OtherNet', $out);
    }

    public function test_list_unknown_network_errors(): void
    {
        [$code, $out] = $this->runList('user:list NopeNet');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);
    }

    // ---- user:show ----

    public function test_show_displays_account_attributes(): void
    {
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey', ['admin']);
        $knivey->paranoid = true;
        // a recognizable stand-in hash: the output must show that a pass
        // is set without ever leaking the stored value
        $knivey->passHash = 'sekrit-hash-never-printed';
        self::$em->persist($knivey);
        $bob = $this->makeUser(self::$otherNetId, 'Bob');

        $hostmask = new UserHostmask();
        $hostmask->user_id = $knivey->id;
        $hostmask->mask = '*!*@example.com';
        $hostmask->addedBy = 'knivey';
        self::$em->persist($hostmask);

        (new DoctrineUserLinkRepo(self::$em))->link($knivey->id, $bob->id, 'cli');
        self::$em->flush();

        [$code, $out] = $this->runShow('user:show ScratchNet Knivey');
        $this->assertSame(0, $code, $out);

        $this->assertStringContainsString('User Knivey on ScratchNet', $out);
        $this->assertStringContainsString("id: {$knivey->id}", $out);
        $this->assertStringContainsString('flags: admin', $out);
        $this->assertStringContainsString('paranoid: yes', $out);
        $this->assertStringContainsString('pass set: yes', $out);
        $this->assertStringNotContainsString('sekrit-hash-never-printed', $out);
        // hostmasks carry mask + added_by
        $this->assertStringContainsString('*!*@example.com (added by knivey)', $out);
        // links carry partner network + account + since
        $this->assertStringContainsString('Bob on OtherNet', $out);
        $this->assertMatchesRegularExpression('/\(since \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\)/', $out);
    }

    public function test_show_bare_account_marks_everything_unset(): void
    {
        $this->makeUser(self::$scratchNetId, 'Knivey');

        [$code, $out] = $this->runShow('user:show ScratchNet Knivey');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('paranoid: no', $out);
        $this->assertStringContainsString('pass set: no', $out);
        $this->assertStringContainsString('flags: (none)', $out);
        $this->assertStringContainsString('hostmasks: (none)', $out);
        $this->assertStringContainsString('links: (none)', $out);
    }

    public function test_show_unknown_network_and_account_error(): void
    {
        [$code, $out] = $this->runShow('user:show NopeNet Knivey');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);

        $this->makeUser(self::$scratchNetId, 'Knivey');
        [$code, $out] = $this->runShow('user:show ScratchNet Ghost');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Ghost on network ScratchNet', $out);
    }

    // ---- user:del ----

    public function test_del_removes_row_and_cascades_every_dependent_table(): void
    {
        $knivey = $this->makeUser(self::$scratchNetId, 'Knivey', ['admin']);
        $bob = $this->makeUser(self::$otherNetId, 'Bob');

        // the full dependent surface of a user row: hostmask, link,
        // user_setting, channel_flag
        $hostmask = new UserHostmask();
        $hostmask->user_id = $knivey->id;
        $hostmask->mask = '*!*@example.com';
        $hostmask->addedBy = 'knivey';
        self::$em->persist($hostmask);

        $bobHostmask = new UserHostmask();
        $bobHostmask->user_id = $bob->id;
        $bobHostmask->mask = '*!*@bob.example';
        $bobHostmask->addedBy = 'cli';
        self::$em->persist($bobHostmask);

        (new DoctrineUserLinkRepo(self::$em))->link($knivey->id, $bob->id, 'cli');

        $setting = new UserSetting();
        $setting->user_id = $knivey->id;
        $setting->settingKey = 'lifecycle';
        $setting->value = 'mine';
        self::$em->persist($setting);

        $bobSetting = new UserSetting();
        $bobSetting->user_id = $bob->id;
        $bobSetting->settingKey = 'lifecycle';
        $bobSetting->value = 'bobs';
        self::$em->persist($bobSetting);

        // channel_flags needs a Bot + Channel pair; a fresh managed
        // Network reference (the static copies are detached after clear)
        $scratch = self::$em->find(Network::class, self::$scratchNetId);
        Assert::assertInstanceOf(Network::class, $scratch);
        $bot = new Bot();
        $bot->name = 'lifecycle-bot';
        $bot->network = $scratch;
        self::$em->persist($bot);
        $channel = new Channel();
        $channel->name = '#lifecycle';
        $channel->bot = $bot;
        self::$em->persist($channel);
        self::$em->flush();

        $channelFlag = new ChannelFlag();
        $channelFlag->channel_id = $channel->id;
        $channelFlag->user_id = $knivey->id;
        $channelFlag->flags = ['admin'];
        $channelFlag->addedBy = 'cli';
        self::$em->persist($channelFlag);
        self::$em->flush();

        // sanity: the dependents exist before the delete
        $this->assertSame(1, self::$em->getRepository(UserHostmask::class)->count(['user_id' => $knivey->id]));
        $this->assertSame(1, $this->linksInvolving($knivey->id));
        $this->assertSame(1, self::$em->getRepository(UserSetting::class)->count(['user_id' => $knivey->id]));
        $this->assertSame(1, self::$em->getRepository(ChannelFlag::class)->count(['user_id' => $knivey->id]));

        // Doctrine resets a removed row's typed id after the DELETE
        // flush; capture the ids before the command runs
        $kniveyId = $knivey->id;
        $bobId = $bob->id;
        $channelId = $channel->id;

        [$code, $out] = $this->runDel('user:del ScratchNet Knivey');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Deleted Knivey on ScratchNet', $out);

        // fresh identity map: the row AND every dependent row must be
        // gone — the DB-level ON DELETE CASCADE foreign keys carry them
        self::$em->clear();
        $this->assertNull(self::$em->find(User::class, $kniveyId));
        $this->assertSame(0, self::$em->getRepository(UserHostmask::class)->count(['user_id' => $kniveyId]));
        $this->assertSame(0, $this->linksInvolving($kniveyId));
        $this->assertSame(0, self::$em->getRepository(UserSetting::class)->count(['user_id' => $kniveyId]));
        $this->assertSame(0, self::$em->getRepository(ChannelFlag::class)->count(['user_id' => $kniveyId]));

        // the cascade must not over-delete: the partner and its own
        // dependents survive untouched
        $this->assertNotNull(self::$em->find(User::class, $bobId));
        $this->assertSame(1, self::$em->getRepository(UserHostmask::class)->count(['user_id' => $bobId]));
        $this->assertSame(1, self::$em->getRepository(UserSetting::class)->count(['user_id' => $bobId]));
        $this->assertNotNull(self::$em->find(Channel::class, $channelId));

        // deleting again is the unknown-account friendly error
        [$code, $out] = $this->runDel('user:del ScratchNet Knivey');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Knivey on network ScratchNet', $out);
    }

    public function test_del_unknown_network_and_account_error(): void
    {
        [$code, $out] = $this->runDel('user:del NopeNet Knivey');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No network by name NopeNet', $out);

        [$code, $out] = $this->runDel('user:del ScratchNet Ghost');
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('No user Ghost on network ScratchNet', $out);
    }
}
