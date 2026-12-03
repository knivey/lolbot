# User Account Linking Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Cross-network account linking (#135): a `user_links` peer table, union flag evaluation, cascading user settings, the PM pairing handshake (`.link`/`.links`/`.unlink`), and the admin CLI action (`user:link`/`user:unlink`).

**Architecture:** Peer link + union, exactly per the approved spec (docs/superpowers/specs/2026-12-03-user-linking-design.md). Per-network rows untouched; one new table; evaluation extends existing gates without changing their semantics for unlinked users.

**Tech Stack:** PHP 8.1+, Doctrine ORM 3 + migrations, PHPUnit 10, cmdr v5 `#[PrivCmd]`, Symfony Console CLI.

**Spec:** `docs/superpowers/specs/2026-12-03-user-linking-design.md` — the binding authority; re-read it before each task.

## Global Constraints

- Review-before-push: implementers commit LOCALLY (`git -c user.name="knivey" -c user.email="knivey@botops.net"`), never push, never close issues. Controller pushes + closes after clean review.
- TDD strictly: failing test first, watch it fail, minimal code, watch it pass. Every task ends with the FULL suite (`vendor/bin/phpunit`). Baseline entering this plan: **1437 tests / 6326 assertions / 1 pre-existing deprecation / up to 6 time-of-day skips** (ParseDurationTest); zero new failures.
- phpstan: `php -d memory_limit=1G vendor/bin/phpstan analyse <touched> --no-progress` — zero NEW errors (baseline comparison via `git stash` when unsure).
- NEVER remove existing comments; carry/extend. Never `git add -f`. Scratch DBs via EnvStore only.
- `/tmp/opencode/target_e2e.php` is the router-e2e harness pattern (two-bundle variant needed by Task 3: build on it; PM commands reply via `$bot->pm()` AND router-call string returns — capture both).
- Unlinked users must behave byte-identically after every task (no union cost when no rows).

## Review Focus

1. **Union never crosses into target resolution** — `TargetResolver`/`findForNetwork` stay per-network; only GRANTER/REQUESTER evaluation unions (spec §Decisions 4).
2. **Cascade determinism** — partners in ascending `user_links.id`, local row always wins, first partner row with a value wins (spec §Link semantics).
3. **Pairing code hygiene** — 6 chars `[A-Za-z0-9]`, single-use (deleted on successful redeem), 15-min expiry lazily pruned, collision-safe issue.
4. **Canonical pair ordering** — `user_a = min(id)`, `user_b = max(id)`; duplicates impossible at DB level.
5. **Migration is reversible** (`down()`) and mirrors the FK/index style of the existing channel_flags migration (`Migrations/Version20260927120000.php`).

---

### Task 1: UserLink entity + repo

**Files:**
- Create: `entities/UserLink.php` (PSR-4 `lolbot\entities\UserLink` — entity dir is already a Doctrine annotation path)
- Create: `Migrations/Version20261203120000.php` (mirror `Migrations/Version20260927120000.php`'s style — read it first; table `user_links`, FKs to `users`, unique `(user_a, user_b)`)
- Create: `library/user/UserLinkRepo.php` (interface) + `library/user/DoctrineUserLinkRepo.php`
- Modify: `library/user/UserRepos.php` (add `public readonly ?UserLinkRepo $links` promoted... read the current ctor shape first — it uses promoted/instance wiring; keep the pattern)
- Test: `tests/User/UserLinkRepoTest.php` (scratch-EM recipe from `tests/User/ChannelByNameScopeTest.php` or `tests/Settings/MinAccessTest.php`)

**Interfaces — Produces (Task 2/3/4 depend on these exactly):**
```php
interface UserLinkRepo
{
    /** @return object{id: int} link row; creates if absent. Canonical: user_a = min(ids), user_b = max(ids). Duplicate (either order) returns the existing row, never a second one. */
    public function link(int $userA, int $userB, string $createdBy): object;
    /** true if a link row exists for the pair (either order) */
    public function areLinked(int $userA, int $userB): bool;
    /** remove the pair's row if present; idempotent */
    public function unlink(int $userA, int $userB): void;
    /** direct partners of $userId, hydrated User entities, ordered by ascending link row id (cascade order); self never included */
    public function partnersOf(int $userId): array;
}
```
(Phpdoc carries the `list<object>` / `list<\lolbot\entities\User>` shapes for phpstan; the interface uses loose `object` like `UserRepo` does — hydrate in the Doctrine impl, and expose `@return list<\lolbot\entities\User>` on the impl method for callers.)

**Entity shape:**
```php
#[ORM\Entity]
#[ORM\Table("user_links")]
#[ORM\UniqueConstraint(name: "user_links_pair_uniq", columns: ["user_a", "user_b"])]
class UserLink
{
    #[ORM\Id] #[ORM\GeneratedValue] #[ORM\Column(updatable: false)]
    public int $id;
    #[ORM\Column] public int $user_a;
    #[ORM\Column] public int $user_b;
    #[ORM\Column] public string $createdBy = 'cli';
    #[ORM\Column(type: "datetime_immutable")] public ?\DateTimeImmutable $created = null;
}
```
(Match `entities/User.php`'s non-readonly idiom — "Cant be readonly due to doctrine bug on remove".)

- [ ] Steps: failing repo tests first (link canonical ordering, duplicate-in-either-order returns existing, areLinked both orders, unlink idempotent, partnersOf ordered + excludes self, self-link refused with InvalidArgumentException naming it) → RED → entity + migration + interface + impl + UserRepos wiring → run the migration on the scratch DB in-test (MinAccessTest recipe runs migrations automatically) → GREEN → suite + scoped phpstan → local commit `feat(user): user_links table and repo (#135)`

### Task 2: union evaluation + settings cascade

**Files:**
- Modify: `library/user/Access.php` (add `anyHasFlag`)
- Modify: `library/user/UserSystem.php` (add `linkedUsers()`)
- Modify: `library/user/ChannelAccess.php`, `library/user/Acl.php`, `scripts/user/user.php` (granter gate ~:513 — the three gate sites that check a requester's NETWORK-tier flags; each already holds `$sys`)
- Modify: `library/settings/SettingsStore.php` (`getUserSetting` cascade)
- Test: `tests/User/LinkedFlagUnionTest.php` + `tests/Settings/UserSettingCascadeTest.php`

**Interfaces — Produces:**
```php
// Access.php
/** true if any of the user objects carries $flag (each via userHasFlag's registry semantics) */
public static function anyHasFlag(array $users, string $flag): bool;

// UserSystem.php
/** @return list<\lolbot\entities\User> direct partners of $user (spec §Link semantics: direct only, link-id order) */
public function linkedUsers(\lolbot\entities\User $user): array;
```

Gate-site changes (each is one added clause — read each site first, keep existing order/comments):
- `Acl.php` network path and channel path: requester union — where the user's network flags are checked, also check `Access::anyHasFlag($sys->linkedUsers($user), $flag)` (after beforeAllows, alongside the local check — local first, partners second; `Flags::defined` guards stay outermost).
- `ChannelAccess::passesInChannel`: same extension on its network-tier leg (NOT on channel-grant legs — grants stay local per spec).
- `scripts/user/user.php` granter gate (~:513): `... && !Access::anyHasFlag($sys->linkedUsers($granter), $flag) && ...`.
- `SettingsStore::getUserSetting(int $userId, string $name)`: after the local-row miss and before the default, query `user_links` for partner ids (both directions) ordered by ascending link id, then the first partner WITH a `UserSetting` row for the key wins; source stays `'user'` (add `'user (linked)'` if it does not ripple — check `.set` display consumers; if it ripples, keep `'user'` and note it). Adapter-backed settings do NOT cascade (adapters own their storage; local only — note in the docblock).

**Tests:** union (own ∪ partner passes, unlinked byte-identical, direct-only no transitivity A↔B + B↔C ≠ A↔C, unlink immediately reflects), cascade (local wins, partner-in-creation-order, first-with-row wins, no row anywhere → default).

- [ ] Steps: failing tests → RED → implement → GREEN → suite + `/tmp/opencode/target_e2e.php` still green + scoped phpstan → local commit `feat(user): linked-identity flag union and settings cascade (#135)`

### Task 3: pairing store + PM commands

**Files:**
- Create: `library/user/LinkPairing.php` (static, process-wide — codes must redeem across bundles/networks in one process)
- Create: `/tmp/opencode/link_e2e.php` (two-network router e2e, target_e2e pattern)
- Modify: `scripts/user/user.php` (three `#[PrivCmd]`s)
- Test: `tests/User/LinkPairingTest.php` (pure unit)

**Interfaces — Produces:**
```php
final class LinkPairing
{
    /** issue a 6-char [A-Za-z0-9] single-use code for (userId on netId); 15-min expiry; collision-safe (regenerate while exists); static reset() for tests */
    public static function issue(int $networkId, int $userId, string $accountName): string;
    /** @return array{user_id: int, account: string, network_id: int}|null null = unknown/expired/consumed */
    public static function peek(string $code): ?array;
    /** redeem: validates not-expired, deletes (single-use), returns the originating shape or null */
    public static function redeem(string $code, int $fromNetworkId, int $fromUserId): ?array;
    public static function reset(): void;
}
```

Commands (PM; resolve the speaker the same way the PM family does — grep `settingsUserSystem|settingsSpeaker` in scripts/user/user.php and scripts/settings/settings.php for the exact idiom):
- `#[PrivCmd("link")] #[Syntax("[code]")]` — no arg: resolve speaker (deny "auth required" if unresolvable), `LinkPairing::issue(...)`, NOTICE the code to `$args->nick`, PM reply "code issued — authenticate on the other network and PM me: .link <code> (expires in 15 minutes)". With arg: resolve speaker, `redeem`, then create the link via `$sys->repos->links` (created_by = speaker's account name), refuse self-link/already-linked with friendly messages, PM confirm to the redeemer. The pairing side gets its confirm on next contact (v1: no cross-bundle push — note in the reply "tell them to .links").
- `#[PrivCmd("links")]` — list direct partners (network name, account name, linked-since); empty → "no linked accounts".
- `#[PrivCmd("unlink")] #[Syntax("<name>")]` — match name among direct partners; ambiguous → list candidates with networks; either side may unlink (matching the CALLER's partners covers both directions).

E2E (`/tmp/opencode/link_e2e.php`, NOT committed): two networks A/B with bundles+clients; account-authed users (AccountTagEngine; A: account `Boss` with admin flag, B: account `Bee` no flags); `.link` on A → parse the code out of the recorded NOTICE (regex); `.link <code>` on B → link exists; B's user now passes a network-admin-gated check on B (drive `.setflags`-style gate or a real `#[Acl("admin")]` command via B's router); `.links` lists; `.unlink boss` removes; gate denies again. All assertions on recorded `pm()` + notices.

- [ ] Steps: LinkPairing unit tests RED→GREEN → commands + e2e RED→GREEN → suite + scoped phpstan → local commit `feat(user): .link/.links/.unlink pairing handshake (#135)`

### Task 4: admin CLI

**Files:**
- Create: `cli_cmds/user_link.php` + `cli_cmds/user_unlink.php` (`#[AsCommand("user:link")]`, `#[AsCommand("user:unlink")]`)
- Modify: `admin-cli.php` (register both — mirror how `user:flags` is registered; grep it)
- Test: `tests/User/UserLinkCliTest.php` (mirror `tests/User/UserFlagsCliTest.php`'s harness — read it first)

CLI shape: `user:link <networkA> <nameA> <networkB> <nameB>` — resolve both rows by network name + lowered account name (`em->getRepository(Network)->findOneBy name`, then the users repo `findForNetwork` + hydrate), create via the link repo with `createdBy 'cli'`, friendly errors for unknown network/account/already-linked/self. `user:unlink` same args, removes.

- [ ] Steps: CLI tests RED→GREEN → suite + scoped phpstan → local commit `feat(user): user:link / user:unlink admin CLI (#135)`

---

## Execution notes

- Task order 1→4 (interfaces above are the contract between them).
- After Task 4: final whole-branch review, then controller pushes, closes #135, and runs ONE live acceptance via the macro runner against ownnet+gamesurge if both profiles can run from this host (else document the deferred live check).
