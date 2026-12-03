<?php
namespace Tests\User;

// tests/User/LinkPairingTest.php — #135 task 3: the in-memory pairing
// store behind the .link handshake. Codes are process-wide static state
// (one bot process runs every network, so a code issued on network A's
// bundle must redeem on network B's bundle — no per-bundle isolation).
// Pure unit: no DB, no router. Expiry and collision-safety are driven
// through a reflection-seeded store (the 15-minute wait and the RNG
// draw are not otherwise reachable), same honest-injection reasoning
// as the IdentityCache tests: seeding private state is the only way to
// make the clock and the alphabet do exactly what the test needs.
// Every test resets in setUp AND tearDown so the static store never
// leaks between tests (or into later suites in the same PHP process).

use library\user\LinkPairing;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class LinkPairingTest extends TestCase
{
    private const NET_A = 1;
    private const NET_B = 2;

    protected function setUp(): void
    {
        LinkPairing::reset();
    }

    protected function tearDown(): void
    {
        LinkPairing::reset();
    }

    /**
     * Seed the static store with raw entries (code => internal shape).
     *
     * @param array<string, array{user_id: int, account: string, network_id: int, expires_at: int}> $entries
     */
    private static function seedStore(array $entries): void
    {
        $prop = new ReflectionProperty(LinkPairing::class, 'codes');
        $prop->setValue(null, $entries);
    }

    /**
     * Raw read of the static store.
     *
     * @return array<string, array{user_id: int, account: string, network_id: int, expires_at: int}>
     */
    private static function readStore(): array
    {
        $prop = new ReflectionProperty(LinkPairing::class, 'codes');
        /** @var array<string, array{user_id: int, account: string, network_id: int, expires_at: int}> $value */
        $value = $prop->getValue(null);
        return $value;
    }

    /**
     * One live internal entry for a (user, network, account).
     *
     * @return array{user_id: int, account: string, network_id: int, expires_at: int}
     */
    private static function entry(int $networkId, int $userId, string $account, int $expiresAt): array
    {
        return [
            'user_id' => $userId,
            'account' => $account,
            'network_id' => $networkId,
            'expires_at' => $expiresAt,
        ];
    }

    public function testIssueReturnsSixCharAlphanumericCode(): void
    {
        $code = LinkPairing::issue(self::NET_A, 5, 'Boss');
        // 6 chars, exactly the [A-Za-z0-9] alphabet — the shape the
        // e2e harness's notice regex also pins
        $this->assertSame(1, preg_match('/^[A-Za-z0-9]{6}$/', $code));
        $this->assertSame(6, strlen($code));
    }

    public function testIssuedCodesAreUniqueWithFullAlphabetCoverage(): void
    {
        // 200 draws: uniqueness is guaranteed by regenerate-while-exists
        // (a birthday collision inside the store must never surface),
        // and the combined pool should touch digits, lowercase and
        // uppercase — a sanity check that the alphabet is the full 62,
        // not a degenerate subset
        $codes = [];
        for ($i = 0; $i < 200; $i++) {
            $codes[] = LinkPairing::issue(self::NET_A, 5, 'Boss');
        }
        $this->assertCount(200, array_unique($codes));
        $pool = implode('', $codes);
        $this->assertSame(1, preg_match('/[0-9]/', $pool));
        $this->assertSame(1, preg_match('/[a-z]/', $pool));
        $this->assertSame(1, preg_match('/[A-Z]/', $pool));
    }

    public function testIssueExpiryIsFifteenMinutesOut(): void
    {
        // the reply text hardcodes "expires in 15 minutes" — pin the
        // store's TTL to 900s (bounds absorb the clock tick between
        // the time() captures around the call)
        $before = time();
        $code = LinkPairing::issue(self::NET_A, 5, 'Boss');
        $after = time();
        $store = self::readStore();
        $this->assertArrayHasKey($code, $store);
        $this->assertGreaterThanOrEqual($before + 900, $store[$code]['expires_at']);
        $this->assertLessThanOrEqual($after + 900, $store[$code]['expires_at']);
    }

    public function testPeekReturnsTheOriginShapeForALiveCode(): void
    {
        $code = LinkPairing::issue(self::NET_A, 7, 'Boss');
        // exactly the origin shape the redeem command consumes — no
        // extra keys (expires_at is internal)
        $this->assertSame(
            ['user_id' => 7, 'account' => 'Boss', 'network_id' => self::NET_A],
            LinkPairing::peek($code),
        );
    }

    public function testPeekIsNullForUnknownCode(): void
    {
        // fresh reset store: zzzzzz cannot have been issued
        $this->assertNull(LinkPairing::peek('zzzzzz'));
    }

    public function testRedeemReturnsTheOriginShapeAndConsumesTheCode(): void
    {
        $code = LinkPairing::issue(self::NET_A, 7, 'Boss');

        $origin = LinkPairing::redeem($code, self::NET_B, 9);
        $this->assertSame(
            ['user_id' => 7, 'account' => 'Boss', 'network_id' => self::NET_A],
            $origin,
        );

        // single-use: consumed means gone — peek and a second redeem
        // both see nothing
        $this->assertNull(LinkPairing::peek($code));
        $this->assertNull(LinkPairing::redeem($code, self::NET_B, 9));
        $this->assertArrayNotHasKey($code, self::readStore());
    }

    public function testRedeemIsNullForUnknownCode(): void
    {
        $this->assertNull(LinkPairing::redeem('zzzzzz', self::NET_B, 9));
    }

    public function testRedeemRefusesSelfRedemptionWithoutConsumingTheCode(): void
    {
        // the origin row redeeming its own code would be a self-link;
        // the store refuses (null) but leaves the code live so a real
        // redemption from a different row can still follow
        $code = LinkPairing::issue(self::NET_A, 7, 'Boss');

        $this->assertNull(LinkPairing::redeem($code, self::NET_A, 7));
        $this->assertNotNull(LinkPairing::peek($code));

        $origin = LinkPairing::redeem($code, self::NET_B, 9);
        $this->assertSame(
            ['user_id' => 7, 'account' => 'Boss', 'network_id' => self::NET_A],
            $origin,
        );
    }

    public function testExpiredCodesPeekAndRedeemNullAndArePrunedLazily(): void
    {
        // seed one expired entry (expired a second ago) and one live
        // entry: reads treat the expired one as unknown, and the lazy
        // prune drops it from the store while the live one survives
        $expired = 'AbCdEf';
        $live = 'UvWxYz';
        self::seedStore([
            $expired => self::entry(self::NET_A, 7, 'Boss', time() - 1),
            $live => self::entry(self::NET_B, 9, 'Bee', time() + 900),
        ]);

        $this->assertNull(LinkPairing::peek($expired));
        $this->assertNull(LinkPairing::redeem($expired, self::NET_B, 9));

        $store = self::readStore();
        $this->assertArrayNotHasKey($expired, $store);
        $this->assertArrayHasKey($live, $store);
        $this->assertNotNull(LinkPairing::peek($live));
    }

    public function testIssueNeverCollidesWithCodesAlreadyInTheStore(): void
    {
        // a seeded store full of live codes: every draw that lands on
        // an occupied code must regenerate, so the issued code is
        // never one of the seeded ones and never clobbers them
        $seeded = [];
        for ($i = 0; $i < 500; $i++) {
            $code = '';
            do {
                $code = substr(str_shuffle(
                    '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz'
                ), 0, 6);
            } while (isset($seeded[$code]));
            $seeded[$code] = self::entry(self::NET_A, 7, 'Boss', time() + 900);
        }
        self::seedStore($seeded);

        $code = LinkPairing::issue(self::NET_B, 9, 'Bee');
        $this->assertArrayNotHasKey($code, $seeded);
        // the 500 seeded entries are intact — issue only ADDS a code
        $store = self::readStore();
        $this->assertCount(501, $store);
        $probe = array_key_first($seeded);
        $this->assertNotNull(LinkPairing::peek($probe));
    }

    public function testResetDropsAllPendingCodes(): void
    {
        $code = LinkPairing::issue(self::NET_A, 7, 'Boss');
        $this->assertNotNull(LinkPairing::peek($code));

        LinkPairing::reset();

        $this->assertNull(LinkPairing::peek($code));
        $this->assertSame([], self::readStore());
    }
}
