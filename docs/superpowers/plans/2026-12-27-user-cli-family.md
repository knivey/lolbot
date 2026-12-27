# User-Management CLI Family Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Complete the operator surface for user management in admin-cli: account lifecycle (create/list/show/del) and attribute admin (hostmask trio, paranoid, pass). Nine commands total.

**Architecture:** Two batches of same-shape Symfony Console commands in `cli_cmds/`, each mirroring the proven `user:flags`/`user:link` patterns (arg validation, network resolution, error style, registration in admin-cli.php) and tested through the `UserFlagsCliTest`/`UserLinkCliTest` harness.

**Tech Stack:** PHP 8.1+, Doctrine ORM, Symfony Console, PHPUnit 10.

**Spec:** In-chat design approved by owner 2026-12-27 (the nine-command table); no separate spec doc — every semantic is a direct mirror of existing IRC/CLI behavior.

## Global Constraints

- Review-before-push: local commits only; controller gates, pushes, and closes.
- TDD: failing tests first for every command; full suite each task. Baseline entering this plan: **1482 tests / 6504 assertions / 1 pre-existing deprecation / 0 failures**; zero new failures.
- phpstan (`php -d memory_limit=1G vendor/bin/phpstan analyse <touched> --no-progress`): zero NEW.
- NEVER remove existing comments. House style: one command per verb, one file per command (`user:hostmask_add` not subcommands), positional flag ops with the `--` disambiguation note like `user:flags`.
- Verified facts to rely on: every user-dependent table FK is `ON DELETE CASCADE` (user_hostmasks, channel_flags, user_links, user_settings); password hashing is `ManualEngine::hashPassword()`; `UserHostmask` fields: user_id, mask, addedBy (column added_by), created, unique (user_id, mask); the user row resolution idiom is Network-by-lowered-name + `findForNetwork(netId, lowered)` + `em->find(User::class, $ref->id)` (user_link.php:81-102).

## Review Focus

1. `user:del` must not leave orphans — the cascade test must assert links AND hostmasks AND settings vanish with the row (not just that the row vanishes).
2. `user:create` flag ops must reuse the SAME parsing/validation as `user:flags` (registry-checked, unknown flag = error) — not a reimplementation that diverges.
3. `user:pass` uses `ManualEngine::hashPassword` — never a novel hash.
4. No command mutates without resolving the network+user first (friendly errors otherwise, mirroring user_flags' exact style).

---

### Task 1: account lifecycle — create, list, show, del

**Files:**
- Create: `cli_cmds/user_create.php`, `cli_cmds/user_list.php`, `cli_cmds/user_show.php`, `cli_cmds/user_del.php`
- Modify: `admin-cli.php` (register four, after user:flags)
- Test: `tests/User/UserLifecycleCliTest.php` (UserFlagsCliTest harness — read it + UserLinkCliTest first)

Command shapes:
- `user:create <network> <name> [flags...]` — create the row via the users repo `createFromAccount(netId, name)`; then apply positional flag ops using the SAME parse/apply logic `user:flags` uses (extract or reuse — read user_flags.php's flag-op loop; if it's inline, extract a small shared helper into `cli_cmds/` only if both files can include it without autoload gymnastics, otherwise duplicate the loop following the house resolveSide precedent and note it); duplicate account → friendly error; unknown flag → error, no partial create (create only after ops validate); success output shows name + resulting flags.
- `user:list <network>` — every user row on the network: id, name, flags (Flags::formatList), paranoid marker; sorted by name.
- `user:show <network> <name>` — one account: id, name, flags, paranoid, pass set (bool only — never the hash), hostmasks (mask + added_by), links (partner network + account + since).
- `user:del <network> <name>` — remove via em; cascade test asserts hostmasks/links/user_settings rows vanish; friendly unknown-network/account errors.

- [ ] Steps: tests RED → commands + registration → GREEN → suite + scoped phpstan → local commit `feat(cli): user account lifecycle commands — create/list/show/del`

### Task 2: attribute admin — hostmask trio, paranoid, pass

**Files:**
- Create: `cli_cmds/user_hostmask_add.php`, `cli_cmds/user_hostmask_del.php`, `cli_cmds/user_hostmask_list.php`, `cli_cmds/user_paranoid.php`, `cli_cmds/user_pass.php`
- Modify: `admin-cli.php` (register five)
- Test: `tests/User/UserAttributeCliTest.php`

Command shapes:
- `user:hostmask_add <network> <name> <mask>` — UserHostmask row (addedBy 'cli'), duplicate (user_id+mask) → friendly; mirrors the IRC-side storeHostmask semantics (grep scripts/user/user.php storeHostmask for mask validation if any — mirror it).
- `user:hostmask_del <network> <name> <mask>` — remove; not-present → friendly.
- `user:hostmask_list <network> <name>` — mask, added_by, created.
- `user:paranoid <network> <name> <on|off>` — toggle the row's paranoid property (grep the User entity for the property name; note the IRC `.paranoid` command's semantics for consistency).
- `user:pass <network> <name> <newpass>` — operator reset via `ManualEngine::hashPassword($newpass)`; no old-pass check by design (operator override); validate non-empty (min length matches the IRC register rule — grep it).

- [ ] Steps: tests RED → commands + registration → GREEN → suite + scoped phpstan → local commit `feat(cli): user attribute commands — hostmasks, paranoid, pass`

---

## Execution notes

- Two dispatches, each with its own review gate; final whole-branch review after Task 2.
- No issue exists for this work — controller files `testenv`-style: create + close an issue at push time summarizing the family.
