# Jobs and delivery

Federation is asynchronous: a post is stored and returned to the user before
any peer is contacted. The queue is the boundary between those two facts.

## Contract

```php
interface JobQueue
{
    public function push(string $type, array $payload, ?DateTimeImmutable $availableAt = null): Job;
    public function reserve(int $limit, DateTimeImmutable $now): array;
    public function complete(Job $job): void;
    public function fail(Job $job, Throwable $error, DateTimeImmutable $now): void;
    public function deadLetter(Job $job, Throwable $error, DateTimeImmutable $now): void;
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
signing, `FederationDeliveryHandler` asks its `OutboundInteractionGuard`
whether the interaction is still current; outbound Like/Announce/EmojiReact
and their Undo jobs carry one, so a job whose lifecycle was superseded
(like→undo→like) completes without a request instead of resurrecting or
erasing the newer state.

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
