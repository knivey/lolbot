# User Account Linking Design (#135)

Date: 2026-12-03
Status: approved design, pre-implementation
Supersedes: nothing; builds on the user-system spec (2026-09-26-user-system-design.md)

## Goal

Users are per-network by design: a `users` row is the unit of network flags,
channel grants, user settings, hostmasks, and its own password. This adds
cross-network linking — a user links their GameSurge identity and their
Libera identity so network-tier flags and user settings follow them across
networks. Both a user-run command flow (pairing code) and an admin action
(CLI) create links.

## Decisions (owner-approved 2026-12-03)

1. **Structural model: peer link + union.** Per-network User rows stay
   untouched. A new link table pairs rows directly. No canonical account,
   no merging, no account-name federation. Rationale: rows are load-bearing
   everywhere (engines resolve nick→row per network; every FK and
   `(network_id, ...)` query assumes them), and a link row is fully
   reversible by deletion.
2. **Auth bar: the pairing code is the proof.** Any identity the engine
   chain can resolve may initiate or confirm a link. Accepted risk,
   recorded: on a hostmask-only network, a spoofable mask match can link
   into a strong account and inherit its network flags. `user:unlink` in
   the CLI is the remedy. (Alternative rejected: requiring services-grade
   engines on both sides — owner chose simplicity and universal reach.)
3. **Direct pairs only (v1).** A↔B and B↔C does not make C inherit from A.
   A future version may walk the graph; v1 documents the limitation.
4. **Names are not federated.** `.cflags *libera-name` from GameSurge does
   not resolve a linked partner; target resolution stays per-network.

## Data model

```
user_links:
  id          PK
  user_a      FK users (canonical: min of the two ids)
  user_b      FK users (canonical: max of the two ids)
  created     datetime
  created_by  string ('cli' or the initiating account name)
  UNIQUE (user_a, user_b)
```

Canonical ordering makes the pair symmetric with one row; the unique
constraint plus min/max insertion rejects duplicates at the DB level. No
schema change to any existing table.

## Link semantics

- **Network-tier flags: union.** Flag evaluation for row X (the
  `Access::userHasFlag` / `Access::allowed` network tier) checks X's own
  flags ∪ the flags of every direct partner. Channel-union gates (`.cflags`
  granter gate, `Acl` middleware channel path) inherit this automatically
  because they build on the network tier. **v1 exclusion (ruled
  2026-12-03):** the `network_only` settings write gate in `.set`
  (settings.php) checks the LOCAL user only — that surface is
  operator-controlled by design, and a partner admin's escalation path is
  the deliberate two-step via setflags.
- **User settings: cascade.** `SettingsStore` user-tier reads resolve:
  local row first, then direct partners in link-creation order (ascending
  `user_links.id`), first non-default value wins, then the definition
  default. A `.set` on the local row always overrides.
- **Local by nature (never follow a link):** channel grants (channels are
  per-network), hostmasks, paranoid mode, `passHash` (each network account
  keeps its own password; `.login` unchanged), registration state.

## User flow (PM commands)

1. `.link` — while the sender is resolved on network A, the bot issues a
   6-character code (single-use, 15-minute expiry) by NOTICE to the
   resolved nick and tells them to authenticate on network B and PM
   `.link <code>`.
2. `.link <code>` — while the sender is resolved on network B, the code is
   redeemed: the link row is created between B's resolved row and the row
   that started the pairing, both sides get a confirming notice.
3. `.links` — lists direct partners: network, account name, linked-since.
4. `.unlink <partner>` — removes the link; **either side** may unlink.
   Partner is matched by name within the caller's direct partners. If the
   caller has multiple direct partners with that name (same account name
   on different networks), the reply lists the candidates with their
   networks instead of guessing.

Pending pairings live in-memory per bot process (code → originating user
row + expiry). A restart drops pending pairings — a user just re-runs
`.link`.

## Admin flow (CLI)

- `user:link <networkA> <nameA> <networkB> <nameB>` — creates the link
  directly (both accounts must exist; rows resolved by account name per
  network). `created_by: 'cli'`.
- `user:unlink <networkA> <nameA> <networkB> <nameB>` — removes it.
- The CLI is the override for headless cases and the audit/remedy surface
  for the pairing-code risk above.

## Edge policies

- Self-link (same row both sides): refused.
- Same-network links (two rows on one network): allowed, no special case —
  they are pointless (both rows already evaluate on that network) but
  harmless, and refusing them adds a rule for no benefit.
- Duplicate link (either ordering): friendly "already linked" notice, no
  error.
- Linking two rows that share a partner (A↔B, A↔C, then B↔C): allowed —
  direct pairs only; the triangle's transitive implications simply don't
  exist in v1 evaluation.
- Paranoid users: the handshake uses the same resolution path as every
  other command; their row's strictness applies unchanged.
- Unlinking is immediate; the next flag check reflects it.

## Testing

- Unit (scratch EM, EnvStore): union evaluation (own ∪ partners, direct
  only, no transitivity), settings cascade order and local-wins, canonical
  pair ordering/duplicate rejection, unlink reversibility.
- E2E through the real router: two bundles (two "networks"), code issued
  on A, confirmed on B, link visible via `.links`, flags from A's row pass
  a gate on B, `.unlink` removes it.
- CLI tests for `user:link`/`user:unlink` mirroring the existing
  `user:flags` command patterns.

## Non-goals (v1)

- Transitive/graph evaluation.
- Merging rows, federating names, or sharing passwords.
- Channel grants or hostmasks crossing networks.
- Web-panel linking (the panel gets it for free once the rows exist —
  #136/#138 consume the same table).
