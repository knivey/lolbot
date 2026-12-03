<?php

namespace library\user;

/*
 * In-memory pairing store behind the .link handshake (#135): a code
 * issued on one network's bundle must redeem on any other network's
 * bundle, because ONE bot process runs every network — hence the
 * process-wide static store instead of per-bundle state. A restart
 * drops pending pairings; users just re-run .link.
 *
 * Entry shape (internal): [user_id, account, network_id, expires_at].
 * Codes are 6 chars [A-Za-z0-9], single-use (deleted on successful
 * redeem), 15-minute expiry pruned lazily on every store touch, and
 * collision-safe (issue regenerates while the drawn code exists).
 */

final class LinkPairing
{
    private const CODE_LEN = 6;
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    private const TTL = 900; // 15 minutes, matching the command's reply text

    /**
     * Live codes keyed by code. Static on purpose: process-wide, so
     * codes cross bundles/networks. reset() clears it for tests.
     *
     * @var array<string, array{user_id: int, account: string, network_id: int, expires_at: int}>
     */
    private static array $codes = [];

    /**
     * Issue a single-use code for (userId on networkId) carrying the
     * account name for replies. Collision-safe: a draw that lands on
     * an occupied code is regenerated until it is free, so the
     * returned code is always fresh.
     */
    public static function issue(int $networkId, int $userId, string $accountName): string
    {
        self::prune();
        do {
            $code = self::randomCode();
        } while (isset(self::$codes[$code]));
        self::$codes[$code] = [
            'user_id' => $userId,
            'account' => $accountName,
            'network_id' => $networkId,
            'expires_at' => time() + self::TTL,
        ];
        return $code;
    }

    /**
     * Read a code's origin without consuming it: exactly
     * {user_id, account, network_id} (the shape the redeem path
     * builds the link from), or null when the code is unknown,
     * expired or already redeemed.
     *
     * @return array{user_id: int, account: string, network_id: int}|null
     */
    public static function peek(string $code): ?array
    {
        $entry = self::live($code);
        if ($entry === null) {
            return null;
        }
        return ['user_id' => $entry['user_id'], 'account' => $entry['account'], 'network_id' => $entry['network_id']];
    }

    /**
     * Redeem a code: validates it is live and that the redeeming row
     * (fromNetworkId, fromUserId) is not the origin row itself — a
     * row linking to itself is not a pair — then deletes it
     * (single-use) and returns the origin shape. Null on unknown,
     * expired, consumed, or self-redemption; a refused redemption
     * never consumes the code.
     *
     * @return array{user_id: int, account: string, network_id: int}|null
     */
    public static function redeem(string $code, int $fromNetworkId, int $fromUserId): ?array
    {
        $entry = self::live($code);
        if ($entry === null) {
            return null;
        }
        // user ids are global, so the (network, user) pair IS the row;
        // a user row belongs to exactly one network, making the AND
        // exact — the origin row never redeems its own code
        if ($entry['user_id'] === $fromUserId && $entry['network_id'] === $fromNetworkId) {
            return null;
        }
        unset(self::$codes[$code]);
        return ['user_id' => $entry['user_id'], 'account' => $entry['account'], 'network_id' => $entry['network_id']];
    }

    /**
     * Clear the whole store (tests and any future reset hook).
     */
    public static function reset(): void
    {
        self::$codes = [];
    }

    /**
     * Entry for a live (unexpired) code, pruning first so expired
     * entries never answer and are dropped from the store on touch.
     *
     * @return array{user_id: int, account: string, network_id: int, expires_at: int}|null
     */
    private static function live(string $code): ?array
    {
        self::prune();
        return self::$codes[$code] ?? null;
    }

    /**
     * Drop entries whose expiry has passed. Lazy: every store touch
     * sweeps, so a quiet process never accumulates stale codes.
     */
    private static function prune(): void
    {
        $now = time();
        foreach (self::$codes as $code => $entry) {
            if ($entry['expires_at'] <= $now) {
                unset(self::$codes[$code]);
            }
        }
    }

    /**
     * One uniform 6-char [A-Za-z0-9] draw (random_int: CSPRNG).
     */
    private static function randomCode(): string
    {
        $out = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::CODE_LEN; $i++) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }
        return $out;
    }
}
