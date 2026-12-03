<?php

namespace library\user;

/*
 * Channel-scoped access checks for scripts that gate by flag in the
 * channel a command ran in (e.g. the .set/.unset settings commands).
 *
 * Semantics are the acl middleware's channel mode expressed as a pure
 * predicate over a resolved user: the Channel row for the bot in that
 * channel must exist (a channel the bot isn't configured for denies),
 * the check set is the user's network flags UNION their channel_flags
 * grant for THAT channel, and the Access before-hook (superadmin)
 * short-circuits — the owner can never be locked out of a channel they
 * can already speak in, mirroring Acl::middleware()'s channel path.
 */
class ChannelAccess
{
    public static function passesInChannel(UserSystem $us, object $user, string $chan, string $flag): bool
    {
        $channel = $us->channelByName($chan);
        if ($channel === null) {
            return false;
        }
        if (Access::beforeAllows($user)) {
            return true;
        }
        $grant = $us->repos->channelFlags->findForChannelUser($channel->id, (int) ($user->id ?? 0));
        $union = array_merge(
            Access::flagArray($user),
            $grant !== null ? Access::flagArray($grant) : [],
        );
        // local check first: own network flags union own channel grant
        // ($union). Linked identities (#135) extend only the network-tier
        // leg — a direct partner's network flags satisfy the gate — while
        // channel grants stay local: only the user's own grant row was
        // merged above, and the partner clause below reads network flags
        // only. Flags::passes is monotone over flag sets, so checking the
        // partners separately is the same as merging them into $union.
        return Flags::passes($union, $flag)
            || ($user instanceof \lolbot\entities\User && Access::anyHasFlag($us->linkedUsers($user), $flag));
    }
}
