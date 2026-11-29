# Remote outbox backfill

The inbox only stores what a peer delivers. If a delivery was lost, or a local
account followed an actor after it had already posted, `RemoteOutboxBackfill`
can read that actor's public outbox and store the missed `Create` and
`Announce` activities. When a `RemoteMediaService` is wired, it also catches up
the images advertised by those activities through the same guarded importer
the inbox uses.

It is an explicit host operation, not a route and not part of `POST /inbox`.

## Use it

`Application::forHost()` exposes a service when it has an HTTP client:

```php
$report = $app->backfill->backfill(
    actorId: 'https://remote.example/users/bob',
    outboxUrl: 'https://remote.example/users/bob/outbox',
    maxPages: 10,
    maxItems: 200,
);

$report->toArray();
// ['pages' => 1, 'items' => 20, 'stored' => 3, 'duplicates' => 17, 'skipped' => 0]
```

`Application::inMemory()` returns `null` for `$app->backfill` when no HTTP
client was passed. A host may also construct the service directly with an
`HttpClient`, the `RemotePostRepository`, the `FollowingRepository` and a
`RemotePostFactory`; pass the optional `RemoteMediaService` and logger to add
historical media catch-up. The media importer only exists when the application
also has a blob store and a bounded HTTP client, exactly like the inbox
importer.

A backfill run uses the normal `media.remote_fetch` switch and limits. With the
switch off, posts are still stored but no image is requested; a later run with
the switch on goes through the importer again and can repair those posts.

## Rules

| Rule | Why |
| --- | --- |
| The actor must be followed by at least one local account | A backfill must not turn an arbitrary URL into an outbound fetch and a shared remote-post write; anonymous profile reads stay cache-only, which is a host concern |
| An optional `BlockedActorPolicy` can refuse the actor first | The same host policy that refuses inbound content also refuses a fetch that would restore it |
| Only the outbox's own origin is followed through `first`/`next` and through URI references | A remote document must not redirect the fetch at another host |
| Page links cannot carry credentials | A `user:pass@` URL would smuggle authority into every later hop |
| `maxPages` and `maxItems` are required bounds | A peer cannot create unbounded work by advertising a huge collection |
| URI-only entries and `Create.object` references resolve under a per-page budget (six fetches, three-second timeout) | Reference resolution is bounded work; the unfinished entry stays in the cursor when the budget runs out |
| A fetched reference must answer with the exact `id` that was requested | A peer cannot substitute a different document for the URI the outbox listed |
| A failed reference is isolated to its entry | One unavailable post does not block the rest of the page |
| Only `Create` and `Announce` are imported | These are the activities the inbox stores; other types are counted as skipped |
| The activity id is not claimed in the `ActivityLog` | A later signed delivery is deduplicated by the remote-post primary key, not rejected as a replay |
| Images only go through the existing `RemoteMediaService` | The same URL scheme, DNS/address checks, redirect rechecks, timeout, body limit, MIME/dimension validation and four-attachment cap apply as on the inbox path |
| A failed image never changes the post outcome | One bad historical attachment is logged and skipped; the post is still stored or counted as a duplicate, and other attachments remain available |
| A duplicate activity is re-run through the idempotent media importer | This repairs rows created before media ingestion or during a disabled/failed period; the unique `source_url` reuses an existing local copy instead of creating a second row or blob |
| Existing attachment links are preserved | If one advertised URL can no longer be fetched, a repeat does not drop an attachment that was already local and displayed |

The outbox root may be an `OrderedCollection` with a `first` URL or embedded
page. Each page is read from `orderedItems`; a `next` URL is followed until the
page or item limit is reached. A missing `next` ends the run normally.

Collection links accept the shapes peers emit: a URL string, an ActivityStreams
`Link` (`href`), a bare reference (`id`/`@id`) or an embedded page. Relative
links resolve against the document's own `id` when it is an absolute http(s)
URL, else against the URL the document was fetched from, so an embedded first
page can carry `next: "?page=2"`-style continuations. An embedded `next` page
resumes through its own `id`; one without an `id` is refused as
`invalid_document` because a batch could not resume inside it.

`orderedItems` entries may be embedded activities or URI-only references —
a string, a `Link`, or a bare `{'id': ...}` object. A reference is fetched
under the per-page budget, must stay on the outbox origin and must answer with
the exact `id` that was requested; any transport, status, JSON or identity
failure is counted as `skipped` and never aborts the page. A `Create` whose
`object` is a URI (or URI-only object) is resolved the same way before the
shared factory rules run; `Announce`, `Update` and `Delete` object references
keep their id-only handling. Entries that need more reference fetches than the
budget still holds are deferred: the batch stops before them and the cursor
keeps their offset, so the next batch resumes exactly there. The synchronous
`backfill()` loops the same batches internally, so it honours the same
budget — with `maxPages`/`maxItems` as totals across the whole run.

## What the report means

- `pages` — collection pages consumed, fetched or embedded.
- `items` — entries seen, up to `maxItems`.
- `stored` — new remote-post rows.
- `duplicates` — an activity id that already existed; no second row was made.
- `skipped` — unsupported type, foreign actor, or an activity that failed the
  same validation the inbox uses.

The counts describe post rows only. Media is best-effort and may be absent from
a stored or duplicate post; its failures are logged with the stable
`remote_media_*` reasons in [media](media.md#failure-reasons) and do not turn
the activity into `skipped`.

Malformed individual entries do not abort the run. A page that cannot be
fetched, an invalid document or a cross-origin pagination link raises
`RemoteBackfillException` with a stable reason:

| Reason | Meaning |
| --- | --- |
| `blocked_actor` | The host's `BlockedActorPolicy` refuses the actor; nothing was fetched |
| `not_followed` | No local account follows the actor; nothing was fetched |
| `invalid_outbox` | The outbox URL is not an absolute HTTP(S) URL |
| `fetch_failed` | A transport error or a non-2xx answer |
| `invalid_document` | The page is not a JSON object or has malformed paging or link fields |
| `pagination_scope` | `first`/`next` pointed at another origin |

## Queued, resumable backfill

`RemoteOutboxBackfill::backfill()` is the synchronous form. For large outboxes
a host should instead schedule the job-based form, which `Application::forHost()`
exposes as `$app->backfillScheduler` (`null` without an HTTP client, like
`$app->backfill`):

```php
$app->backfillScheduler->schedule(
    actorId: 'https://remote.example/users/bob',
    outboxUrl: 'https://remote.example/users/bob/outbox',
    maxItems: 50,   // items per batch, 1–200, default 50
    maxPages: 5,    // page fetches per batch, 1–10, default 5
);
```

Call it when a local account follows the actor, or from a maintenance command.
`schedule()` writes a durable checkpoint row
(`RemoteBackfillCheckpointSchema::TABLE`, one row per actor) and pushes one
`federation.outbox.backfill` job whose payload carries only the actor id. Each
worker run advances the checkpoint by at most the batch limits, then either
marks it `completed` or queues its own continuation — so the backfill survives
restarts and drains through the ordinary job queue. A host must create the
checkpoint table (`RemoteBackfillCheckpointSchema::create()` for a fresh
database, `::upgrade()` for an existing one, both idempotent) and register the
handler, which `Application` already does.

Resume semantics:

- The checkpoint stores the page URL, an `embedded` flag for `first` pages
  carried inside the outbox document, and an item offset, so a batch that ends
  mid-page continues at the first unprocessed entry instead of restarting.
- Replayed or duplicated jobs re-read the checkpoint before any network access
  and resume at the stored cursor; stored activities deduplicate on their ids,
  so overlapping runs cannot create a second post row.
- `schedule()` on a still-running checkpoint keeps its cursor and limits and
  only ensures a job is queued; on a `completed` or `failed` checkpoint it
  starts a fresh run, which is also how an operator retries.
- `fetch_failed` is rethrown so the queue retries with backoff. Every other
  refusal (`not_followed`, `blocked_actor`, `invalid_outbox`,
  `invalid_document`, `pagination_scope`) marks the checkpoint `failed` with
  the stable reason and completes the job — a poisoned outbox cannot burn
  attempts. Schedule again to restart once the cause is fixed.
- The checkpoint also carries a cumulative page budget (500 pages by
  default): per-batch limits bound each job, but a `next` chain that never
  ends would otherwise requeue forever. Hitting it fails the checkpoint with
  `page_budget_exceeded`; schedule again for a fresh run.

## What it does not do

This is not a complete mirror. It does not fetch replies, threads, context or
`Delete` activities; those need separate fetching and retention rules. A URI
`Announce` resolves only its target id — the announced post is not fetched
from its own origin. Media is imported only from the resolved object of an
imported `Create` or `Announce`: skipped entries do not trigger a media fetch.
Draining the job queue and the checkpoint schema remain host concerns; call
`schedule()` after a local follow or from a maintenance command. There is no
automatic retry of a failed historical image beyond the next backfill batch.

The profile-open flow around the backfill is also a host concern: the host
queues `schedule()` only for signed-in viewers (anonymous reads serve the
cache alone), reports the pending import to the client, and bounds how often
a profile page may re-arm a finished backfill. The core guarantees the
import itself is bounded, resumable and fail-closed; it cannot see who asked
for it.

The inbox and the backfill share `RemotePostFactory` and
`RemoteMediaService`, so the same object gets the same content, content
warning, author, timestamp fallback and media rules whichever path stored it.
The inbox still imports media for a live delivery after its own insert; the
backfill does the same after its insert and on a duplicate row.
