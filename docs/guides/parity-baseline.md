# Parity baseline

Issue #174 asks for an executable answer to "which features does each
implementation of Aloha Social actually have?" — not a wiki page that drifts,
but a machine-readable inventory the repository itself refuses to let go
stale.

## What it is

[`docs/reference/parity-inventory.json`](../reference/parity-inventory.json)
is the committed baseline. It is generated, never hand-edited:

```sh
php bin/parity-inventory            # print the inventory as JSON
php bin/parity-inventory --check    # fail when the baseline is stale
php bin/parity-inventory --summary  # per-column status counts
composer parity:inventory           # same as the first command
composer parity:check               # same as --check
```

The generator is `AlohaSocial\Core\Contract\ParityInventory`. Because the
class ships inside the Composer package, a host can also call
`ParityInventory::toJson(Routes::manifest(), $app->capabilities->toArray()['features'])`
directly and diff the result against its own surface — that is the intended
consumption path for the Nextcloud app and the standalone server.

## How the core column stays honest

The core side is **derived**, not curated:

- every route in `src/Contract/Routes.php` must be claimed by exactly one
  capability's `route_prefixes` — a new unclassified route is a build error;
- every flag a real `CapabilityManifest` reports (read from
  `Application::inMemory()`) must be classified by exactly one capability's
  `core_features` — a new capability flag nobody classified is a build error;
- verbs, authentication, scopes and route-level visibility are computed from
  the manifest, so they cannot disagree with it;
- `provenance.core` carries SHA-256 digests of the route manifest and the
  capability manifest actually used, plus the package version — content
  hashes, so the baseline stays byte-stable between regenerations.

`tests/Contract/ParityInventoryTest.php` regenerates the inventory and
compares it to the committed JSON, so `composer check` fails on any drift.
After an intentional change, regenerate with:

```sh
ALOHASOCIAL_PARITY_UPDATE=1 vendor/bin/phpunit --filter ParityInventoryTest
```

## The host columns are snapshots

This repository cannot introspect `AlohaSocial/social` or
`SchBenedikt/server`, so their classifications are **curated data**: each
capability records the host's status plus the document it was judged from,
and `provenance` pins the repository, the commit SHA read and the capture
date (`2026-11-29`). Treat `partial` entries as the honest answer — they mark
places where a host's documented surface is narrower or divergent, not
necessarily bugs.

Statuses per column:

| Status | Meaning |
| --- | --- |
| `equivalent` | The implementation covers the capability's behaviour contract. |
| `partial` | A subset or divergent variant; clients must check details. |
| `unsupported` | Not implemented. On the `core` column this is a gap unless `intentional` is set. |
| `host-specific` | Host-only extension; the core will not grow it. |
| `not-applicable` | Does not apply to that product. |

`core.status` is a curated judgement on top of the derived surface: routes
existing does not prove a feature works end-to-end, so `partial` is used
where the contract is known-incomplete (for example `conversations`, whose
remote delivery is still open per the migration inventory).

## Intentional differences and exclusions

`exclusions` lists surfaces deliberately outside the parity contract:

- **Nextcloud Files and Calendar adapters** — routes that touch the person's
  Nextcloud files or calendar take the Nextcloud session, never the Social
  OAuth token (`WEB_SESSION_ONLY` in the app's route auth matrix);
- **host accounts, sessions, roles and OAuth** — identity is host-owned per
  [ADR 0006](../adr/0006-host-owned-accounts.md);
- **admin UI and moderation pages**, **HTML frontend/document routes** and
  **async queue plumbing** — host surfaces, not API contract.

The `host-extensions` capability collects the reverse direction: product
surface that lives in a host on purpose (starter packs, the Kokua board,
push notifications, host pages) and is marked `intentional` so it is never
mistaken for a core gap.

## Keeping it current

- A route or capability-flag change fails `ParityInventoryTest` until the
  inventory is regenerated — that is the CI regression diff the issue asks
  for, in both directions: the baseline cannot silently drift, and a host
  diffing `toJson()` output sees every contract change.
- Host snapshots are refreshed by re-reading the pinned documents at a new
  commit and updating `provenance` plus the affected `hosts.*` entries in
  `ParityInventory::capabilities()`; coordinate with the host repositories
  (server issues #7/#15 track their side).
