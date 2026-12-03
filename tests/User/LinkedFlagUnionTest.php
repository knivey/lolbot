<?php
namespace Tests\User;

// tests/User/LinkedFlagUnionTest.php — #135 task 2: linked identities
// union their NETWORK-tier flags at the requester-side gates. A direct
// partner's flags satisfy the gate for a user whose own row carries
// nothing; channel grants and transitive partners never do. The test
// drives the REAL gates: the real router + real scripts/user/user.php
// commands for the #[Acl("admin")] network path (setflags) and the
// .cflags granter gate, the real acl middleware alias for the channel
// path (no channel-scoped command exists in user.php to route through
// — same as AclMiddlewareTest's harness), and ChannelAccess directly.
// The bundle is real too: scratch testenv DB (EnvStore::dbPath(),
// UserLinkRepoTest recipe), real Doctrine repos with the links repo
// wired the way UserSystemFactory wires it, HostmaskEngine identity,
// and UserSystemFactory::wireAccess()'s production resolver. Only the
// Irc\Client is a recording fake (no connection machinery).
// Tests run in declaration order (PHPUnit default): the unlink test
// runs last so its destructive side effect never feeds another test.

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\YamlFile;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Irc\Event\ChatEvent;
use Irc\Event\PmEvent;
use knivey\cmdr\Args;
use knivey\cmdr\Cmd;
use knivey\cmdr\Cmdr;
use knivey\cmdr\Request;
use library\testenv\EnvStore;
use library\user\Access;
use library\user\Acl;
use library\user\ChannelAccess;
use library\user\DoctrineChannelFlagRepo;
use library\user\DoctrineUserHostmaskRepo;
use library\user\DoctrineUserLinkRepo;
use library\user\DoctrineUserRepo;
use library\user\Flags;
use library\user\IdentityCache;
use library\user\IdentityService;
use library\user\UserRepos;
use library\user\UserSystem;
use library\user\UserSystemFactory;
use library\user\engines\HostmaskEngine;
use lolbot\entities\Bot;
use lolbot\entities\Channel;
use lolbot\entities\ChannelFlag;
use lolbot\entities\Network;
use lolbot\entities\User as UserEntity;
use lolbot\entities\UserHostmask;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../vendor/autoload.php';

/**
 * Minimal Irc\Client stand-in: the gates only read ->userSystem off the
 * event's sender and reply through pm()/msg(); the connection machinery
 * stays unconstructed (parent constructor deliberately not called).
 * Recorded sends are the bot's output.
 */
final class LinkGateClient extends \Irc\Client
{
    /** @var list<array{0: string, 1: string}> */
    public array $sent = [];

    public function __construct()
    {
    }

    public function pm(string $nick, string $message): static
    {
        $this->sent[] = ['pm', "$nick: $message"];
        return $this;
    }

    public function msg(string $chan, string $message): static
    {
        $this->sent[] = ["msg $chan", $message];
        return $this;
    }

    public function hasOption(string $opt): bool
    {
        return false;
    }
}

class LinkedFlagUnionTest extends TestCase
{
    private const PROFILE = 'linkunion_test';

    private static EntityManager $em;
    private static Channel $chan;
    private static UserEntity $linkedadmin;
    private static UserEntity $bigboss;
    private static UserEntity $chatter;
    private static UserEntity $quotepartner;
    private static UserEntity $grantuser;
    private static UserEntity $grantpartner;
    private static UserEntity $ownflag;
    private static UserEntity $lone;
    private static UserEntity $hub;
    private static UserEntity $mid;
    private static UserEntity $far;
    private static UserEntity $social;
    private static UserEntity $s1;
    private static UserEntity $s2;
    private static UserEntity $s3;
    private static UserEntity $unlinkuser;
    private static UserEntity $unlinkpartner;
    private static UserEntity $victim;
    private static Cmdr $router;
    private static LinkGateClient $client;
    private static UserSystem $bundle;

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

        // the #135 world: requesters on net B whose direct partners live
        // on net A (the cross-network union), a transitive chain, a
        // three-partner hub, and controls with no links at all.
        $netA = new Network();
        $netA->name = 'linkunion-net-a';
        self::$em->persist($netA);
        $netB = new Network();
        $netB->name = 'linkunion-net-b';
        self::$em->persist($netB);
        self::$em->flush();
        $bot = new Bot();
        $bot->name = 'linkunionbot';
        $bot->network = $netB;
        $netB->addBot($bot);
        self::$em->persist($bot);
        self::$chan = new Channel();
        self::$chan->name = '#gate';
        $bot->addChannel(self::$chan);
        self::$em->persist(self::$chan);

        /** @var array<string, UserEntity> $users persist order fixes the ids */
        $users = [];
        foreach ([
            // [name, network, flags, ident@host for the mask (null = none)]
            ['linkedadmin', $netB, [], 'i@a'],
            ['bigboss', $netA, ['admin'], null],
            ['chatter', $netB, [], 'i@c'],
            ['quotepartner', $netA, ['quotes'], null],
            ['grantuser', $netB, [], 'i@e'],
            ['grantpartner', $netA, [], null],
            ['ownflag', $netB, ['quotes'], 'i@b'],
            ['lone', $netB, [], 'i@l'],
            ['hub', $netB, [], 'i@f'],
            ['mid', $netA, [], null],
            ['far', $netA, ['quotes'], null],
            ['social', $netB, [], 'i@s'],
            ['s1', $netA, [], null],
            ['s2', $netA, ['staff'], null],
            ['s3', $netA, [], null],
            ['unlinkuser', $netB, [], 'i@u'],
            ['unlinkpartner', $netA, ['quotes'], null],
            ['victim', $netB, [], null],
        ] as [$name, $net, $flags, $ih]) {
            $u = new UserEntity();
            $u->network_id = $net->id;
            $u->name = $name;
            $u->nameLowered = $name;
            $u->flags = $flags;
            self::$em->persist($u);
            $users[$name] = $u;
        }
        self::$em->flush();
        $masks = [
            'linkedadmin' => 'i@a', 'chatter' => 'i@c', 'grantuser' => 'i@e',
            'ownflag' => 'i@b', 'lone' => 'i@l', 'hub' => 'i@f',
            'social' => 'i@s', 'unlinkuser' => 'i@u',
        ];
        foreach ($masks as $name => $ih) {
            $mask = new UserHostmask();
            $mask->user_id = $users[$name]->id;
            $mask->mask = "*!$ih";
            $mask->addedBy = 'seed';
            self::$em->persist($mask);
        }
        self::$em->flush();

        self::$linkedadmin = $users['linkedadmin'];
        self::$bigboss = $users['bigboss'];
        self::$chatter = $users['chatter'];
        self::$quotepartner = $users['quotepartner'];
        self::$grantuser = $users['grantuser'];
        self::$grantpartner = $users['grantpartner'];
        self::$ownflag = $users['ownflag'];
        self::$lone = $users['lone'];
        self::$hub = $users['hub'];
        self::$mid = $users['mid'];
        self::$far = $users['far'];
        self::$social = $users['social'];
        self::$s1 = $users['s1'];
        self::$s2 = $users['s2'];
        self::$s3 = $users['s3'];
        self::$unlinkuser = $users['unlinkuser'];
        self::$unlinkpartner = $users['unlinkpartner'];
        self::$victim = $users['victim'];

        // the #135 links, created in this order so the link-row ids
        // ascend: each requester on net B paired with a net A partner
        $links = new DoctrineUserLinkRepo(self::$em);
        $links->link(self::$linkedadmin->id, self::$bigboss->id, 'seed');
        $links->link(self::$chatter->id, self::$quotepartner->id, 'seed');
        $links->link(self::$grantuser->id, self::$grantpartner->id, 'seed');
        $links->link(self::$hub->id, self::$mid->id, 'seed');
        // mid's own second link: the transitive chain hub↔mid↔far
        $links->link(self::$mid->id, self::$far->id, 'seed');
        $links->link(self::$social->id, self::$s1->id, 'seed');
        $links->link(self::$social->id, self::$s2->id, 'seed');
        $links->link(self::$social->id, self::$s3->id, 'seed');
        $links->link(self::$unlinkuser->id, self::$unlinkpartner->id, 'seed');

        // EFnet-class bundle (hostmask engine only) with the links repo
        // wired exactly the way UserSystemFactory::create() wires it
        $links = new DoctrineUserLinkRepo(self::$em);
        $repos = new UserRepos(
            new DoctrineUserRepo(self::$em),
            new DoctrineUserHostmaskRepo(self::$em),
            new DoctrineChannelFlagRepo(self::$em),
            $links,
        );
        $repos->network = $netB;
        $svc = new IdentityService(new IdentityCache(), [new HostmaskEngine($repos->masks)]);
        self::$bundle = new UserSystem($netB, $bot, $svc, $repos, new IdentityCache(), self::$em);
        self::$client = new LinkGateClient();
        self::$client->userSystem = self::$bundle;

        self::$router = new Cmdr();
        require_once $root . '/scripts/user/user.php';
        self::$router->loadFuncs();
        Acl::register(self::$router);
    }

    public function setUp(): void
    {
        // clean grants so one test's persisted row can't leak into the
        // next, then re-seed the partner channel grant the grant-stays-
        // local test needs, and (re)define the flags after a previous
        // test's Flags::reset()
        self::$em->createQuery('DELETE FROM lolbot\entities\ChannelFlag cf')->execute();
        $grant = new ChannelFlag();
        $grant->channel_id = self::$chan->id;
        $grant->user_id = self::$grantpartner->id;
        $grant->addedBy = 'seed';
        $grant->flags = ['quotes'];
        self::$em->persist($grant);
        self::$em->flush();
        self::$victim->flags = [];
        self::$em->flush();
        Flags::define('quotes', []);
        UserSystemFactory::wireAccess();
    }

    public function tearDown(): void
    {
        // reset global Access state so the resolver/hook doesn't leak into other tests
        Access::before(null);
        Access::userResolver(null);
        Flags::reset();
    }

    /**
     * Drive a PM command through the real router like the bot would.
     * Returns the bot's recorded output plus a middleware short-circuit
     * string, should one fire.
     *
     * @return list<string>
     */
    private static function priv(string $nick, string $identHost, string $text): array
    {
        self::$client->sent = [];
        $ev = new PmEvent(time(), 'privmsg', self::$client, $nick, 'i', $identHost, $identHost, "$nick!$identHost", 'linkunionbot', $text);
        // await() is untyped (mixed) on the Future; the closure's return
        // shape is the truth — re-narrow for the declared return
        /** @var list<string> $out */
        $out = \Amp\async(function () use ($ev, $text): array {
            $ret = self::$router->callPriv('setflags', $text, $ev, self::$client);
            $lines = array_map(fn (array $s): string => implode(' | ', $s), self::$client->sent);
            if (is_string($ret)) {
                $lines[] = "RET: $ret";
            }
            return $lines;
        })->await();
        return $out;
    }

    /**
     * Drive .cflags through the real router like the bot would. Returns
     * the bot's channel output (plus a middleware short-circuit string,
     * should one ever fire).
     *
     * @return list<string>
     */
    private static function chat(string $nick, string $identHost, string $text): array
    {
        self::$client->sent = [];
        $ev = new ChatEvent(time(), 'privmsg', self::$client, $nick, 'i', $identHost, $identHost, "$nick!$identHost", '#gate', $text);
        // await() is untyped (mixed) on the Future; the closure's return
        // shape is the truth — re-narrow for the declared return
        /** @var list<string> $out */
        $out = \Amp\async(function () use ($ev, $text): array {
            $ret = self::$router->call('cflags', $text, $ev, self::$client);
            $lines = array_map(fn (array $s): string => implode(' | ', $s), self::$client->sent);
            if (is_string($ret)) {
                $lines[] = "RET: $ret";
            }
            return $lines;
        })->await();
        return $out;
    }

    /**
     * Drive the acl middleware's channel path directly with the REAL
     * bundle (real channel row, real repos): no channel-scoped command
     * exists in user.php to route through, so the alias is invoked the
     * way AclMiddlewareTest's harness invokes it. "NEXT" means passed.
     */
    private static function channelMiddleware(string $nick, string $identHost, string $flag): mixed
    {
        $ev = new ChatEvent(time(), 'privmsg', self::$client, $nick, 'i', $identHost, $identHost, "$nick!$identHost", '#gate', 'hello');
        $req = new Request(new Args(''), new Cmd('test', fn () => null, [], [], '', []));
        $req->extraArgs = [$ev];
        $next = fn (Request $r): mixed => 'NEXT';
        // await() is untyped (mixed) on the Future; the closure's return
        // shape is the truth — re-narrow for the declared return
        /** @var mixed $out */
        $out = \Amp\async(
            fn (): mixed => (self::$router->middlewareAliases['acl'])(
                $req,
                $next,
                ...['flag' => $flag, 'channel' => true],
            )
        )->await();
        return $out;
    }

    public function test_anyhasflag_registry_semantics(): void
    {
        // an empty list (no links, no link repo) carries nothing
        $this->assertFalse(Access::anyHasFlag([], 'quotes'));
        // a user without the flag denies
        $this->assertFalse(Access::anyHasFlag([self::$lone], 'quotes'));
        // any member carrying the flag allows
        $this->assertTrue(Access::anyHasFlag([self::$lone, self::$quotepartner], 'quotes'));
        // registry semantics per member: 'admin' grants '*' (everything)
        $this->assertTrue(Access::anyHasFlag([self::$bigboss], 'literally.anything'));
        // group-aware too: 'staff' grants 'quotes' once defined
        Flags::define('staff', ['quotes']);
        $this->assertTrue(Access::anyHasFlag([self::$s2], 'quotes'));
        // defensive like the rest of Access: non-object entries are ignored
        $this->assertFalse(Access::anyHasFlag(['junk'], 'quotes'));
    }

    public function test_linkedusers_direct_partners_in_link_id_order(): void
    {
        // direct partners only, hydrated User entities, ascending link
        // row id: social's three links were created in s1, s2, s3 order
        $this->assertSame([self::$s1, self::$s2, self::$s3], self::$bundle->linkedUsers(self::$social));
        // a user with no link rows gets an empty list
        $this->assertSame([], self::$bundle->linkedUsers(self::$lone));
    }

    public function test_linkedusers_empty_without_a_links_repo(): void
    {
        // bundles wired without the links repo (pre-#135 shape) resolve
        // no partners: linkedUsers must fail closed, not crash
        $users = new DoctrineUserRepo(self::$em);
        $repos = new UserRepos($users, new DoctrineUserHostmaskRepo(self::$em), new DoctrineChannelFlagRepo(self::$em));
        $svc = new IdentityService(new IdentityCache(), []);
        $bundle = new UserSystem(
            self::$bundle->network,
            self::$bundle->bot,
            $svc,
            $repos,
            new IdentityCache(),
            self::$em,
        );
        $this->assertSame([], $bundle->linkedUsers(self::$social));
    }

    public function test_unlinked_users_byte_identical_at_every_gate(): void
    {
        // no link rows anywhere for lone: every gate behaves exactly as
        // before #135 — deny strings byte-identical
        $out = self::priv('lone', 'i@l', '*victim +quotes');
        $this->assertSame(['RET: access denied'], $out);
        $out = self::chat('lone', 'i@l', '*victim +quotes');
        $this->assertSame(["msg #gate | you can't change quotes here"], $out);
        $this->assertSame('access denied', self::channelMiddleware('lone', 'i@l', 'quotes'));
        $this->assertFalse(ChannelAccess::passesInChannel(self::$bundle, self::$lone, '#gate', 'quotes'));

        // positive control: own network flags alone still pass every
        // gate with no links at all (byte-identical success strings)
        $out = self::chat('ownflag', 'i@b', '*victim +quotes');
        $this->assertSame(['msg #gate | flags for victim in #gate: quotes'], $out);
        $this->assertSame('NEXT', self::channelMiddleware('ownflag', 'i@b', 'quotes'));
        $this->assertTrue(ChannelAccess::passesInChannel(self::$bundle, self::$ownflag, '#gate', 'quotes'));
        // own flags, no partners: linkedUsers contributes nothing
        $this->assertFalse(Access::anyHasFlag(self::$bundle->linkedUsers(self::$ownflag), 'quotes'));
    }

    public function test_partner_flags_pass_the_network_acl_gate(): void
    {
        // linkedadmin (net B, no flags) linked to bigboss (net A, admin):
        // the #[Acl("admin")] network gate on setflags must pass via the
        // partner and the command must actually run
        $out = self::priv('linkedadmin', 'i@a', '*victim +quotes');
        $this->assertSame(['pm | linkedadmin: flags for victim: quotes'], $out);
        // the flag really landed on victim's row, not just a success reply
        $this->assertSame(['quotes'], self::$victim->flags);
    }

    public function test_partner_flags_pass_the_channel_acl_gate(): void
    {
        // chatter (no flags) linked to quotepartner (net A, quotes): the
        // channel-scoped middleware passes via the partner's NETWORK flag
        $this->assertSame('NEXT', self::channelMiddleware('chatter', 'i@c', 'quotes'));

        // grantuser's partner carries only a channel grant in #gate:
        // grants stay local per spec — the partner's grant must NOT
        // satisfy the gate for the requester
        $this->assertSame('access denied', self::channelMiddleware('grantuser', 'i@e', 'quotes'));
    }

    public function test_partner_flags_pass_the_cflags_granter_gate(): void
    {
        // chatter grants victim a flag they only pass via their linked
        // partner — the granter gate must accept it and persist the grant
        $out = self::chat('chatter', 'i@c', '*victim +quotes');
        $this->assertSame(['msg #gate | flags for victim in #gate: quotes'], $out);
        $row = self::$em->getRepository(ChannelFlag::class)->findOneBy([
            'channel_id' => self::$chan->id,
            'user_id' => self::$victim->id,
        ]);
        $this->assertNotNull($row);
        $this->assertSame(['quotes'], $row->flags);

        // the grantuser mirror: a partner's channel grant never satisfies
        // the granter gate either (own network flags union OWN grant only)
        $out = self::chat('grantuser', 'i@e', '*victim +quotes');
        $this->assertSame(["msg #gate | you can't change quotes here"], $out);
    }

    public function test_partner_flags_pass_channelaccess(): void
    {
        // the settings in-channel gate (network-tier leg) unions the
        // partner's network flags; the partner's channel grant does not
        $this->assertTrue(ChannelAccess::passesInChannel(self::$bundle, self::$chatter, '#gate', 'quotes'));
        $this->assertFalse(ChannelAccess::passesInChannel(self::$bundle, self::$grantuser, '#gate', 'quotes'));
    }

    public function test_direct_links_do_not_transit(): void
    {
        // A↔B and B↔C does not give A anything from C (spec §Decisions 3:
        // direct pairs only, v1). hub↔mid, mid↔far where only far has
        // 'quotes' — hub's partner list is exactly [mid] and no gate lets
        // far's flag through
        $this->assertSame([self::$mid], self::$bundle->linkedUsers(self::$hub));
        $this->assertFalse(Access::anyHasFlag(self::$bundle->linkedUsers(self::$hub), 'quotes'));
        $this->assertSame('access denied', self::channelMiddleware('hub', 'i@f', 'quotes'));
        $out = self::chat('hub', 'i@f', '*victim +quotes');
        $this->assertSame(["msg #gate | you can't change quotes here"], $out);
        $this->assertFalse(ChannelAccess::passesInChannel(self::$bundle, self::$hub, '#gate', 'quotes'));
    }

    public function test_unlink_flips_the_gates_immediately(): void
    {
        // before: the partner's flag satisfies the channel gate
        $this->assertSame('NEXT', self::channelMiddleware('unlinkuser', 'i@u', 'quotes'));
        $this->assertTrue(ChannelAccess::passesInChannel(self::$bundle, self::$unlinkuser, '#gate', 'quotes'));

        // either side may unlink; the next flag check reflects it
        self::$bundle->repos->links?->unlink(self::$unlinkuser->id, self::$unlinkpartner->id);

        $this->assertSame('access denied', self::channelMiddleware('unlinkuser', 'i@u', 'quotes'));
        $this->assertFalse(ChannelAccess::passesInChannel(self::$bundle, self::$unlinkuser, '#gate', 'quotes'));
        $this->assertSame([], self::$bundle->linkedUsers(self::$unlinkuser));
    }
}
