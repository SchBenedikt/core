# Native PDS portability — audited behavior matrix

Issue: [SchBenedikt/core#194](https://github.com/SchBenedikt/core/issues/194).
Reference behaviour: `AlohaSocial/social` `docs/Atproto-Compatibility.md` and
`docs/API.md` (move, move-in, recovery, archive, app-password and
OAuth-session routes), plus the AT Protocol account-migration flow
(`createAccount`/`importRepo`/`listMissingBlobs`/`uploadBlob`/
`submitPlcOperation`/`activateAccount`).

This page is the audit the issue asks for **before** changes: what the core
native PDS and its XRPC surface actually do today, what the reference
requires, and where the honest core-side slice stops. Code references are to
`src/` on the branch that introduced the migration orchestration; tests are
named where they exist.

## What exists today (verified in code)

| Capability | Status | Evidence |
| --- | --- | --- |
| DID/PLC identity creation with signing + rotation keys, genesis commit, PLC operation publication | implemented | `Domain/Atproto/Pds/NativePdsService.php::createIdentity`, `PdsPlc`, `PlcDirectoryClient`, `PdsDirectory` port |
| DID document resolution (`resolveDid`, `resolveHandle`, `resolveIdentity`) | implemented | `NativePdsService::resolveDid/resolveHandle/resolveIdentity`, routes `xrpc.identity.*` |
| Signed commits on every write; record CIDs stable | implemented | `NativePdsService::commit`, `Protocol/Atproto/Repository/RepoCommit`, `Ecdsa` |
| Atomic record batches (`applyWrites`, swap checks) | implemented | `NativePdsService::applyWrites` |
| CAR export, full and `since`-diff | implemented | `NativePdsService::getRepo`, `repoSince`, `Car` |
| Per-record proof CAR (`sync.getRecord`) | implemented | `NativePdsService::getSyncRecord` |
| CAR import into an empty repository, re-signed head commit, record CIDs and blocks preserved | implemented | `NativePdsService::importRepo` |
| Blob upload/download/list with per-DID quota | implemented | `NativePdsService::uploadBlob/getBlob/listBlobs` |
| Missing-blob reconciliation for a moved repository | implemented | `NativePdsService::listMissingBlobs` |
| Key rotation with PLC operation chaining (`prev`) | implemented | `NativePdsService::rotateKeys` |
| PLC operation (re)submission after directory outage | implemented | `NativePdsService::submitPlcOperation` |
| Firehose events on every commit, gap-free `seq` | implemented | `NativePdsService::commit` → `PdsEvent`, `PdsSchema::EVENT_TABLE`, `bin/pds-firehose` |
| Repository status/latest commit/repo listing | implemented | `getRepoStatus`, `getLatestCommit`, `listRepos` |

## What the issue requires vs. what the core can honestly do

| Requirement | Core-side status after this change |
| --- | --- |
| Move-out export package (CAR + blob inventory + manifest) | **implemented** — `PdsMigrationService` move-out, checkpointed, CAR stored in the host `BlobStore`, no secrets exported |
| Move-in orchestration (provision DID, import CAR, transfer blobs, PLC cutover, verify) | **implemented** — `PdsMigrationService` move-in with durable checkpoint and explicit confirmation |
| Resumable migration checkpoint | **implemented** — `social_pds_migration` row; every step idempotent; `resume` continues where it stopped |
| Explicit user confirmation before side effects | **implemented** — `awaiting_confirmation` state; provisioning/export only run after `confirm` |
| Partial blob transfer via `listMissingBlobs` + blob fetch/upload | **implemented** — cursor-persisted batches of 50 per `resume` |
| PLC operation sequencing | **implemented** — caller-supplied rotation-signed operation is structurally validated (DID, endpoint, signing/rotation keys, handle), staged durably, published only after import + blobs, then the DID document is re-read from the PLC directory and verified before completion |
| Preserve DID, repo signatures, CIDs, blob refs | **implemented** — record CIDs/blocks are never rewritten on import; the head commit is re-signed by the destination key (the imported commit signature cannot be preserved because the signing key changes — the *records* keep their CIDs, which is what verifiers check) |
| Interrupted migration | covered by tests — failure marks the row `failed` with `last_error`; `resume` retries the same step |
| Revoked credential refusal | covered — every migration route is `requiresAuth`; the host owns credential issuance (ADR 0006); a missing/revoked session is a 401 before the service runs, and the service re-checks `localUserId` ownership on every call |
| Signed commit / firehose visibility after move | covered — import and every blob upload append signed commits and `PdsEvent`s; tests assert firehose rows for the moved DID |
| Handle/DID verification | move-in verifies the PLC DID document after submission (service endpoint + `#atproto` verification method); handle DNS/`.well-known` verification stays with the host's identity layer — **gap, documented** |
| App-password / OAuth-session routes | **not in core** — sessions, app passwords and OAuth grants are host-owned identity (ADR 0006). The core exposes the same authorization boundary the reference does: authenticated routes only. Documented gap, not simulated |
| Recovery phrase / `recoveryKey` account creation | **not invented** — the issue forbids inventing a recovery flow. What exists: `rotateKeys` + `submitPlcOperation` (the operations a recovery key signs are submitted through the same PLC path). The social app's recovery-phrase UX is host-side |
| `createAccount`/`activateAccount`/`deactivateAccount`/`deleteAccount` XRPC procedures | **not implemented** — core's XRPC surface is deliberately the repository/identity/sync subset; session procedures need the host credential store. Move-in provisioning is exposed through the migration routes instead |
| AppView visibility | external — the AppView is a separate service; core guarantees the signed commits and firehose events it consumes |
| Live disposable-PDS end-to-end run | external — requires two real PDS hosts; the core tests run the full flow against in-memory doubles and a real SQLite store |

## Verification matrix (what the tests prove)

| Scenario | Test |
| --- | --- |
| Interrupted migration resumes without duplicating records or blobs | `tests/Service/AtprotoPdsMigrationServiceTest.php` |
| Revoked/absent credential refused | handler auth tests + per-user ownership checks in the same suite |
| Partial blob transfer reconciles via `listMissingBlobs` | same suite |
| PLC operation ordering (stage → import → blobs → submit → verify) | same suite |
| Signed commits and firehose events after move | same suite |
| DID/CID preservation across import | same suite + `NativePdsService::importRepo` tests |
| Move-out export integrity and confirmation gate | same suite |

## Deliberate non-goals

- No secret export: the migration checkpoint and manifest contain DIDs,
  handles, CIDs, counts and the *public* key multibase needed to validate the
  PLC operation — never private or sealed key material.
- No destructive move-out step: the core does not delete or deactivate a
  repository; `com.atproto.server.deleteAccount` semantics stay host-owned.
- No second identity system: app passwords, OAuth sessions and recovery
  phrases remain host concerns per ADR 0006.
