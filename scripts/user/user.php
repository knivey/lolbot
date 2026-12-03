<?php
namespace scripts\user;
/*
 * user authentication system
 *
 * users will be logged in by just matching a hostmask or authing everytime they connect to irc, (or the bot does)
 * * on networks with services try to use irc caps to auth maybe? will require changing irc lib
 *
 * need a hostmask generator just make it *!*ident@fullhost
 *
 * user accounts will not have centralized settings, scripts can do their own set cmds etc and just have a user_id
 *
 * admin acl
 *
 * channel acl - later keeping it simple for now
 *
 * look at laravel gates for better idea on doing things with modular scripts
 *
 *
 * later modify Irc\Client to support ircv3 account-tag, add that ass optional auth engine per network
 *
 *
 * update other scripts that can use a user system
 *
 * todo: artbot put unauthed user arts in a guest dir
 * todo: cmdr needs to be able to do private msg commands, attr PrivCmd -done
 * possibly later add proper middlewares to cmdr, then those can be used for auth checks
 */

use knivey\cmdr\attributes\Cmd;
use knivey\cmdr\attributes\PrivCmd;
use knivey\cmdr\attributes\Options;
use knivey\cmdr\attributes\Syntax;
use library\user\Access;
use library\user\Acl;
use library\user\engines\ManualEngine;
use library\user\Flags;
use library\user\LinkPairing;
use library\user\ResolveContext;
use library\user\TargetResolutionException;
use library\user\TargetResolver;
use library\user\UserLinkRepo;
use library\user\UserSystem;
use lolbot\entities\ChannelFlag;
use lolbot\entities\Network;
use lolbot\entities\User as UserEntity;
use lolbot\entities\UserHostmask;
use lolbot\entities\UserLink;

global $config;

class User {

}

//function auth($request) : User {
//
//}

/**
 * Shared context for the PM commands: the calling bot's user-system
 * bundle (identity service, repos, network, entity manager) read off
 * the Irc\Client the router hands the command. Null when the client's
 * network has not been wired (UserSystemFactory at spawn time);
 * callers reply "user system not ready" in that case.
 */
function resolveUserSystem(\Irc\Client $bot): ?UserSystem
{
    $us = $bot->userSystem;
    if (!$us instanceof UserSystem) {
        return null;
    }
    return $us;
}

/**
 * Args offset access is mixed-typed; the commands want plain strings.
 * Parsed arg values are string|null by construction (null = optional
 * arg not passed), so the assert only re-narrows for static analysis.
 */
function argString(\knivey\cmdr\Args $cmdArgs, string $name): ?string
{
    $val = $cmdArgs[$name];
    \assert(is_string($val) || $val === null);
    return $val;
}

/**
 * Resolve the speaking nick to its user entity the PM command family
 * does (identity service first, entity second — the settings.php
 * settingsSpeaker idiom, same resolution the cflags granter and the
 * acl user resolver use): allowCreate true so gated commands
 * auto-register services identities instead of bouncing a known
 * account. Null when no identity resolves; callers reply
 * "auth required".
 */
function resolveSpeaker(UserSystem $sys, \Irc\Event\UserEvent $args, \Irc\Client $bot): ?UserEntity
{
    $hit = $sys->svc->resolve(new ResolveContext(
        networkId: $sys->netId(),
        nick: $args->nick,
        nickLowered: mb_strtolower($args->nick),
        identHost: $args->identhost,
        account: $args->account,
        client: $bot,
        allowCreate: true,
    ));
    if ($hit === null) {
        return null;
    }
    return $sys->em->find(UserEntity::class, $hit['user_id']);
}

/**
 * Store the sending nick's current hostmask for $user unless the
 * shouldStoreHostmask gate says not to (paranoid, or an admin on a
 * network that has not relaxed the rule). Mask shape *!*ident@host per
 * the notes header (the * before the ident absorbs a server-added ~
 * prefix); already-known masks are skipped so the
 * (user_id, mask) unique constraint holds.
 */
function storeHostmask(UserSystem $sys, UserEntity $user, \Irc\Event\UserEvent $args): void
{
    if (!ManualEngine::shouldStoreHostmask(
        $user->paranoid,
        Access::userHasFlag($user, 'admin'),
        $sys->network->admin_hostmask_auth,
    )) {
        return;
    }
    $mask = '*!*' . $args->identhost;
    $known = $sys->em->getRepository(UserHostmask::class)->findOneBy(['user_id' => $user->id, 'mask' => $mask]);
    if ($known !== null) {
        return;
    }
    $hostmask = new UserHostmask();
    $hostmask->user_id = $user->id;
    $hostmask->mask = $mask;
    $hostmask->addedBy = 'self';
    $sys->em->persist($hostmask);
    $sys->em->flush();
}

/**
 * Look up the full user entity the nick's services account maps to on
 * this network, or null when the nick carries no services account or
 * the account maps to no user. register/auth refuse when this returns
 * a user other than the one being authed: services identities are
 * automatic and must not be shadowed by a password account.
 *
 * @param UserSystem $sys
 */
function servicesAccountUser(UserSystem $sys, ?string $account): ?UserEntity
{
    if ($account === null || $account === '') {
        return null;
    }
    $user = $sys->em->getRepository(UserEntity::class)->findOneBy([
        'network_id' => $sys->network->id,
        'nameLowered' => mb_strtolower($account),
    ]);
    return $user;
}

/**
 * Password registration (services-less networks only): creates a users
 * row with an argon2id hash and binds the nick manually. Refused
 * outright when the network's engine chain includes account-tag or
 * whos: identities there are automatic, and a password row created
 * under a name the registrant does not own would squat it — the real
 * owner's later account-tag arrival would auto-bind to the attacker's
 * row and pick up any `user:flags` bootstrap grant on that name. Name
 * and pass are sanity-checked before any branch (bad names could
 * otherwise smuggle control chars into rows and replies).
 */
#[PrivCmd("register")]
#[Syntax("<name> <pass>")]
function register(\Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    $sys = resolveUserSystem($bot);
    if ($sys === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    $name = argString($cmdArgs, 'name') ?? '';
    $pass = argString($cmdArgs, 'pass') ?? '';
    $netId = $sys->network->id;
    $lowered = mb_strtolower($name);

    if ($name === '' || mb_strlen($name) > 30) {
        $bot->pm($args->nick, "invalid name (1-30 chars)");
        return;
    }
    if (strlen($pass) < 6) {
        $bot->pm($args->nick, "password must be at least 6 characters");
        return;
    }

    $chain = $sys->svc->engineNames();
    if (in_array('account-tag', $chain, true) || in_array('whox', $chain, true)) {
        $bot->pm($args->nick, "identities on this network are automatic (services) — no registration needed; just use a gated command");
        return;
    }

    if ($sys->repos->users->findForNetwork($netId, $lowered) !== null) {
        $bot->pm($args->nick, "that name is taken");
        return;
    }

    $known = servicesAccountUser($sys, $args->account);
    if ($known !== null) {
        $bot->pm($args->nick, "you are already known as {$known->name} — services identities are automatic");
        return;
    }

    $user = new UserEntity();
    $user->network_id = $netId;
    $user->name = $name;
    $user->nameLowered = $lowered;
    $user->passHash = ManualEngine::hashPassword($pass);
    $sys->em->persist($user);
    $sys->em->flush();

    storeHostmask($sys, $user, $args);
    $sys->svc->bind($netId, mb_strtolower($args->nick), $user->id, ManualEngine::PROVENANCE);
    $bot->pm($args->nick, "registered");
}

#[PrivCmd("auth")]
#[Syntax("<name> <pass>")]
function cmd_auth(\Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    $sys = resolveUserSystem($bot);
    if ($sys === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    $name = argString($cmdArgs, 'name') ?? '';
    $pass = argString($cmdArgs, 'pass') ?? '';
    $netId = $sys->network->id;

    $user = $sys->em->getRepository(UserEntity::class)->findOneBy([
        'network_id' => $netId,
        'nameLowered' => mb_strtolower($name),
    ]);
    if ($user === null || !ManualEngine::verifyPassword($pass, $user->passHash)) {
        echo "auth failed for '" . mb_strtolower($name) . "' from {$args->fullhost}\n";
        $bot->pm($args->nick, "auth failed");
        return;
    }

    $known = servicesAccountUser($sys, $args->account);
    if ($known !== null && $known->id !== $user->id) {
        $bot->pm($args->nick, "you are already known as {$known->name} — services identities are automatic");
        return;
    }

    $sys->svc->bind($netId, mb_strtolower($args->nick), $user->id, ManualEngine::PROVENANCE);
    storeHostmask($sys, $user, $args);
    $bot->pm($args->nick, "authed as {$user->name}");
}

//a setting for if hostmask should be remembered or they need to auth every upon connection
#[PrivCmd("paranoid")]
#[Syntax("[state]")]
function paranoid(\Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    $sys = resolveUserSystem($bot);
    if ($sys === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    $binding = $sys->svc->binding($sys->network->id, mb_strtolower($args->nick));
    if ($binding === null) {
        $bot->pm($args->nick, "auth first");
        return;
    }
    $user = $sys->em->find(UserEntity::class, $binding['user_id']);
    if ($user === null) {
        $bot->pm($args->nick, "auth first");
        return;
    }
    $state = argString($cmdArgs, 'state');
    if ($state === null) {
        $user->paranoid = !$user->paranoid;
    } elseif (strtolower($state) === 'on') {
        $user->paranoid = true;
    } elseif (strtolower($state) === 'off') {
        $user->paranoid = false;
    } else {
        $bot->pm($args->nick, "usage: paranoid [on|off]");
        return;
    }
    $sys->em->flush();
    if ($user->paranoid) {
        // paranoid forces manual auth each connect: any stored mask
        // would keep resolving through the hostmask engine, so drop it
        // now (the engine also skips paranoid-owned rows as a second
        // line of defense for masks stored before the toggle)
        $sys->repos->masks->deleteForUser($user->id);
        $bot->pm($args->nick, "paranoid is now on (stored hostmasks removed)");
    } else {
        $bot->pm($args->nick, "paranoid is now off");
    }
}

#[PrivCmd("pass")]
#[Syntax("<old> <new>")]
function pass(\Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    $sys = resolveUserSystem($bot);
    if ($sys === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    $binding = $sys->svc->binding($sys->network->id, mb_strtolower($args->nick));
    if ($binding === null) {
        $bot->pm($args->nick, "auth first");
        return;
    }
    $user = $sys->em->find(UserEntity::class, $binding['user_id']);
    if ($user === null) {
        $bot->pm($args->nick, "auth first");
        return;
    }
    if (!ManualEngine::verifyPassword(argString($cmdArgs, 'old') ?? '', $user->passHash)) {
        $bot->pm($args->nick, "auth failed");
        return;
    }
    $user->passHash = ManualEngine::hashPassword(argString($cmdArgs, 'new') ?? '');
    $sys->em->flush();
    $bot->pm($args->nick, "password updated");
}

/**
 * The bundle's link repo, null when the wiring did not provide one
 * (production always wires it via UserSystemFactory; direct test
 * constructions may not) — link commands reply "user system not
 * ready" in that case, the same incomplete-wiring refusal
 * resolveUserSystem produces.
 */
function linkRepo(UserSystem $sys): ?UserLinkRepo
{
    return $sys->repos->links;
}

/**
 * Network name for a network id (link rows and redeemed pairing
 * shapes carry only the id), with a stable fallback for the
 * unreachable deleted-network case.
 */
function networkName(UserSystem $sys, int $networkId): string
{
    $net = $sys->em->find(Network::class, $networkId);
    return $net instanceof Network ? $net->name : "network $networkId";
}

/**
 * Creation date of the link row pairing two users (either order),
 * null when no row exists — the "linked since" the .links reply
 * shows.
 */
function linkCreated(UserSystem $sys, int $userA, int $userB): ?\DateTimeImmutable
{
    [$a, $b] = $userA < $userB ? [$userA, $userB] : [$userB, $userA];
    $row = $sys->em->getRepository(UserLink::class)->findOneBy(['user_a' => $a, 'user_b' => $b]);
    return $row instanceof UserLink ? $row->created : null;
}

/**
 * Cross-network pairing handshake (#135): with no code argument the
 * resolved speaker's account is issued a single-use 6-char code
 * (NOTICE to the nick, 15-minute expiry); with a code the speaker's
 * row is linked to the row that issued it. Multiple pending codes
 * per account are allowed (deliberate: each is single-use with its
 * own expiry, so a re-issue never silently invalidates an older
 * code). The pairing side gets no push in v1 — the confirm points
 * the redeemer at .links, which is also the pairing side's
 * confirm-on-next-contact. Refusals (self, already linked, vanished
 * origin row) peek before redeeming so a refused code is never
 * burned; redeem itself deletes only on success.
 */
#[PrivCmd("link")]
#[Syntax("[code]")]
function link(\Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    $sys = resolveUserSystem($bot);
    if ($sys === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    $user = resolveSpeaker($sys, $args, $bot);
    if ($user === null) {
        $bot->pm($args->nick, "auth required");
        return;
    }
    $code = argString($cmdArgs, 'code');
    if ($code === null) {
        // issue path: the code is proof of control of THIS identity
        $issued = LinkPairing::issue($sys->netId(), $user->id, $user->name);
        $bot->notice($args->nick, "your pairing code: $issued");
        $bot->pm($args->nick, "code issued — authenticate on the other network and PM me: .link $issued (expires in 15 minutes)");
        return;
    }

    $repo = linkRepo($sys);
    if ($repo === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    // the store is synchronous, so peek -> checks -> redeem cannot
    // interleave with another redemption of the same code
    $origin = LinkPairing::peek($code);
    if ($origin === null) {
        $bot->pm($args->nick, "unknown or expired code");
        return;
    }
    if ($origin['user_id'] === $user->id) {
        $bot->pm($args->nick, "that code was issued by this account — pair two different accounts");
        return;
    }
    $originUser = $sys->em->find(UserEntity::class, $origin['user_id']);
    if (!$originUser instanceof UserEntity) {
        // the issuing row vanished inside the 15-minute window
        $bot->pm($args->nick, "the account that issued that code no longer exists");
        return;
    }
    if ($repo->areLinked($origin['user_id'], $user->id)) {
        $bot->pm($args->nick, "already linked with {$origin['account']}");
        return;
    }
    $redeemed = LinkPairing::redeem($code, $sys->netId(), $user->id);
    if ($redeemed === null) {
        // only reachable when expiry landed between peek and redeem
        $bot->pm($args->nick, "unknown or expired code");
        return;
    }
    $repo->link($origin['user_id'], $user->id, $user->name);
    $bot->pm($args->nick, "linked with {$origin['account']} on " . networkName($sys, $origin['network_id'])
        . " — tell them to run .links");
}

/**
 * List the caller's direct link partners: network, account name,
 * linked-since (spec §User flow 3). Direct partners only — a
 * partner's own partners never appear (v1 has no transitive
 * evaluation). Empty list gets the "no linked accounts" line.
 */
#[PrivCmd("links")]
function links(\Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    $sys = resolveUserSystem($bot);
    if ($sys === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    $user = resolveSpeaker($sys, $args, $bot);
    if ($user === null) {
        $bot->pm($args->nick, "auth required");
        return;
    }
    $repo = linkRepo($sys);
    if ($repo === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    $partners = $repo->partnersOf($user->id);
    if ($partners === []) {
        $bot->pm($args->nick, "no linked accounts");
        return;
    }
    foreach ($partners as $partner) {
        // partnersOf's interface promise is loose objects; the repo
        // contract hydrates User entities — skip anything else
        if (!$partner instanceof UserEntity) {
            continue;
        }
        $since = linkCreated($sys, $user->id, $partner->id);
        $sinceText = $since !== null ? $since->format('Y-m-d') : 'unknown';
        $bot->pm($args->nick, "linked: {$partner->name} on " . networkName($sys, $partner->network_id)
            . " (since $sinceText)");
    }
}

/**
 * Remove a direct link by partner name; either side may unlink, so
 * matching the CALLER's partners covers both directions (spec
 * §User flow 4). A name matching several partners (the same account
 * name on different networks) lists the candidates with their
 * networks instead of guessing; the removal is immediate, the next
 * flag check reflects it.
 */
#[PrivCmd("unlink")]
#[Syntax("<name>")]
function unlink(\Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    $sys = resolveUserSystem($bot);
    if ($sys === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    $user = resolveSpeaker($sys, $args, $bot);
    if ($user === null) {
        $bot->pm($args->nick, "auth required");
        return;
    }
    $repo = linkRepo($sys);
    if ($repo === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    $name = mb_strtolower(argString($cmdArgs, 'name') ?? '');
    $matches = [];
    foreach ($repo->partnersOf($user->id) as $partner) {
        if ($partner instanceof UserEntity && $partner->nameLowered === $name) {
            $matches[] = $partner;
        }
    }
    if ($matches === []) {
        $bot->pm($args->nick, 'no linked account named ' . (argString($cmdArgs, 'name') ?? ''));
        return;
    }
    if (count($matches) > 1) {
        $bot->pm($args->nick, "multiple linked accounts match that name:");
        foreach ($matches as $partner) {
            $bot->pm($args->nick, "linked: {$partner->name} on " . networkName($sys, $partner->network_id));
        }
        return;
    }
    $partner = $matches[0];
    $repo->unlink($user->id, $partner->id);
    $bot->pm($args->nick, "unlinked from {$partner->name} on " . networkName($sys, $partner->network_id));
}

//flags are acls in Access
#[PrivCmd("setflags")]
#[Acl("admin")]
#[Syntax("<name> <ops>...")]
function addadmin(\Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    applyFlagOps('set', $args, $bot, $cmdArgs);
}

#[PrivCmd("addflags")]
#[Acl("admin")]
#[Syntax("<name> <ops>...")]
function addflags(\Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    applyFlagOps('add', $args, $bot, $cmdArgs);
}

#[PrivCmd("delflags")]
#[Acl("admin")]
#[Syntax("<name> <ops>...")]
function delflags(\Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    applyFlagOps('del', $args, $bot, $cmdArgs);
}

/**
 * Shared body for setflags/addflags/delflags: resolves the target
 * user, applies User::applyFlag per token and replies with the
 * resulting flags. set-mode honors per-token +/- (plus the CLI's
 * ^/! removal spellings, normalized to '-'), bare tokens add; add/del
 * modes force their op on every token.
 */
function applyFlagOps(string $mode, \Irc\Event\UserEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    $sys = resolveUserSystem($bot);
    if ($sys === null) {
        $bot->pm($args->nick, "user system not ready");
        return;
    }
    $name = argString($cmdArgs, 'name') ?? '';
    // target resolution (issue #143): '<nick>' resolves via the identity
    // system, '*account' hits the account row directly (creating it on
    // services-capable chains)
    try {
        $user = TargetResolver::resolve($sys, $bot, $name);
    } catch (TargetResolutionException $e) {
        $bot->pm($args->nick, $e->getMessage());
        return;
    }
    /** @var list<string> $tokens */
    $tokens = preg_split('/\s+/', trim(argString($cmdArgs, 'ops') ?? '')) ?: [];
    $tokens = array_values(array_filter($tokens, static fn (string $t): bool => $t !== ''));
    if ($tokens === []) {
        $bot->pm($args->nick, "no flags given");
        return;
    }
    // validate the whole batch against the flag registry before touching
    // anything (all-or-nothing), like the user:flags CLI and cflags
    /** @var list<array{0: '+'|'-', 1: string}> $parsed */
    $parsed = [];
    $unknown = [];
    foreach ($tokens as $token) {
        [$op, $flag] = flagOp($mode, $token);
        $parsed[] = [$op, $flag];
        if (!Flags::defined($flag)) {
            $unknown[] = $flag;
        }
    }
    if ($unknown !== []) {
        $bot->pm($args->nick, 'unknown flag(s): ' . Flags::formatList(array_values(array_unique($unknown)))
            . ' (valid: ' . Flags::formatList(array_keys(Flags::definitions())) . ')');
        return;
    }
    try {
        foreach ($parsed as [$op, $flag]) {
            $user->flags = UserEntity::applyFlag($user->flags, $op, $flag);
        }
    } catch (\InvalidArgumentException $e) {
        $bot->pm($args->nick, $e->getMessage());
        return;
    }
    $sys->em->flush();
    $flags = Flags::formatList($user->flags);
    $bot->pm($args->nick, "flags for {$user->name}: " . ($flags === '' ? '(none)' : $flags));
}

/**
 * Turn one user-supplied token into an applyFlag op pair. set-mode
 * honors +/-/^/! signs (bare token adds, like the user:flags CLI),
 * add/del modes force their op and strip any leading signs.
 *
 * @return array{0: '+'|'-', 1: string}
 */
function flagOp(string $mode, string $token): array
{
    if ($mode === 'add') {
        return ['+', ltrim($token, '+')];
    }
    if ($mode === 'del') {
        return ['-', ltrim($token, "-^!")];
    }
    $sign = substr($token, 0, 1);
    if ($sign === '+' || $sign === '-' || $sign === '^' || $sign === '!') {
        return [$sign === '+' ? '+' : '-', substr($token, 1)];
    }
    return ['+', $token];
}

/**
 * Channel-scoped flag grants (spec 2026-09-27): .cflags <user> [ops].
 * Viewing shows the target's grants in this channel; ops follow the
 * user:flags syntax (+flag / -flag / bare flag adds; ^ and ! also
 * remove). A granter may only grant or revoke flags they themselves
 * pass in THIS channel (network flags union channel grants, groups
 * expanded) — bot admins pass everything via the admin wildcard, and
 * a registered superadmin before-hook passes everything too (checked
 * first, mirroring Acl::middleware's channel path — #140).
 * Empty grant rows are deleted. All-or-nothing: any invalid or
 * un-permitted op refuses the whole batch and persists nothing.
 */
#[Cmd("cflags")]
#[Syntax("<user> [ops]...")]
function cflags(\Irc\Event\ChatEvent $args, \Irc\Client $bot, \knivey\cmdr\Args $cmdArgs): void
{
    $sys = resolveUserSystem($bot);
    if ($sys === null) {
        $bot->msg($args->chan, "user system not ready");
        return;
    }
    $chanEntity = $sys->channelByName($args->chan);
    if ($chanEntity === null) {
        $bot->msg($args->chan, "I'm not configured for this channel");
        return;
    }

    // resolve the granter like the wireAccess resolver does (and cmd_auth
    // ends up doing via bind): identity service first, entity second
    $hit = $sys->svc->resolve(new ResolveContext(
        networkId: $sys->netId(),
        nick: $args->nick,
        nickLowered: mb_strtolower($args->nick),
        identHost: $args->identhost,
        account: $args->account,
        client: $bot,
        allowCreate: true,
    ));
    if ($hit === null) {
        $bot->msg($args->chan, "auth required");
        return;
    }
    $granter = $sys->em->find(UserEntity::class, $hit['user_id']);
    if ($granter === null) {
        $bot->msg($args->chan, "auth required");
        return;
    }

    // what the granter passes HERE: network flags union their own grant
    $granterGrant = $sys->repos->channelFlags->findForChannelUser($chanEntity->id, $granter->id);
    $granterUnion = array_merge(
        Access::flagArray($granter),
        $granterGrant !== null ? Access::flagArray($granterGrant) : [],
    );

    // target resolution (issue #143): '<nick>' resolves via the identity
    // system, '*account' hits the account row directly (creating it on
    // services-capable chains) — findForNetwork's interface only promises
    // {id}, so hydrate the full entity for the name and the grant row
    // (identity-map hit, no query)
    try {
        $target = TargetResolver::resolve($sys, $bot, (string) argString($cmdArgs, 'user'));
    } catch (TargetResolutionException $e) {
        $bot->msg($args->chan, $e->getMessage());
        return;
    }

    $ops = trim(argString($cmdArgs, 'ops') ?? '');
    if ($ops === '') {
        // view mode: show the target's grants in this channel
        $row = $sys->repos->channelFlags->findForChannelUser($chanEntity->id, $target->id);
        $flagsList = $row !== null ? Flags::formatList(Access::flagArray($row)) : '';
        $bot->msg($args->chan, "flags for {$target->name} in {$args->chan}: " . ($flagsList === '' ? 'none' : $flagsList));
        return;
    }

    /** @var list<string> $tokens */
    $tokens = preg_split('/\s+/', $ops) ?: [];
    $tokens = array_values(array_filter($tokens, static fn (string $t): bool => $t !== ''));

    // validate the whole batch before touching anything (all-or-nothing)
    /** @var list<array{0: '+'|'-', 1: string}> $pairs */
    $pairs = [];
    $unknown = [];
    foreach ($tokens as $token) {
        [$op, $flag] = flagOp('set', $token);
        $pairs[] = [$op, $flag];
        if (!Flags::defined($flag)) {
            $unknown[] = $flag;
        }
    }
    $errors = [];
    if ($unknown !== []) {
        $errors[] = 'unknown flag(s): ' . Flags::formatList(array_values(array_unique($unknown)))
            . ' (valid: ' . Flags::formatList(array_keys(Flags::definitions())) . ')';
    }
    foreach ($pairs as [, $flag]) {
        // the superadmin before-hook bypasses the channel-union check
        // too (owner can never be locked out) — checked first, same
        // gate rule and order as Acl::middleware's channel path
        // Linked identities (#135): a direct partner's network-tier
        // flags satisfy the granter gate too — local union first
        // (above), partners second; the granter's own channel grant
        // stays local ($granterUnion above already holds it)
        if (Flags::defined($flag) && !Access::beforeAllows($granter) && !Flags::passes($granterUnion, $flag)
            && !Access::anyHasFlag($sys->linkedUsers($granter), $flag)) {
            $errors[] = "you can't change {$flag} here";
        }
    }
    $errors = array_values(array_unique($errors));
    if ($errors !== []) {
        $bot->msg($args->chan, implode('; ', $errors));
        return;
    }

    // find-or-create the grant row. The channel-flags repo interface
    // returns a loose {id, flags} shape (fakes in tests may not return
    // entities); the mutation path needs the managed ChannelFlag
    // itself, so it goes through the EM — the same findOneBy the
    // Doctrine repo runs
    $isNew = false;
    $row = $sys->em->getRepository(ChannelFlag::class)->findOneBy([
        'channel_id' => $chanEntity->id,
        'user_id' => $target->id,
    ]);
    if ($row === null) {
        $row = new ChannelFlag();
        $row->channel_id = $chanEntity->id;
        $row->user_id = $target->id;
        $row->addedBy = $granter->name;
        $isNew = true;
    }
    foreach ($pairs as [$op, $flag]) {
        $row->flags = UserEntity::applyFlag($row->flags, $op, $flag);
    }
    if ($row->flags === []) {
        // empty grant rows are deleted (and a never-persisted row has
        // nothing to remove)
        if (!$isNew) {
            $sys->em->remove($row);
            $sys->em->flush();
        }
        $bot->msg($args->chan, "flags for {$target->name} in {$args->chan}: none");
        return;
    }
    if ($isNew) {
        $sys->em->persist($row);
    }
    $sys->em->flush();
    $bot->msg($args->chan, "flags for {$target->name} in {$args->chan}: " . Flags::formatList($row->flags));
}
