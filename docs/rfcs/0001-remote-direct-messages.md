# RFC 0001 — Remote direct-message delivery and persistent conversations

- Status: proposed — design review requested, not a shipping requirement
- Date: 2026-11-29
- Issue: [#19](https://github.com/SchBenedikt/core/issues/19)
- Decided elsewhere: [ADR 0009](../adr/0009-e2ee-direct-messages.md) (no
  unencrypted remote DMs; MLS target),
  [ADR 0010](../adr/0010-e2ee-direct-messages-delivery.md) (ciphersuite,
  envelope, device model, feature gate),
  [threat model](../security/e2ee-direct-messages-threat-model.md)
- Related: [ADR 0007](../adr/0007-two-protocols-one-model.md),
  [ADR 0004](../adr/0004-incremental-migration-and-ownership.md)

This document is the RFC issue #19 asks for. It maps the issue's proposed
phases onto the security decisions ADR 0009 and ADR 0010 already accepted,
and grounds every claim in the code as of `main`. It changes no code.

The headline answer up front: **remote direct messages are end-to-end
encrypted messages, not federated direct posts.** The local direct-post
machinery (`Post::recipientIds`, `PostService::recipientsFor()`) stays
local-only. What follows designs the encrypted path on top of it.

## 1. Current state

What exists today, and where:

- **Local direct posts.** `Post::$recipientIds`
  ([src/Domain/Post/Post.php](../../src/Domain/Post/Post.php)) names local
  accounts only. `PostService::recipientsFor()`
  ([src/Service/PostService.php](../../src/Service/PostService.php)) validates
  them: non-empty local account ids, no self-recipient, no duplicates, at
  least one recipient, and — when a `DirectMessagePolicy` port is configured
  — a per-recipient `allows()` check
  ([src/Domain/Post/DirectMessagePolicy.php](../../src/Domain/Post/DirectMessagePolicy.php)).
  A direct reply inherits the parent author and all parent participants
  (`PostService.php`, `recipientsFor`), and a direct reply to a remote parent
  is refused (`'A direct reply needs a local parent.'`).
- **No remote direct delivery.** `PostService::enqueueDelivery()` returns
  immediately for `Visibility::Direct` — the comment states the rule:
  delivering to the author's followers "would leak a message the audience
  did not ask for." Recipients are local ids, not remote inboxes.
- **ActivityPub shape exists but is never sent.** `ActivityFactory` maps
  `Visibility::Direct` to `to: [recipient actor ids]`, `cc: []`
  ([src/Protocol/ActivityPub/ActivityFactory.php](../../src/Protocol/ActivityPub/ActivityFactory.php)),
  yet `enqueueDelivery` never builds that activity for a direct post, and
  edits of direct posts never re-deliver (`$deliver = … && $visibility !==
  Visibility::Direct`).
- **Inbound direct content is refused.** `RemotePostFactory::audience()`
  ([src/Service/Federation/RemotePostFactory.php](../../src/Service/Federation/RemotePostFactory.php))
  accepts only the `Public` collection or the author's own followers
  collection as a verified audience; anything else — including a
  person-addressed `to`/`cc` — is rejected with `unsupported_audience`. A
  direct or unaddressed object never enters the remote-post store.
  `RemotePostAccess::audienceAllows()`
  ([src/Service/Federation/RemotePostAccess.php](../../src/Service/Federation/RemotePostAccess.php))
  refuses `Visibility::Direct` outright.
- **Remote actors cannot reply into a local DM.** `InboxService::
  localPostVisibleTo()` treats a direct post as invisible to any remote
  actor, so `requireAddressedReply()` fails closed and the sender falls back
  to the followed-content gate
  ([src/Service/Federation/InboxService.php](../../src/Service/Federation/InboxService.php)).
- **The conversation projection already exists — locally.**
  `ConversationService`
  ([src/Service/ConversationService.php](../../src/Service/ConversationService.php))
  derives a conversation from direct posts: the conversation id is the root
  post id, participants come only from authors and explicit `recipientIds`
  (public mentions never join), reads go through the same visibility
  predicate as the direct timeline, and the walk is bounded
  (`MAX_ROOT_DEPTH` 256, `MAX_SCAN_POSTS` 2000, `MAX_THREAD_MESSAGES` 500).
  Read/dismiss state is durable per account via `ConversationMarkerRepository`
  keyed `(userId, conversationId)` with monotone watermarks that never move
  backwards; `PdoConversationMarkerRepository` persists it. The neutral API
  (`timelines/direct`, `conversations.*` in
  [src/Contract/Routes.php](../../src/Contract/Routes.php)) and the
  Mastodon-compatible conversation handlers already expose list, detail,
  read, read-all, dismiss and delete.
- **Adjacent guards already in place.** Direct posts notify each recipient
  through `recordMention` (PostService), never enter search
  (`SearchRecord` refuses non-publicly-visible objects at construction,
  [src/Domain/Search/SearchRecord.php](../../src/Domain/Search/SearchRecord.php)),
  stay out of `mayListPublicly()` timelines and the actor outbox, and are
  excluded from media collections and reactions to remote audiences
  (`ReactionService`, `MediaAccess`, `MediaCollection` all special-case
  `Visibility::Direct`).
- **The delivery machinery is per-inbox, signed and replay-safe.**
  `FederationDeliveryHandler`
  ([src/Service/Federation/FederationDeliveryHandler.php](../../src/Service/Federation/FederationDeliveryHandler.php))
  POSTs one signed activity to one inbox with classified retry/permanent
  failure; `PostService::enqueueDelivery` fans out to follower inboxes +
  mention inboxes + a remote parent inbox, records `PostDelivery` rows, and
  `PostService::delivery()` exposes per-host state to the author. The inbox
  verifies signature → key/actor binding → host policy → replay log →
  content gate, in that order, with stable `InboxRejectedException` reasons.
- **Mention resolution is the existing remote-recipient lookup.**
  `MentionResolver::resolve(handle): ?MentionTarget` returns an actor id and
  inbox URL for a remote handle
  ([src/Domain/Federation/MentionResolver.php](../../src/Domain/Federation/MentionResolver.php),
  `MentionTarget` in [src/Domain/Federation/MentionTarget.php](../../src/Domain/Federation/MentionTarget.php));
  actor documents and inboxes resolve through `HttpActorResolver`,
  `HttpActorInboxResolver` and the caching/pinning wrappers in
  [src/Protocol/ActivityPub](../../src/Protocol/ActivityPub).

## 2. Supported semantics (issue phase 1)

### 2.1 Wire format: ciphertext envelopes, not plaintext Notes

ADR 0009 decision 6 and ADR 0010 fix this: a remote DM is an opaque MLS
ciphertext envelope (envelope v1, ciphersuite `0x0001`), carried over the
authenticated HTTP surface. ActivityPub `Create`/`Delete` may wrap the
envelope as transport metadata, but the object body must contain no
plaintext, preview, filename-derived content or searchable text. The server
validates envelope metadata and routes; it never decrypts — a "decryption
error" server-side is a design bug (ADR 0010).

Consequence for this RFC: **the `to`/`cc` audience machinery of
`ActivityFactory` and `RemotePostFactory` is not the DM path.** A
person-addressed `Create(Note)` remains refused inbound
(`unsupported_audience`) and is never produced outbound. The DM path is a
dedicated envelope route/port pair, not a new `Visibility` value on `Post`.

### 2.2 Recipients: explicit participants, no BCC/CC

An envelope names `sender`, `senderDevice`, `recipients` (account ids) and
`recipientDevices` explicitly (ADR 0010). There is no implicit audience:
no followers collection, no public collection, no `cc` expansion, no
mention-driven recipient discovery. Every listed recipient device must be
active and registered to the named account; unknown or revoked devices fail
with `409 recipient_device_unavailable` / `403 device_not_authorized`, never
silently dropped.

Outbound, the local equivalent of `recipientsFor()` validation is: the
author plus an explicit participant set, resolved to (account, device,
key-package) triples by a dedicated **recipient port** (see §5). A direct
reply inherits the conversation's participant set — mirroring how
`recipientsFor()` merges the parent author and `recipientIds` today — but
the inherited set comes from the conversation membership record, not from
parsing `inReplyTo`, which lives inside the ciphertext.

### 2.3 Remote read and recipient guarantees

- **Delivery guarantee:** per-envelope idempotent send with explicit
  acknowledgement. Duplicate envelope ids return the original receipt
  (ADR 0010 error table); retries reuse the same envelope id. This rides on
  the existing `JobQueue` retry/backoff contract and the classified
  `DeliveryFailedException`/`DeliveryRejectedException` split in
  `FederationDeliveryHandler`.
- **Recipient guarantee:** the server routes only to registered devices of
  named recipient accounts. It cannot prove a human read the message, and
  v1 defines **no federated read receipts**: read/dismiss state stays local
  (the `ConversationMarker` watermark model), exactly as it does for local
  DMs today. "Recipient" in APIs means "successfully delivered to the
  recipient's device queue", nothing stronger.
- **Ordering:** envelopes carry `epoch` and `createdAt`; MLS itself orders
  group messages. The store keeps server receipt order for cursor stability
  but must not present it as a causal ordering guarantee.

### 2.4 Direct replies

A reply is an envelope in the same MLS group/conversation, addressed to the
same participant set minus any member removed by a group update. Locally
the equivalent rule already exists: `recipientsFor()` refuses a direct reply
to a remote parent (`PostService.php`) because there is no remote parent —
under this RFC a remote parent enters through the envelope store, and the
reply rule becomes "a reply stays in its conversation; it cannot widen the
participant set or leak into a public thread". `inReplyTo` inside the
plaintext is client-visible metadata; the server sees only the
conversation/group id it routes on.

### 2.5 Unknown actor resolution

- **Outbound:** the sender addresses a recipient by handle or actor id. The
  core resolves it through the existing `MentionResolver` /
  `HttpActorResolver` ports to an actor document with a device/key-package
  advertisement. Unresolvable, unreachable or device-less recipients are a
  validation error at compose time (`recipient_unresolvable`), never a
  silent drop — the local rule "every direct recipient must be a known
  account" (`hasLocalActor` check in `recipientsFor()`) extends to "every
  remote recipient must resolve to a registered device".
- **Inbound:** the signing actor must resolve through `ActorResolver` and
  the signature must bind actor to key — the existing inbox steps 1–4
  (`InboxService` header comment) apply unchanged. An envelope from an
  unknown actor is rejected before any storage; there is no
  fetch-on-demand actor resolution inside the DM path in v1 (a resolved
  actor document may be cached, per `CachingActorResolver`/`PinnedActorResolver`).

### 2.6 Are unencrypted server-to-server messages acceptable?

**No.** ADR 0009 is explicit and this RFC does not reopen it: an AP
`Create(Note)` delivered to a recipient inbox is readable by the receiving
server, and shipping it would create a server-readable archive while
implying "direct" means private. There is no plaintext interim, no "best
effort" mode, no stub route. Until the MLS path and its review exist,
remote DMs stay unavailable and local direct posts keep current semantics.

### 2.7 Distinction from E2EE — and from AT Protocol Chat

This RFC designs an **E2EE messaging feature**, not "federate the local
direct-post model". Concretely:

- Remote DMs are not `Post` rows and never enter `remotePosts`, the home
  timeline, threads, search, outbox, notifications-as-content, or media
  pipelines. They are ciphertext envelopes with their own store.
- Local `Visibility::Direct` posts are unchanged: same validation, same
  local-only delivery refusal, same derived conversation projection.
- **AT Protocol Chat is a separate protocol adapter** (ADR 0009 decision 5,
  ADR 0007): if added, it maps onto the same *conversation/read-model*
  concepts through its own port, never onto the ActivityPub envelope wire
  format and never silently translated.

## 3. Persistent conversation model

The issue asks for durable conversations "keyed by root and user". The core
already has the shape; this section maps remote messages onto it.

### 3.1 What exists

`ConversationService` derives conversations: id = root post id, participants
= authors + `recipientIds` of visible thread messages, read/dismiss =
monotone `(throughAt, throughPostId)` watermarks in `ConversationMarker`
rows, list/detail/unread/read-all/dismiss/delete APIs with stable
`TimelineCursor` pagination. `ConversationGroupingService` is a different,
feed-embedding mechanism (reply chains on timelines) and is not the DM
store.

### 3.2 Mapping remote envelopes onto it

Proposal — the smallest change that preserves the invariants:

- **Conversation id:** the opaque `conversation` field of envelope v1
  (32 random bytes, b64url). It is stable, unguessable and carries no
  content. For a locally-initiated conversation the id is generated at
  first send; for an inbound-first conversation it is taken from the first
  verified envelope. A conversation created before the feature gate is
  never retroactively encrypted (ADR 0010 migration rule).
- **Message id:** the envelope `id` (ULID-shaped, unique per message,
  idempotent on retry). This replaces `postId` as the watermark anchor.
- **Markers:** reuse `ConversationMarkerRepository` semantics — per
  `(userId, conversationId)`, monotone read/dismiss watermarks — but the
  watermark must order by server receipt sequence (or `(epoch,
  envelopeId)`), not `publishedAt`, since the server never sees plaintext
  timestamps' meaning. Concretely the marker row needs a message-ref
  column general enough to hold an envelope id; whether that is a schema
  change to `ConversationMarker` or a parallel `DirectMessageMarker` table
  is an implementation decision for the storage phase (host-owned
  migration per ADR 0004).
- **Participants:** server-side membership = the set of accounts the
  routing layer may deliver to. This is metadata the threat model already
  allows ("participants, timing, message sizes, delivery state"). The
  client derives the human-visible participant list from decrypted
  content; the server stores only account ids needed for routing and
  membership checks.
- **Visibility predicate:** a message is visible to account U iff U is the
  sender or a current member of the conversation's recipient set, U has not
  blocked/been blocked by the sender per local block rules, and the
  envelope's device list intersects U's registered devices. Fail closed:
  unknown membership, missing root or deleted account → not visible, same
  as `ConversationService::visibleTo()` treats a missing parent today
  ("a deleted or never-received parent cannot orphan the replies below
  it" — `threadMessages` walks through hidden rows).

### 3.3 API surface

The neutral `conversations.*` routes and Mastodon-compatible handlers
already exist for the local slice. Phase 5 of the issue ("stable
paginated neutral/Mastodon API and idempotent message read transitions")
is therefore mostly **extension, not invention**: the same routes serve
envelope-backed conversations once the read model can source messages from
the envelope store. Whether the list merges local direct posts and remote
encrypted conversations into one inbox is a product decision flagged in §7;
the safe default is one unified list ordered by last activity, since both
are "direct messages" to the user, with each row carrying its kind.

## 4. Privacy invariants (fail-closed everywhere)

These are the invariants any implementation must keep; each maps to an
existing mechanism or a required new one.

1. **Fail-closed audience.** An envelope is delivered only to registered
   devices of explicitly named recipients. No path may widen it: not
   follower inboxes (`inboxesFor` is never consulted for DM traffic), not
   shared-inbox fan-out (each recipient device gets its own targeted
   delivery), not mention expansion, not public outbox.
2. **No content leakage via threads.** `ConversationGroupingService`
   re-checks every ancestor's visibility per reader; the envelope store
   must apply the same per-reader predicate and must never place a
   ciphertext's routing metadata (participants, timing) into a public
   timeline payload.
3. **No leakage via notifications.** Notification rows for DMs carry actor
   + conversation reference only; the notification preview path must not
   index, cache or render envelope content (there is no plaintext to
   render — sender-controlled preview strings are forbidden in v1).
4. **No leakage via search.** `SearchRecord` already refuses non-public
   objects; the envelope store gets no `SearchIndex` port at all. Full-text
   search over DM ciphertext is impossible by construction; metadata
   search (participant, date) is a separate product decision, off by
   default.
5. **No leakage via profile/outbox/media.** DM envelopes never appear in
   the actor outbox, profile collections, media pipelines or link previews.
   Remote media in DMs, if ever supported, is a separate encrypted-attachment
   design (ADR 0010 allows "an encrypted attachment reference").
6. **Replay and revocation.** Inbound reuses the `ActivityLog` replay
   cache, `MAX_SKEW_SECONDS` clock window and signature verification;
   revoked devices/accounts fail `device_not_authorized`; a removed member
   must not receive future group messages (MLS commit path, client-side).
7. **Blocked actors.** Both directions: a local user's block/mute policy
   and the host `BlockedActorPolicy`/`InboundBlockRepository` apply before
   storage and before delivery, mirroring `shouldNotify()` /
   `filterInteractionRecipients()` in `InboxService`.

## 5. Ports and host boundary

Per the one rule (nothing in `src/` references a host), the new surface is
ports + services:

- `DirectMessageRecipientResolver` (new port, working name): handle/actor
  id → registered (account, device, key package) or a stable refusal
  reason. Implemented per host; backed by `MentionResolver` +
  device-registry reads where available.
- `DirectMessageEnvelopeStore` (new port): ciphertext envelopes, delivery
  state, membership, idempotent by envelope id. Contract test like the
  existing repository test cases.
- Reused unchanged: `JobQueue`/`FederationDeliveryHandler` pattern (a DM
  delivery job type with the same guard/retry semantics, but per-device
  targets), `ActivityLog` replay, `ConversationMarkerRepository` (extended
  or paralleled), `DirectMessagePolicy` semantics extended to remote
  recipients.
- **Not in core:** the MLS implementation itself. It is client-side per
  ADR 0010 §"Library and primitive availability"; the PHP server validates
  opaque envelopes only. No new Composer dependency is implied by this RFC.

## 6. Migration and compatibility

- **No plaintext migration.** Existing local direct posts keep their
  `Post` representation and are not converted into envelopes or remote
  messages (ADR 0010).
- **Feature gate.** Disabled by default (`messaging.e2ee.enabled = false`);
  no route accepts remote DM content while disabled, and there is no
  plaintext fallback on rollback — ciphertext is preserved for clients
  holding key material.
- **Schema ownership.** Envelope/device/key-package/membership tables are
  host-owned migrations per ADR 0004; the core ships schema classes and
  contracts, hosts run the importer/runner.
- **API compatibility.** Existing `conversations.*` and Mastodon
  conversation routes keep their shapes; new fields (e.g. `kind`)
  are additive. `HostBridge` contract versioning rules apply if the shared
  UI surfaces DM rows.
- **Interoperability.** Envelope v1 is the only accepted version/suite;
  unknown versions refuse, never downgrade. Cross-implementation vectors
  are an exit criterion, not assumed.

## 7. Phased implementation plan

Mapped from the issue's phases onto the ADR 0010 delivery phases. Each
phase lists its test strategy; the security gates in the threat model are
the release bar for the whole feature, not per-phase.

| Phase | Scope | Tests |
| --- | --- | --- |
| **P0 — this RFC** | Semantics decision recorded; ADR 0009/0010 already accepted | Docs link/attribution checks; ADR cross-references stable |
| **P1 — envelope & device store** | `DirectMessageEnvelopeStore`, device/key-package registration endpoints, membership records, feature gate | Port contract tests (in-memory + PDO); idempotent envelope-id writes; gate-off refusal tests; schema/migration tests per ADR 0004 |
| **P2 — outbound path** | `CreatePost`-adjacent compose input for remote recipients via `DirectMessageRecipientResolver`; targeted signed delivery jobs reusing `FederationDeliveryHandler` semantics; `PostDelivery`-style status | Unit: recipient validation, inherited participant set, refusal reasons stable; integration: local→remote send with ack, retry, dead-letter; adversarial: no fan-out to follower/shared inboxes (assert job targets), no outbox/search/profile rows |
| **P3 — inbound path** | Inbox activity/endpoint for envelopes: signature → actor binding → replay → membership/block checks → store; `Delete`/revoke handling | Adversarial: BCC/CC-shaped envelopes, wrong-recipient devices, replayed ids, stale epoch, unknown actor, blocked sender/recipient, oversized ciphertext; ordering/replay convergence tests mirroring `handleCreate` idempotency |
| **P4 — conversation read model** | Envelope-backed conversations in the `conversations.*` + Mastodon APIs; markers keyed by conversation+message-ref; cursors stable across missing roots/deleted accounts | Contract: cursor stability, monotone markers, unread count cap, dismiss-until-new; isolation: participant A cannot read B's thread (404 not 403 where the local code already does so) |
| **P5 — client MLS + audit** | Vetted MLS provider behind a client interface; RFC 9420 vectors; multi-device; independent security review | Interop vectors, forward/backward secrecy tests, device compromise/revocation, log/DB inspection proving no plaintext stored |
| **P6 — AT Protocol Chat (optional, separate)** | Own adapter/port per ADR 0007; never shares the AP envelope format | Adapter contract tests; explicit non-mapping tests |

Cross-cutting test requirements from the issue's acceptance list, each
already partially covered by existing mechanisms and each needing an
explicit DM analogue:

- BCC/CC leakage, unauthorized direct reads, outbox disclosure,
  recipient expansion → P2/P3 adversarial tests + a fixture asserting the
  activity/envelope bytes contain only named recipients.
- Signed replay and revoked access → reuse `ActivityLog` + device-status
  checks; dedicated replay-window tests.
- Local↔remote exchange with acknowledgment, retry, delivery status → P2/P3
  integration fixtures (two core instances, like the existing federation
  test harness).
- Thread/participant isolation and stable cursors incl. missing roots → P4.

## 8. Open questions for reviewers

1. **Unified inbox vs. separate lists.** Should the `conversations` API
   merge local direct posts and remote E2EE conversations, or keep them as
   two sources the client merges? Recommendation: unified list, `kind`
   field, because the user's mental model is one DM inbox — but this is a
   product call.
2. **ActivityPub wrapping.** ADR 0010 specifies "JSON over the existing
   authenticated HTTP surface". Whether a `Create`/`Delete` AP envelope is
   *also* emitted for peer compatibility (carrying only the opaque
   ciphertext) is undecided; recommendation: dedicated endpoint first,
   AP wrapper only if a real peer requires it.
3. **Read receipts.** v1 has none federated. If wanted later, they must be
   E2EE-protected metadata inside the group, never a server-visible
   receipt — flagged so nobody adds a plaintext `Read` activity.
4. **Group changes.** Adding/removing participants mid-conversation is an
   MLS commit flow owned by clients; the server's role is membership
   metadata + routing. The exact server-visible membership-update
   signalling needs design in P1.
5. **Mastodon-compat surface.** The Mastodon conversation API exists
   locally; whether it exposes E2EE conversations (which Mastodon itself
   does not have) is a compatibility-vs-honesty question for reviewers.

## 9. What this RFC does not do

- No `src/` changes; no new dependencies; no route added.
- Does not weaken `RemotePostFactory`'s `unsupported_audience` refusal or
  `RemotePostAccess`'s direct refusal — those stay exactly as they are.
- Does not implement MLS, envelopes, devices or stores; it specifies them
  sufficiently that implementation can proceed phase by phase under the
  existing ADRs.
- Does not close issue #19; it is the design-review artifact the issue
  requires before implementation.
