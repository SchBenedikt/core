# Jobs and delivery

Federation is asynchronous: a post is stored and returned to the user before
any peer is contacted. The queue is the boundary between those two facts.

## Contract

```php
interface JobQueue
{
    public function push(string $type, array $payload, ?DateTimeImmutable $availableAt = null, ?JobSubject $subject = null): Job;
    public function reserve(int $limit, DateTimeImmutable $now): array;
    public function complete(Job $job): void;
    public function cancelBySubject(JobSubject $subject): int;
    public function fail(Job $job, Throwable $error, DateTimeImmutable $now): void;
    public function deadLetter(Job $job, Throwable $error, DateTimeImmutable $now): void;
    public function findDeadLettered(string $jobId): ?Job;
    public function retryDeadLetter(string $jobId, string $retriedBy, DateTimeImmutable $now): ?Job;
    public function pendingCount(): int;
    public function deadLetterCount(): int;
}
```

- `push` stores a job that is due now (or at a given time) and returns it with
  a stable id. An empty type throws `InvalidJobException` with the stable code
  `invalid_job_type`.
- `reserve` hands out due jobs; a reserved job is not handed out twice.
- `complete` removes it. The PDO adapter only removes a row that is currently
  reserved, so a stale worker cannot delete an unreserved job.
- `fail` returns it with a later `availableAt`, or dead-letters it once the
  retry ceiling is reached.
- `deadLetter` records a terminal failure immediately. It never schedules
  another attempt. Adding this method to `JobQueue` is a breaking change for a
  custom host adapter.
- `findDeadLettered` returns the dead-lettered row for an id, or `null` when no
  such dead row exists.
- `retryDeadLetter` revives that same row: it clears the reservation and the
  error, resets `attempts` to zero and stamps `retried_at`/`retried_by` for the
  audit trail. Because the job id never changes, its delivery record and its
  stable activity id survive the retry, which is what makes the recovery
  idempotent at the peer. `null` means the id is unknown or not dead-lettered;
  the row is never resurrected twice. Adding these methods to `JobQueue` is a
  breaking change for a custom host adapter.

`InMemoryJobQueue` is the reference implementation. `PdoJobQueue` applies the
same rules against `social_job`: `MAX_ATTEMPTS = 5`, first retry after 30 s,
doubling to a 3600 s ceiling. Its reservation TTL is
`PdoJobQueue::RESERVATION_SECONDS = 300`, so a worker that dies after reserving
does not strand the job.

The delay doubles per attempt up to the 3600 s ceiling and is jittered into
its upper half (`JobBackoff`), so workers do not retry in lockstep. A failure
implementing `RetryAfterAware` — the delivery handler's `Retry-After` —
raises the floor to the peer's requested delay, capped at
`JobBackoff::MAX_RETRY_AFTER_SECONDS` (86400 s).

| Attempt | Nominal backoff | Actual wait |
| --- | --- | --- |
| 1 | 30 s | 15–30 s |
| 2 | 60 s | 30–60 s |
| 3 | 120 s | 60–120 s |
| 4 | 240 s | 120–240 s |
| 5 | dead letter | — |

## Durable queue

```php
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\PdoJobQueue;

JobSchema::create($connection);
// Existing installation: JobSchema::upgrade($connection);
$queue = new PdoJobQueue($connection, $clock, $ids);
```

`PdoJobQueue` stores each job in `social_job`, reserves with a conditional
update inside a transaction, and implements `complete()`/`fail()`/
`deadLetter()` in SQL. Account-originated jobs also carry an optional
`JobSubject::account($localUserId)` envelope (`subject_type`/`subject_id`),
which `cancelBySubject()` removes when that account is deleted. The worker
re-checks the account deletion guard before running a handler, so a reserved
job cannot publish after its account was erased. `complete()` and `deadLetter()` require the row to still
be reserved; an unreserved or already finished job is a no-op. A new process or
connection sees the same pending jobs. The columns and indexes are in
`JobSchema::statements()`; a fresh host applies that DDL and passes the adapter
to `Application::forHost()`. An existing host runs `JobSchema::upgrade()`
instead: it adds the two nullable subject columns and their index without
dropping pending jobs, and is safe to repeat. Legacy rows keep `NULL` subject
columns and are therefore not cancelled by an account deletion; they remain
unattributable. Tests may keep `InMemoryJobQueue`.

The account's ActivityPub actor `Delete` and outgoing `Undo(Follow)` deliveries
are queued after its ordinary jobs are cancelled. They intentionally have no
account subject: the write gate must not prevent those final notices from
being delivered. Their activity ids are stable across retries.

## Worker

`JobWorker::runOnce($limit)` reserves a batch, runs each job through
`JobHandlerRegistry`, and **continues after a failure**: the outcome is logged,
the rest of the batch still runs. The caller decides the cadence —
cron every minute, a systemd service in a loop, or a test calling it directly.

The worker separates three outcomes:

| Outcome | Queue call | Log code | Retried? |
| --- | --- | --- | --- |
| Handler throws a `TerminalJobException` | `deadLetter()` | the exception's code, e.g. `invalid_job_payload` or `unknown_job_type` | no |
| Handler throws anything else | `fail()` | `job_handler_failed` | yes, with backoff |
| Handler succeeded, but removing the reservation throws | none | `job_completion_failed` | no handler rerun |

The completion case is deliberate. The side effect already happened; calling
`fail()` would make the queue run the handler again and duplicate it. The
reservation stays in place, and the durable queue's TTL lets a later worker
recover it. The logged error is the operator's signal that completion needs
attention.

## Handlers

A handler is `handle(Job $job): void`. It may throw; the queue owns the retry
policy, not the handler. `FederationDeliveryHandler` distinguishes:

- transport failure (`HttpClientException`) → retry;
- 408, 425, 429 and 5xx → retry; a `Retry-After` header on the answer rides
  on the `DeliveryFailedException` and the queue waits at least that long;
- 3xx and every other 4xx → `DeliveryRejectedException`, a terminal error
  (`delivery_rejected`): the same signed request cannot succeed later, so
  the job dead-letters at once with the status as its reason;
- malformed stored payload (`InvalidJobPayloadException`) or an unknown job
  type (`UnknownJobTypeException`) → terminal: the worker dead-letters it at
  once, without spending the remaining attempts on input that cannot change.

A `federation.deliver` job may also carry a `guard` descriptor. Before
signing, `FederationDeliveryHandler` asks an `OutboundInteractionGuard`
whether the interaction is still current; a job whose lifecycle was superseded
completes without a request instead of resurrecting or erasing the newer
state. The descriptor's `type` key selects the guard:

- `reaction` (the default) asks `ReactionInteractionGuard`, used by outbound
  Like/Announce/EmojiReact and their Undo jobs — a like→undo→like sequence
  must not let a stale job resurrect or erase the newer state;
- `post` asks `PostDeliveryGuard`, used by Create/Update/Delete jobs — the
  guard re-reads the post so a stale revision cannot regress the peer, a
  deleted post accepts only its `Delete`, and a live post never delivers one;
- any other type, a malformed descriptor, or a policy payload with no policy
  guard wired is `InvalidJobPayloadException` → terminal.

The handler also accepts a `policy` descriptor (`subject_id`, `actor_id`) that
`OutboundPolicyGuard` answers with a drop reason. Reaction deliveries carry
one; `BlockPolicyGuard` re-checks block and inbound-block state **at dispatch
time**, so a block or mute that landed after enqueue still stops the send.
A non-null reason completes the job without a request and records the reason
on the interaction delivery record as `dropped` — a terminal state that later
transitions cannot overwrite, so the row keeps explaining why nothing was
sent. Post deliveries carry no `policy` descriptor: the inbox fan-out has no
per-recipient actor id at enqueue time, so a block that lands between enqueue
and dispatch is still delivered for posts (the guard still suppresses stale
revisions). Mutes are deliberately not a drop reason — a muted actor may
still receive deliveries the local user chose to send.

Every outbound interaction (Like, Announce, Undo and their peers' replies) is
also written to `social_interaction_delivery` at enqueue time — one row per
job id — and an `InteractionDeliveryTracker` job observer keeps its state in
step with the queue: `sending` on reserve, `delivered` on complete, `failing`
on fail, `abandoned` on dead-letter, `dropped` on a policy refusal. Post
deliveries keep the same observability through `social_post_delivery`;
follows through `social_followed_actor.delivery`.

## Delivery diagnostics

Three reads answer "where did it get to" without touching the queue's live
rows, because a completed job is deleted and only the durable records keep
the outcome:

- `GET /api/v1/federation/deliveries` lists the signed-in account's
  interaction deliveries (Likes, EmojiReacts, Announces and their Undos),
  newest first, with an optional `?state=` filter and `?limit=` (default 50,
  cap 200). Each entry carries the job `id` — the same id the retry route
  takes — the activity `type`/`activity` id, `state`, `attempts`, the
  sanitized `error`, the remote `host` and the `actor`/`object` URLs.
  Payloads, inbox URLs and signatures are never exposed.
- `GET /api/v1/posts/{id}/delivery` reports per-state counts and one entry
  per remote host for a post the viewer authored.
- `GET /api/v1/following` embeds each edge's `delivery` state and
  `retryable` flag.

Interaction delivery states mirror the queue lifecycle: `waiting` (queued,
not yet reserved), `sending` (reserved, in flight), `failing` (attempt
failed, retry scheduled), `delivered` (peer answered 2xx), `abandoned`
(retries exhausted or terminal error — the dead letter), and `dropped`
(dispatch-time policy refused the send because a block or mute landed after
enqueue; deliberate, not a failure). `attempts` counts tries on the current
cycle and `last_error` is the queue's sanitized reason, never a response
body. Rows are pruned after `InteractionDeliveryRepository::RETENTION_SECONDS`
(seven days), so an old dead letter eventually stops listing — the queue
row itself is the longer-lived record.

To diagnose a dead job an operator correlates three places: the delivery
record above for the logical outcome, the `social_job` row for the queue's
own `last_error`, `attempts` and `retried_at`/`retried_by` audit columns,
and the worker log for the `job_handler_failed` / terminal error codes
(`JobFailureCode`). A `federation.deliver` dead letter whose delivery record
says `dropped` was refused on purpose; one that says `abandoned` exhausted
its budget and is the retry candidate.

## Dead-letter recovery

A dead-lettered `federation.deliver` or `federation.follow` job is not lost:
the row is kept precisely so it can be inspected and revived. Two layers make
that safe:

- `JobQueue::findDeadLettered()` / `retryDeadLetter()` revive the **same** job
  row, so its id — and therefore its delivery record and its stable activity
  id — is unchanged. The peer's dedup on the activity id makes a re-sent
  activity a no-op, and the revived row gets a fresh attempt budget
  (`attempts` reset to 0) plus `retried_at`/`retried_by` audit columns.
- `FederationDeliveryRetryService` wraps that with authorization:
  `POST /api/v1/federation/deliveries/{id}/retry` answers 401 without a user,
  404 when the job is unknown, not dead-lettered, of another type, or owned
  by a different account (ownership is proven by the job's account subject,
  falling back to the delivery record's subject or the post's author), and
  409 `delivery_not_retryable` when the owner may not retry — e.g. a follow
  job whose edge already left `Pending`, or whose delivery never abandoned.
  On success the matching delivery record (`social_interaction_delivery`,
  `social_post_delivery` or the follow row) is reset to `waiting` with zero
  attempts so diagnostics show the recovery.

`federation.follow` dead letters are retried through the same route: a `follow`
operation requires the edge to be `Pending` with an `Abandoned` (or absent)
delivery, while an `undo` operation has no local edge left and is always
retryable by its owner.

A terminal exception implements `TerminalJobException` and exposes a stable
`errorCode()`. A handler that knows its input is permanently invalid should
throw one of these rather than a generic exception.

## AT Protocol sync

`atproto.sync` runs one bounded inbound page. The payload is an optional
integer `limit` between 1 and 100; anything else is terminal
`invalid_job_payload`. The handler calls `AtprotoSyncService::sync($limit)`,
which pulls outside the transaction and commits records and the checkpoint
together. A source or transport failure is retried by the normal backoff; a
source-name mismatch or handle/DID identity conflict is logged and the job
completes so one poison page does not block the worker. The handler is
registered only when the assembly has an `AtprotoEventSource`; a host without
one still uses `atproto.publish` and `atproto.delete`. Schedule the job with
`{ "limit": 50 }` or no payload; backfill is a host-called service operation,
not an automatic queue fan-out.

## Shared-inbox batching

`FollowerInboxResolver` asks the repository for one effective inbox per
follower: `shared_inbox_url` when present, otherwise `inbox_url`. Duplicate
effective URLs collapse before jobs are written, so one post to two followers
on the same server is one job to that server's shared inbox. The payload and
handler stay one-inbox/one-activity; batching happens at the inbox selection,
not by inventing a multi-recipient request. Follow, Undo and Accept always use
the individual inbox. See [shared inboxes](shared-inboxes.md).

## Follow and Undo jobs

Outgoing follows use `federation.follow`, not the generic `federation.deliver`.
The payload carries `operation` (`follow` or `undo`), `follow_id`, `inbox`,
`activity` and `key_id`. A `follow` job re-reads the row before every attempt
and becomes a no-op if the row is gone or no longer pending; that is how an
Unfollow wins a race against a still-queued Follow. An `undo` job has no local
row because Unfollow removes it before the job runs. Both are ordinary retried
jobs: a non-2xx answer or transport failure leaves the same payload queued for
the next attempt, and the activity id derived from the follow row makes the
receiver's handling idempotent.

## Account move jobs

An accepted `Move` is processed by `account.move` with `{"event_id": "…"}`.
One run handles at most 20 outgoing or incoming edges, saves each completed row
id on the move and queues the same job again while work remains. A retry after
an interruption therefore skips the edges already recorded; a duplicate
inbound Move finds the completed row and queues nothing. The migration queues ordinary
`federation.follow` jobs (including their Undo) and `federation.deliver` jobs
for the outbound Move, so network failures use the normal retry/backoff
policy. See [account moves](federation.md#account-moves).

## Idempotency

A retry must be safe for the receiver. Two things make it so:

1. the activity id is derived from the post id, so the same post produces the
   same `Create` id on every attempt;
2. the payload is built once, at write time, not rebuilt at delivery time.

A peer that sees the same activity id twice can ignore the second one.

## Failure codes

`JobFailureCode` holds the stable log/operator codes. They are not HTTP
response codes.

| Code | Source | Terminal |
| --- | --- | --- |
| `invalid_job_type` | `push()` rejects an empty type with `InvalidJobException` | n/a (nothing was queued) |
| `invalid_job_payload` | A payload-specific `TerminalJobException` | yes |
| `unknown_job_type` | No handler is registered for the stored type | yes |
| `job_handler_failed` | Any other handler exception | no; normal retry |
| `job_completion_failed` | The handler succeeded but `complete()` threw | no retry; leave the reservation for TTL recovery |

See [error codes](../reference/error-codes.md#worker-and-queue-failure-codes)
for the log shape. A dashboard should match on these strings, not on the
human-readable message.

## Adding a job type

1. Add a case to `JobType`.
2. Implement `JobHandler`.
3. Register it in the host's `JobHandlerRegistry`.
4. Keep the payload JSON-serialisable and small; it is stored, not referenced.

Do not put a service object or a closure in a payload. The durable queue will
serialise it, and a closure cannot be serialised.
