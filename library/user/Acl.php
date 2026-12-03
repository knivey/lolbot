<?php

namespace library\user;

use knivey\cmdr\Cmdr;
use knivey\cmdr\MiddlewareAttribute;
use knivey\cmdr\Request;

/**
 * Command attribute that attaches the acl middleware, gating the command
 * behind an Access flag: #[Acl("botadmin")]. The channel-scoped form
 * #[Acl("flag", channel: true)] instead resolves the channel from the
 * command's ChatEvent and checks the user's network flags UNION that
 * channel's grants, so a flag can be handed out in one channel only.
 *
 * Fail-closed: until the user system exists no resolver is registered with
 * Access::userResolver(), so no user resolves and every gated command denies.
 */
#[\Attribute(\Attribute::IS_REPEATABLE | \Attribute::TARGET_FUNCTION | \Attribute::TARGET_METHOD)]
class Acl implements MiddlewareAttribute
{
    public function __construct(public string $flag, public bool $channel = false)
    {
    }

    public function name(): string
    {
        return 'acl';
    }

    /** @return array{flag: string, channel: bool} */
    public function args(): array
    {
        return ['flag' => $this->flag, 'channel' => $this->channel];
    }

    /**
     * Register the acl middleware alias on a router (per-bot, from
     * BotManager::spawn()). Defined here instead of user.php so it is
     * reachable via the PSR-4 autoloader without loading user.php's stub
     * commands into the bot.
     */
    public static function register(Cmdr $router): void
    {
        $router->aliasMiddleware('acl', self::middleware(...));
    }

    static function middleware(Request $req, callable $next, mixed ...$mwArgs): mixed
    {
        $flag = $mwArgs['flag'] ?? '';
        if (!is_string($flag)) {
            $flag = '';
        }
        $channelMode = ($mwArgs['channel'] ?? false) === true;

        $event = null;
        foreach ($req->extraArgs as $extra) {
            if ($extra instanceof \Irc\Event\UserEvent) {
                $event = $extra;
                break;
            }
        }

        if ($channelMode) {
            if (!$event instanceof \Irc\Event\ChatEvent || $event->chan === '') {
                return "channel only";
            }
            $user = Access::resolveUser($req->extraArgs);
            if (!is_object($user)) {
                return "auth required";
            }
            $sender = $event->sender;
            $us = ($sender instanceof \Irc\Client && $sender->userSystem instanceof UserSystem)
                ? $sender->userSystem : null;
            if ($us === null) {
                return "user system not ready";
            }
            $chanEntity = $us->channelByName($event->chan);
            if ($chanEntity === null) {
                return "not configured for this channel";
            }
            $grant = $us->repos->channelFlags->findForChannelUser($chanEntity->id, $user->id ?? 0);
            $union = array_merge(Access::flagArray($user), is_object($grant) && is_array($grant->flags ?? null) ? $grant->flags : []);
            // the superadmin before-hook bypasses channel checks too (owner
            // can never be locked out) — same gate rule as network scope
            // Linked identities (#135): a direct partner's network-tier
            // flags satisfy the requester's gate too — local check first
            // (the union above), partners second; the user's own channel
            // grant stays local (only it was merged into $union)
            if (
                !Access::beforeAllows($user, $req)
                && !Flags::passes($union, $flag)
                && !self::linkedPartnerAllows($us, $user, $flag)
            ) {
                return "access denied";
            }
            return $next($req);
        }

        $user = Access::resolveUser($req->extraArgs);
        if (!is_object($user)) {
            return "auth required";
        }
        if (!Access::allowed($flag, $user, $req)
            && !self::linkedPartnerAllows(self::eventUserSystem($event), $user, $flag)
        ) {
            return "access denied";
        }
        return $next($req);
    }

    /**
     * The user-system bundle the request's UserEvent sender carries
     * (the same client the channel path reads its bundle from), null
     * when the request carries no user event or the sender has no
     * bundle wired — no bundle means no link repo to consult.
     */
    private static function eventUserSystem(?\Irc\Event\UserEvent $event): ?UserSystem
    {
        $sender = $event?->sender;
        return ($sender instanceof \Irc\Client && $sender->userSystem instanceof UserSystem)
            ? $sender->userSystem : null;
    }

    /**
     * Linked-identity union clause (#135): true when any direct partner
     * of the requesting user carries $flag — the partner's NETWORK-tier
     * flags; channel grants never cross a link. False whenever there is
     * no bundle to consult or the resolved user is not a User entity,
     * so unlinked users (and stub user shapes) behave exactly as
     * before the link feature existed.
     */
    private static function linkedPartnerAllows(?UserSystem $us, object $user, string $flag): bool
    {
        if ($us === null || !$user instanceof \lolbot\entities\User) {
            return false;
        }
        return Access::anyHasFlag($us->linkedUsers($user), $flag);
    }
}
