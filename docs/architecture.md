# Architecture

The core is a hexagonal application: the domain and its services know nothing
about the host, and everything a host must provide is an interface in
`src/Platform/`.

```
            ┌─────────────────────────────────────────────┐
  HTTP ───► │ Kernel → Router → Middleware → Handler       │
            │                      │                      │
            │                      ▼                      │
            │                Service (validation,          │
            │                transactions, fan-out)        │
            │                 │            │               │
            │                 ▼            ▼               │
            │       Domain/Repositories  JobQueue        │
            │       InboxResolver                        │
            └─────────────────┬────────────┬───────────────┘
                              │            │
                   ┌──────────▼──┐   ┌─────▼─────────┐
                   │ Connection  │   │ HttpClient    │
                   │ BlobStore   │   │ Clock, Config │
                   │ (host ports)│   │ (host ports)  │
                   └─────────────┘   └───────────────┘
```

## Layers

| Layer | Responsibility | Must not |
| --- | --- | --- |
| `Http` | routing, request/response, middleware, error rendering | contain business rules |
| `Api` | one handler per route: input → service → output | hold state between requests |
| `Service` | validation, orchestration, transactions, queue pushes | know about HTTP or SQL |
| `Domain` | entities, value objects, repository and resolver ports | depend on anything else |
| `Protocol` | ActivityStreams documents, RSA, HTTP signatures | read the database |
| `Jobs` | queue contract, worker loop, retry rules | know what a job means |
| `Platform` | ports a host implements | import a host |

`Domain\Federation` holds the follow graph, the remote-post store, the
per-user block store, the remote-attachment candidate, the optional
`LocalActorSearch` read capability and the `InboxResolver` seam.
`Domain\Timeline` owns the combined home-timeline read model; `Domain\Post`
keeps the optional `PostSearchRepository` next to the post store.
`Domain\Media` owns attachment metadata, its local post link and its remote
post link; the bytes go through the `BlobStore` port and image processing
through the `ImageProcessor` port. These are domain ports, not platform ports:
the question "where does this audience live?" belongs to the application, only
the inbox URLs are data. A follower edge stores both the individual inbox and,
when advertised, the server's shared inbox.

## Request lifecycle

1. The host authenticates and builds a `Core\Http\Request` with `userId`.
2. `Kernel` asks the `Router` for a `RouteMatch` (404/405 are decided here).
3. The matched route and its path parameters become request attributes.
4. Middleware runs outermost first — `MastodonApiGate` hides the optional
   compatibility routes when their switch is off, `RequireAuthentication`
   refuses a route with `requires_auth` when there is no user, and
   `RequireScopes` checks the token scopes a compatibility route declares.
5. The `HandlerResolver` builds the handler lazily and it produces a `Response`.
6. Any `HttpException` becomes the documented JSON error; anything else is
   logged and answered with a 500 that does not leak internals unless the
   kernel is in debug mode.

## Host assembly

`Application::forHost()` is the production composition root. It takes the
host's `Config`, `Connection`, `HttpClient` (optionally `BoundedHttpClient` and
a `HostResolver`), `RsaKeyPair`, `LocalActorDirectory`, durable `JobQueue` and
`ActivityLog`, builds the PDO repositories and services, and returns the same
`Kernel` the reference assembly uses. Remote media is wired only when both the
bounded HTTP capability and a blob store are present. The core supplies
`PdoJobQueue` and `PdoActivityLog` for the last two over that same connection.
`Application::inMemory()` remains the test/demo path; both go through one
private assembly, so the two cannot drift apart. The host still owns
authentication, migrations, the HTTP controller and the worker process. See
[using the core from a host](guides/host-integration.md).

## Repository boundaries and migration

Three repositories share the product, each with one kind of responsibility:
`core` owns social behaviour and protocol rules that both products need;
`AlohaSocial/social` owns Nextcloud adapters, pages, admin settings and
Nextcloud auth; `AlohaSocial/server` owns the standalone bootstrap, accounts,
installer and deployment. A feature needed by only one host stays there. The
full decision and data-ownership rules are in
[ADR 0004](adr/0004-incremental-migration-and-ownership.md).

Existing installations move with a strangler migration. The host imports its
old data into the core schemas, exports the neutral validation dataset and
runs `bin/validate-cutover` to verify that actor URLs, key ids, post URLs,
Create/Delete/Follow/Undo activity ids and outgoing follow row ids did not
change before it cuts over one slice at a time. The core has no Nextcloud
importer and no universal migration runner; those would make one host's schema
part of the shared architecture. The concrete procedure and export format are
in [migrating a Nextcloud installation](guides/migration-from-nextcloud.md).

The shared Vue front end is `@alohasocial/ui`, with a `HostBridge` per host.
It is a separate npm artifact under `ui/`, not a fourth backend and not a place
for OCP or server code. The package now owns the contract, the Vue plugin,
typed core reads, a fake bridge, the read-only public timeline and post detail
screens, and the shared actor header, composer and notification list;
host-specific bridges, mount pages and navigation remain in the hosts. See
[ADR 0005](adr/0005-shared-ui.md) and [shared UI](guides/shared-ui.md).

Version compatibility is explicit rather than implied. `Version::CURRENT` is
the core authority and `ui/package.json` the UI authority; both are released on
the same line (`0.8.x`, where 0.x makes the minor line breaking) and
`api/v1` remains the HTTP contract. The HostBridge contract is separately
versioned (`1`); omitting its optional `contractVersion` means 1, so existing
bridges keep working, while a declared newer contract or an incomplete
`capabilities()` object is rejected at `createAlohaUi()`. PHPUnit and the UI
suite check the pair. See the
[compatibility matrix](guides/host-integration.md#compatibility).

## Writing a post (the implemented vertical slice)

```
POST /api/v1/posts
  └─ CreatePostHandler        parse and validate the shape, including attachment_ids
      └─ PostService::create  trim, length, content warning, visibility,
          │                   attachment ownership and references
          ├─ AttachmentRepository::find   one lookup per referenced id
          ├─ PostRepository::insert       one row + their links in one transaction
          ├─ InboxResolver::inboxesFor    the author's stored followers
          └─ JobQueue::push (per effective inbox) {"inbox", "activity", "key_id"}
                                              │
JobWorker::runOnce ──────────────────────────┘
  └─ FederationDeliveryHandler
      ├─ json_encode the activity built when the post was written
      ├─ HttpSignature::sign   (request-target) host date digest
      └─ HttpClient::request   non-2xx → retry with backoff, then dead letter
```

The inbox list comes from the follow graph: `FollowerInboxResolver` asks
`FollowerRepository::inboxesFor()` for the author's stored followers. Each row
carries its individual inbox and optional shared inbox, so delivery needs no
network lookup at post time. The shared inbox wins when present, and effective
inbox URLs are de-duplicated before a job is queued; two followers on one
server therefore produce one job. Follow, Undo and Accept keep using the
individual inbox.

The activity is built at write time and stored in the job, not rebuilt at
delivery time: an edit between queueing and sending must not change what a
retry sends. Its ids are derived from the instance URL and the post id, so a
retry is idempotent for the receiving server.

## Receiving an activity

```
POST /inbox  or  POST /inbox/shared
  └─ InboxHandler          JSON, then delegate
      └─ InboxService      signature → actor → policy → replay → apply
          ├─ ActorResolver::resolveByKeyId   (HTTP or fixture)
          ├─ HttpSignature::verify           raw body, signed headers
          ├─ BlockedActorPolicy::isBlocked   optional host policy
          ├─ FollowPolicy::accepts            optional Follow approval
          ├─ ActivityLog::claim              replay guard
          ├─ FollowingService::localUserIds  content authorization
          ├─ RemotePostRepository::insert    Create/Announce
          ├─ RemoteMediaService::schedule    queues remote.media.import
          │   └─ JobQueue::push              inside the post transaction
          ├─ RemotePostRepository::softDelete Delete
          ├─ FollowerService::follow         Follow → edge + shared inbox
          └─ JobQueue::push                  Accept → individual inbox
```

Remote media never blocks the acknowledgement: the inbox parses the
advertised attachments and pushes one bounded `remote.media.import` job per
post inside the write transaction. The worker re-validates the stored post
(exists, live, same object) before any network access, then runs the same
guarded path:

```
RemoteMediaJobHandler::handle
  ├─ RemotePostRepository::findByActivityId   re-verify before fetching
  ├─ RemoteMediaService::importCandidates
  │   ├─ RemoteMediaFetcher          HTTP, redirects, SSRF and size guard
  │   ├─ MediaService::upload         existing validation + storage
  │   ├─ RemotePostRepository::findByActivityId   re-check before linking
  │   └─ RemotePostRepository::linkAttachments
  └─ transient fetch failures rethrow        queue retry with backoff
```

Every refusal is an `InboxRejectedException` with a stable reason; the handler
is the only place that maps a reason to an HTTP status. The inbox is enabled
only when an actor resolver, an HTTP client and a signing key are all present —
otherwise both routes answer 503 instead of pretending. The shared route is
the same handler with the same checks, not a separate trust boundary.

## Backfilling an outbox

```
RemoteOutboxBackfill::backfill
  ├─ following/filter and outbox paging guards
  ├─ RemotePostFactory          same Create/Announce rules as the inbox
  ├─ RemotePostRepository::insert
  └─ RemoteMediaService::import
      └─ the bounded fetcher/validator/storage path above
```

A new activity is handed to the media importer after its insert. An activity
whose primary key already exists is still passed to the idempotent importer:
this is how an explicit backfill repairs a post stored while
`social/media.remote_fetch` was off or while an attachment failed, without a
second post row. The importer keeps existing links when one advertised URL can
no longer be fetched, and media failures never change the post's
stored/duplicate result. The backfill remains an explicit host operation; it
is not a route and does not schedule itself. For large outboxes the host can
instead call `RemoteBackfillScheduler::schedule()`, which writes a durable
per-actor checkpoint (`social_remote_backfill_checkpoint`) and queues
`federation.outbox.backfill` jobs. Each job advances the checkpoint by a
bounded item/page budget and requeues itself until the outbox ends, so the
walk survives restarts; the synchronous `backfill()` runs the same batches
internally. Both forms share one walk: `first`/`next` accept URL strings,
Links, references and embedded pages with relative links resolved against the
page's own `id`; URI-only `orderedItems` entries and `Create.object`
references are fetched on the outbox origin under a per-page budget, must
answer with the exact requested `id`, and defer — via the cursor offset —
when the budget is exhausted rather than being dropped. The scheduler fails
a checkpoint that exceeds a cumulative page budget, so a cyclic `next` chain
cannot requeue forever.

## Home timeline

```
GET /api/v1/timelines/home
  └─ HomeTimelineHandler
      └─ TimelineService::home
          └─ HomeTimelineRepository::forUser
              ├─ PostRepository::ownTimeline        reader's own posts
              └─ RemotePostRepository::timelineForActors
                    ├─ FollowingRepository::actorIds reader's outgoing graph
                    └─ BlockRepository::actorIds     actors the reader blocks
```

`PdoHomeTimelineRepository` performs the same combination in one SQL union:
the local branch is scoped to the reader, the remote branch joins
`social_following` on `actor_id` and excludes the reader's `social_block`
rows, and only then are the rows sorted and limited. Filtering each half separately and merging in PHP would make the
cursor ambiguous at a page boundary. A boost is a remote row with
`kind = 'boost'`; it is returned with `boosted_by` set, never duplicated as a
standalone post.

Remote rows are shared by all local followers; the join, not a per-user copy,
is what scopes visibility. A per-user block is a second, private filter on the
same rows: it hides the actor's own content and boosts of that actor's content
from that reader's timeline without deleting the row or affecting another
follower. Deleting a remote post sets `deleted_at`,
so the next home query excludes it while the activity id stays claimed.

An imported image is a normal local `Attachment` with a nullable `source_url`.
`MediaService::presentTimelineEntries` resolves local entries through
`social_post_attachment` and remote entries through
`social_remote_post_attachment`, then presents the same local `url`,
`thumbnail_url` and `alt_text` shape for both. The remote URL is the unique
idempotence key and is never required by a reader.

## Fetching a remote thread

```
GET /api/v1/remote-posts/{id}/thread
  └─ ShowRemoteThreadHandler
      └─ RemoteThreadService::threadForUser
          ├─ RemotePostRepository::findByActivityId
          ├─ FollowingRepository::find / BlockRepository::findByActor
          ├─ RemoteThreadFetcher::fetch(target object)
          │   └─ RemoteFetcher      shared SSRF/redirect/timeout/body guard
          ├─ RemoteThreadFetcher::fetch(parent) up to thread.max_depth
          ├─ RemoteThreadFetcher::fetchReplies(first page only)
          └─ RemoteThreadRepository::upsert  idempotent object-id cache
```

The target is a stored remote activity, but the fetched nodes are objects: an
ancestor or reply may never have been delivered to this instance. That is why
the cache has its own table keyed by object id and never appears in the home
timeline. Ancestors are returned root-first; replies are direct children only,
filtered by `in_reply_to_id === target.object_id`. The reader's blocks are
applied to the target, every ancestor and every reply. A failure to read one
parent or the reply collection is logged and truncates that part of the view;
a target failure is a `502` because the request has no anchor.

`RemoteFetcher` is shared with remote-media ingestion. It owns the
http(s)-only check, userinfo rejection, public-address check on the initial
host and every redirect, manual redirect following, timeout and body cap.
`RemoteMediaFetcher` adds only the media switch, MIME accept header and the
`remote_media_*` reason prefix. Threads add their own limits, cache and stable
`thread_*` reasons without reimplementing the network guard. The thread cache
stores text/structure only; media is not imported.

The same destination rules apply to the write/delivery path:
`FederationTargetGuard` checks inboxes before `FederationDeliveryHandler`
signs or sends, and `Application` wraps every `ActorResolver` in
`GuardedActorResolver` before the inbox can fetch a key. A resolved
`BoundedHttpClient` pins the checked addresses; a plain client still gets the
URL and DNS checks. `DnsHostResolver` is the production default. A local actor
URL under `social/instance.url` is exempt because resolving it is not an
outbound request.

## Mastodon compatibility

The public instance description is assembled from configuration and the
stores the host already passes in; it is not an instance database:

```
GET {mastodon.prefix}/instance
  └─ MastodonPresenter::instance
      ├─ InstanceInfo::describe   social/instance.* metadata, read per request
      └─ InstanceInfo::stats
          ├─ LocalActorCount::localActorCount   if the directory supports it
          ├─ PostCount::countLive               if the post repository supports it
          └─ RemoteDomainCount::remoteDomainCount if the remote store supports it
```

A missing capability becomes `0`; the endpoint does not scan all rows or add a
second statistics table. `contact_account` is projected only when it is
configured and the supplied local directory knows the id.

`POST /api/mastodon/v1/statuses` is not a second write path:

```
POST {mastodon.prefix}/statuses
  └─ MastodonCreateStatusHandler  parse JSON/form, map visibility, read Idempotency-Key
      └─ MastodonService::createStatus
          └─ PostService::create   same validation, storage and delivery as /api/v1/posts
              └─ PostRepository::insert
```

Reads project the same `social_post` rows through `MastodonPresenter`; there is
no compatibility table. `GET {mastodon.prefix}/statuses/{id}` uses the same
visibility check as the core detail route, and
`GET {mastodon.prefix}/accounts/{id}/statuses` opts into followers-only rows
only when the caller is the author or an accepted local follower. The account
list passes the caller through to the presenter, so favourite and poll-vote
flags stay viewer-specific. The deterministic post id (`mastodon-` + hash of
user and key) makes an idempotent retry collide with the existing primary key
and return the stored row. An optional `poll` is validated before `PostService`,
built as a `Domain\Post\Poll`, and inserted in the same post transaction:

```
POST {mastodon.prefix}/statuses  with poll
  └─ MastodonCreateStatusHandler  poll must be an object
      └─ MastodonService::pollFromInput
          ├─ 2–4 PollOption values, 1–50 characters after trim
          ├─ expires_in (300–604800 s) or expires_at, expires_in wins
          └─ CreatePost(poll: Poll)
              └─ PostRepository::insert
                  └─ same transaction: social_post → social_poll → social_poll_option
```

`PdoPostRepository` batches the poll and ordered option rows for a page of
posts instead of querying per status. `MastodonPresenter` projects the Mastodon
poll object and derives `expired` from the injected clock against `expires_at`.
Local votes are keyed by `(post_id, user_id)` in `social_poll_vote`, and the
poll/option counters are advanced by `PollVoteRepository` in the same
transaction as the row; there is no expiry job, and a status without a poll
returns `null`.
The core `Post::toArray()` carries the same optional object for `/api/v1/posts`
and timeline consumers. Media upload reuses the same service as the core route:

```
POST {mastodon.prefix}/media
  └─ MastodonMediaUploadHandler  parse multipart, description/alt_text, Idempotency-Key
      └─ MastodonService::uploadMedia
          └─ MediaService::upload   same validation, thumbnail and cleanup as /api/v1/media
              ├─ BlobStore::put       original + thumbnail
              └─ AttachmentRepository::insert   social_attachment
```

The response is a projection in `MastodonPresenter`, not a second attachment
model. A client idempotency key becomes a deterministic internal `source_url`,
so `MediaService`'s existing source lookup returns the original attachment on a
retry; no idempotency table is added. Metadata updates and deletes stay on the
same row and blobs:

```
PUT {mastodon.prefix}/media/{id}
  └─ MastodonUpdateMediaHandler  JSON/form/multipart description
      └─ MastodonService::updateMedia
          ├─ MediaService::find + ownership + isAttachedToPost
          │   └─ PostRepository::isAttachmentLinked
          └─ MediaService::updateAltText   social_attachment.alt_text only

DELETE {mastodon.prefix}/media/{id}
  └─ MastodonDeleteMediaHandler
      └─ MastodonService::deleteMedia
          ├─ MediaService::find + ownership
          ├─ isAttachedToPost → 422 while a post link exists
          └─ MediaService::discard      row + original + thumbnail
```

`isAttachmentLinked` deliberately counts soft-deleted posts: their link row
survives, so deleting the metadata would leave a dangling reference. The
delete response is the Mastodon empty object `{}` with `200`, and both routes
require `write:media`. Local favourite/unfavourite writes one
`social_favourite` row through `FavouriteRepository`, keyed by the local user
and post, and the presenter batches counts and viewer flags for list reads:

```
POST {mastodon.prefix}/statuses/{id}/favourite
  └─ MastodonFavouriteStatusHandler
      └─ MastodonService::favouriteStatus   visible post + local account check
          └─ FavouriteRepository::insert   social_favourite (user, post) primary key

GET {mastodon.prefix}/timelines/public
  └─ MastodonPresenter::statuses
      └─ FavouriteRepository::countsForPosts / existsForPosts
```

`favourites_count` is public; `favourited` is only true for the authenticated
viewer and is false on the unauthenticated timeline. A repeat favourite is
idempotent through the composite primary key, and unfavourite removes only the
caller's row and is a successful no-op when absent. Private bookmarks reuse the
same pair identity but expose no count and record no notification:

```
POST {mastodon.prefix}/statuses/{id}/bookmark
  └─ MastodonBookmarkStatusHandler
      └─ MastodonService::bookmarkStatus   visible post + local account check
          └─ BookmarkRepository::insert     social_bookmark (user, post) primary key

GET {mastodon.prefix}/bookmarks
  └─ MastodonBookmarksHandler
      ├─ BookmarkRepository::forUser       newest-first (created_at, post_id) cursor
      └─ PostService::getVisible           skip deleted/invisible rows
```

`bookmarked` is viewer-specific in both the single-status and batched
projections. The list cursor is a status id owned by the caller, so an unknown
or foreign id is `404` rather than a probe of another private list. Local
mutes reuse the same private pair identity, but target either a local account
id or a remote actor URL and carry an optional expiry:

```
POST {mastodon.prefix}/accounts/{id}/mute
  └─ MastodonMuteAccountHandler
      └─ MastodonService::muteAccount   local/remote target check + self refusal
          └─ MuteService::mute          social_mute (user, actor) upsert

GET {mastodon.prefix}/mutes
  └─ MastodonMutesHandler
      └─ MuteRepository::forUser        active rows, newest-first (created_at, actor_id)

GET {mastodon.prefix}/timelines/home
  └─ MastodonHomeTimelineHandler        authenticated Mastodon projection and id cursor
      └─ MastodonService::homeTimeline  shared local and accepted-remote timeline

GET {mastodon.prefix}/notifications
  └─ NotificationRepository::listFor    actor NOT IN active notification mutes
```

`muting`/`muting_notifications` are viewer-specific in relationships;
`muted` is the viewer-specific status flag. A mute never deletes a shared
remote row and never changes another account's follow graph. The list cursor
is the account id of one of the caller's active mutes, so an unknown, expired
or foreign target is `404`. Expired rows stay stored but are filtered by every
read; the host may prune them on its own schedule. Local
boosts follow the same pattern but also queue a federation activity:

```
POST {mastodon.prefix}/statuses/{id}/reblog
  └─ MastodonReblogStatusHandler
      └─ MastodonService::reblogStatus   visible public/unlisted post + local account
          └─ BoostService::boost
              ├─ BoostRepository::insert       social_boost (user, post) unique
              ├─ NotificationService::recordReblog(author, booster, post)
              └─ JobQueue::push                one Announce per follower inbox
POST {mastodon.prefix}/statuses/{id}/unreblog
  └─ BoostService::unboost → JobQueue::push Undo(Announce)

GET {mastodon.prefix}/statuses/{id}/context
  └─ MastodonService::context
      ├─ PostRepository::find              visible ancestor chain, oldest first
      └─ PostRepository::repliesTo         breadth-first visible descendants, capped
```

The row is committed before delivery is queued, so a queue failure never
undoes a local action. `reblogs_count`, `reblogged`, the nested `reblog`
wrapper and the `reblog` notification read the same row; a boost of a
followers-only or direct post is refused because announcing it would create a
new audience. `replies_count` counts live direct replies through the existing
`in_reply_to_id` index. Reply context stops at the first invisible ancestor
and applies the viewer's visibility to every descendant, so a public reply
cannot disclose a private parent. Notifications are recorded
next to the interaction, not derived at read time:

```
POST {mastodon.prefix}/statuses/{id}/favourite
  └─ MastodonService::favouriteStatus
      └─ NotificationService::recordFavourite(author, actor, post)
          └─ NotificationRepository::insert   social_notification

POST {mastodon.prefix}/accounts/{id}/follow
  └─ LocalRelationshipService::follow
      └─ NotificationService::recordFollow(target, follower)

POST /inbox (Follow)
  └─ InboxService::handleFollow
      └─ NotificationService::recordFollow(local target, remote actor URL)

GET {mastodon.prefix}/notifications
  └─ MastodonNotificationsHandler
      └─ MastodonService::notifications
          ├─ NotificationRepository::find/listFor (unread only)
          └─ MastodonPresenter::notification + status lookup

POST {mastodon.prefix}/notifications/{id}/dismiss
  └─ MastodonDismissNotificationHandler
      └─ MastodonService::dismissNotification
          └─ NotificationService::markRead → read_at

POST {mastodon.prefix}/notifications/clear
  └─ MastodonClearNotificationsHandler
      └─ MastodonService::clearNotifications
          └─ NotificationService::markAllRead → read_at

GET {mastodon.prefix}/notifications/unread_count
  └─ MastodonNotificationUnreadCountHandler
      └─ MastodonService::notificationUnreadCount
          └─ NotificationRepository::countUnread (capped by the service)
```

The notification id is a hash of recipient, type, actor and optional post. It
is the primary key, so repeating an event is a duplicate insert that the
service resolves by re-reading the existing row; there is no random id and no
second idempotency table. The stored row is historical: unfavourite, unfollow
and post deletion do not delete it. A post that no longer exists is omitted
from the projected notification rather than exposing a deleted status. A
remote actor is stored as its URL and projected as a minimal remote account;
the core does not fetch a profile just to render the notification. The local
account directory distinguishes local actor ids from remote URLs. `read_at`
is a nullable durable marker: dismiss marks one owned row, clear marks every
unread row of the recipient, and the list/count read only rows without a
marker. Dismiss is idempotent for the owner and hides a foreign/missing id as
`404`; clear is idempotent and leaves new events unread. Read rows remain
historical and may be pruned by the host.

Local search is a read-only projection over the same stores, not a search
index or a remote resolver:

```
GET {mastodon.prefix}/search?q=…&type=…&offset=…
  └─ MastodonSearchHandler
      └─ MastodonService::search
          ├─ PostSearchRepository::search   live public posts, lower(content) LIKE
          │   └─ optional authorIds for following=true
          ├─ LocalActorSearch::search       host's local account directory ids
          └─ MastodonPresenter::account/statuses
```

Status search is case-insensitive, matches only live public rows and
uses the stored publish time plus id for stable order; the query's `%` and `_`
are escaped, so they are literal text. No table or index is added. Account
search is optional because a host may not expose a searchable directory; the
route answers `503 search_not_configured` for the affected collection instead
of returning an invented result. `hashtags` is always empty because no hashtag
model exists, and `resolve`/`exclude_unreviewed` have no local effect. Search
pages by `offset`, unlike the cursor-paged timelines.

Local follow/unfollow is a
projection of the same follower graph, not a second relationship table:

```
POST {mastodon.prefix}/accounts/{id}/follow
  └─ MastodonFollowAccountHandler
      └─ MastodonService::followAccount
          └─ LocalRelationshipService::follow
              ├─ LocalActorDirectory        both ids must be local
              └─ FollowerService::follow(local: true)
                  └─ FollowerRepository::insert   social_follower.is_local = 1

GET {mastodon.prefix}/accounts/relationships?id[]=…
  └─ MastodonRelationshipsHandler
      └─ LocalRelationshipService::relationships
          ├─ FollowerRepository::findByActor      following / followed_by
          └─ BlockRepository::findByActor         blocking

GET {mastodon.prefix}/accounts/{id}
  └─ MastodonAccountHandler
      └─ MastodonService::account
          ├─ LocalActorDirectory::has             local id only
          └─ MastodonPresenter::account           counts from the follower graph

GET {mastodon.prefix}/accounts/{id}/followers
  └─ MastodonAccountFollowersHandler
      └─ MastodonService::accountFollowers
          └─ LocalRelationshipService::followerAccountIds
              └─ FollowerRepository::actorIds     local actor URL → local user id

GET {mastodon.prefix}/accounts/{id}/following
  └─ MastodonAccountFollowingHandler
      └─ MastodonService::accountFollowing
          └─ LocalRelationshipService::followingAccountIds
              ├─ FollowingService::followedActors → FollowingRepository
              └─ FollowerRepository::localFollowsByActor → local edges
                   both merged newest-first, then paged with an id cursor
```

`FollowerRepository::inboxesFor()` excludes local rows, so this path queues no
remote delivery and sends no signed `Follow`; `LocalRelationshipService`
combines the follower edge with the outgoing graph for `followers_count` and
`following_count`. The public follower and following lists reuse that same
graph, merging local and remote edges with their stored follow times; a local
actor URL is mapped back to the directory id, while an already-stored remote
edge becomes a minimal remote account without a fetch. The account show and
both lists are public, but an unknown or non-local id is `404`. The lists share
Mastodon's id cursor (`max_id`, `since_id`/`min_id`, limit 40/80) and return a
`Link` header. They add no table, column or migration. `LocalFollowHomeTimelineRepository` decorates the existing home
repository: it fetches the base top page plus the top page of locally followed
authors, applies the same cursor, sort and limit, and delegates unchanged when
there are no local follows. `MastodonApiGate` answers
`404 mastodon_api_disabled` before auth while the switch is off. The prefix is
validated against `/api/v1` and the protocol paths at boot. Timeline and
notification pagination uses the id-aware cursor on `PostRepository` or
`NotificationRepository`; search uses a clamped `offset`. See
[Mastodon-compatible API](guides/mastodon-api.md).

Private lists reuse the same post, follow, block and mute stores:

```
POST {mastodon.prefix}/lists
  └─ AccountListService::create
      └─ AccountListRepository::insert    social_account_list

POST {mastodon.prefix}/lists/{id}/accounts
  └─ AccountListService::addMembers
      └─ AccountListRepository::addMembers
          └─ membership rows               social_account_list_member

GET {mastodon.prefix}/timelines/list/{list_id}
  └─ MastodonService::listTimeline
      ├─ AccountListRepository::memberIds      owned list only
      ├─ PostRepository::timelineForAuthors    public/unlisted, viewer-visible followers-only
      ├─ BoostRepository::timelineForUsers     member boosts
      ├─ RemotePostRepository::timelineForActors  members still followed (AP accepted / ATproto active)
      ├─ MuteService / BlockRepository         viewer filters
      └─ replies_policy                       none / list / followed

GET /api/v1/timelines/home
  └─ LocalFollowHomeTimelineRepository
      └─ AccountListRepository::exclusiveActorIds
          └─ excludes members and their boosts from followed local authors
```

A list belongs to exactly one local user; every read, update, delete and
membership query takes the owner id, so a foreign id is `404`. Membership is
keyed by `(list_id, account_id)` and accepts local account ids plus remote
actor identities — an ActivityPub URL or an AT Protocol DID — without
conflating them; adding a remote member requires a pending or accepted
ActivityPub follow or a pending or active AT Protocol follow, validated for
the whole batch before any write. Membership is not itself a follow edge and
never federates; the list timeline re-checks the follow on every read, so an
unfollow removes the remote content while the row stays until explicitly
removed. The list timeline is a read-time
merge, not a materialized timeline: member posts and boosts are fetched with
the same cursor as the public timeline, counted once per entry, then filtered
for direct visibility, followers-only access, mutes, blocks, replies policy and
the requested cursor. `replies_policy` is evaluated against the parent author:
`none` drops every reply, `list` keeps replies to a member, and `followed`
keeps replies to an account the viewer follows — local or remote — or to the
viewer. The exclusive flag
is consulted by the home timeline repositories for the owner only; it hides
posts authored by members and boosts authored by them or of their posts —
local and remote alike — while leaving the follow graph and the ActivityPub
collections unchanged.

## Following an actor

```
POST /api/v1/following
  └─ FollowRemoteActorHandler  parse actor + inbox
      └─ FollowingService::follow
          ├─ FollowingRepository::insert            state = pending
          └─ JobQueue::push federation.follow        exact Follow + inbox
DELETE /api/v1/following/{id}
  └─ UnfollowRemoteActorHandler
      └─ FollowingService::unfollowById
          ├─ JobQueue::push federation.follow        Undo embedding the Follow
          └─ FollowingRepository::remove              row gone before the worker
worker: federation.follow
  └─ FollowingDeliveryHandler
      ├─ follow: re-read row; skip unless still pending
      └─ FederationDeliveryHandler::deliver
          ├─ HttpSignature::sign   (request-target) host date digest
          └─ HttpClient::request   non-2xx → throw, queue retries
inbound: Accept/Reject
  └─ InboxService::handleFollowResponse
      ├─ verify signer = the followed actor
      ├─ FollowingRepository::findByActivityId  exact Follow id
      └─ FollowingRepository::updateState       pending → accepted/rejected
```

A Follow is queued rather than sent in the request: the API persists `pending`
and returns, and the durable worker retries an unreachable peer with the same
activity. The worker checks the row again before a Follow delivery so an
Unfollow that removed it turns the stale job into a no-op. Accept/Reject only
apply to a pending row through a conditional update; duplicates, late
responses after Unfollow and competing responses therefore cannot resurrect or
flip an edge. The public following collection and home timeline read accepted
rows only.

## Serving an actor

```
GET /@{handle}
  └─ ActorHandler
      └─ ActorDocumentService   ids from ActivityFactory, key from RsaKeyPair
GET /@{handle}/followers[?page=&limit=]
  └─ FollowersCollectionHandler
      └─ ActorDocumentService::followers → FollowerRepository::actorIdsPage
GET /@{handle}/following[?page=&limit=]
  └─ FollowingCollectionHandler
      └─ ActorDocumentService::following
          ├─ FollowingRepository::actorIdsPage     remote outgoing edges
          └─ LocalRelationshipService::localFollowingActorIds
              └─ FollowerRepository local edges (is_local = 1)
GET /@{handle}/outbox[?page=&limit=]
  └─ OutboxHandler
      └─ ActorOutboxService → PostRepository::authorPostsPage
GET /.well-known/webfinger
  └─ WebFingerHandler
      └─ WebFingerService → ActivityFactory::actorId
```

All five are disabled (503) unless the host provides a signing key and a
`LocalActorDirectory`; an unknown handle or foreign WebFinger host answers 404
without echoing it. The document's key id is exactly the id the inbox
resolves, its `outbox` URL is exactly the collection id, its `following` URL
is exactly the following collection id, and the WebFinger `self` href is
exactly the document URL, which tests walk end to end.

The three collections use one paging shape. Without `page` the root is an
`OrderedCollection` with `totalItems` and `first`; with `page=1..n` it is an
`OrderedCollectionPage` with `partOf`, its `orderedItems`, and `next`/`prev`
where they exist. Page numbers are 1-based, the default page size is 20, the
maximum is 40, and generated links carry a non-default limit.

## Data invariants

- **UTC, second precision.** `Support\Time` is the only formatter. Stored
  timestamps are fixed-width RFC 3339 strings, which makes lexicographic order
  chronological on SQLite, PostgreSQL and MySQL, and makes a round trip equal
  the value that was written.
- **Stable ids.** A post id never changes; the public URL and the ActivityPub
  object id are derived from it.
- **Soft deletion.** Deleting sets `deleted_at`; every read filters it. The row
  survives so a `Delete` can still be delivered and a later import can see it.
  Remote posts use the same rule.
- **Remote idempotence.** `social_remote_post.activity_id` is the primary key,
  so one signed activity can create at most one row. `object_id` is not unique:
  two actors may boost the same object. `social_attachment.source_url` is
  unique for imported media, so replaying a URL reuses the local row; the
  nullable column keeps local uploads unaffected.
- **Untrusted remote bytes.** Remote media only reaches `MediaService::upload`
  after the guard checked every hop, every resolved address and the bounded
  body. The declared ActivityPub type is checked against the same sniffed type
  as a local upload; a mismatch writes nothing.
- **Private blocks.** `social_block` is unique by (local user, actor) and is
  applied only to that user's home query. A block never deletes a shared remote
  row and never changes another account's follow graph. The local write stays
  committed even when the outbound `Block`/`Undo(Block)` cannot be queued.
- **Inbound blocks.** `social_inbound_block` stores the active remote actor
  block by local account and the owning Block activity URI. The inbox verifies
  the signer and local target; Undo must match that actor, target and activity
  URI. This removes both follow edges and rejects new follows and reactions
  from that actor for the addressed account without hiding content from other
  local accounts.
- **Private mutes.** `social_mute` is unique by (local user, actor) and is
  applied only to that user's home query and notification reads. A mute never
  deletes a shared remote row or changes another account's graph. An optional
  `expires_at` is evaluated on read; an expired row is ignored without a
  cleanup job.
- **Local direct posts and replies.** A direct post has an ordered recipient
  list (`social_post_recipient`) of known local ids; it is read by its author
  and recipients and is never delivered to followers or remote inboxes. A
  reply stores `in_reply_to_id` and may not be more public than its parent; a
  direct reply inherits the parent participants. Both are local conversation
  features, not a second status model.
- **Schema next to the repository or adapter.** `PostSchema` defines the post,
  post-attachment and post-recipient tables once; `PollSchema`, `FavouriteSchema`,
  `BookmarkSchema`, `MuteSchema`, `BoostSchema`, `NotificationSchema`,
  `AttachmentSchema`, `RemotePostSchema`, `BlockSchema`,
  `InboundBlockSchema`, `AtprotoPublicationSchema`, `AtprotoInboundSchema`, `JobSchema`,
  `AccountDeletionSchema` and `ActivityLogSchema` do the same for favourites,
  bookmarks, notifications, media metadata, remote content, per-user blocks,
  AT Protocol publications and inbound sync, the durable queue, account
  deletion state and the replay log. The standalone runs those statements; the Nextcloud host creates
  the same columns through its schema API. A dump can therefore move between
  the two.
- **Media metadata and bytes are separate.** A row points at one original and
  one thumbnail key. The service writes both blobs before the row and cleans
  them up if the row fails; the original bytes are never rewritten by the
  thumbnail step. Unreferenced rows and blobs are removed by the retention
  job, not treated as a read-time fallback.

## Retention cleanup

The `cleanup` job is a worker operation over the existing repositories, not a
route and not a second data model. `CleanupOptions` validates the payload,
`CleanupService` runs one bounded pass per kind and `CleanupReport` returns the
matched/deleted/remaining counts. The service checks both local and remote
post links before deleting media, requires `read_at` for notifications and
uses `fetched_at` for the thread cache. The worker completes invalid payloads
with their stable reason and lets database/blob failures retry. A host schedules
the job; the core does not start a timer. See
[retention cleanup](guides/retention-cleanup.md).

## Ports

| Port | Methods | In-memory / test | Production |
| --- | --- | --- | --- |
| `Clock` | `now()` | `FrozenClock` | `SystemClock` |
| `Config` | get/set/delete/has/all, typed getters | `ArrayConfig` | YAML + env + DB |
| `BlobStore` | put/read/exists/delete/size/list | `InMemoryBlobStore` | `LocalBlobStore`, `S3BlobStore` over a host-injected client |
| `ImageProcessor` | `thumbnail()` | `GdImageProcessor` (local) | host replacement such as ImageMagick |
| `Db\Connection` | execute/fetch/transaction/driver | — | `PdoConnection` |
| `Http\HttpClient` | `request()` | `FakeHttpClient` (tests) | `CurlHttpClient` |
| `Http\BoundedHttpClient` | `requestBounded()` body cap and address pinning | `FakeHttpClient`, `LocalHttpClient` | `CurlHttpClient` |
| `Network\HostResolver` | `resolve()` | test host map | `DnsHostResolver`; used by delivery, actor/inbox discovery and remote media |
| `Jobs\JobQueue` | push/reserve/complete/fail, counts | `InMemoryJobQueue` | `PdoJobQueue` |
| `ActivityLog` | claim/release | `InMemoryActivityLog` | `PdoActivityLog` |

AT Protocol has domain-level host ports instead of new platform methods:
`AtprotoAccountResolver` returns a linked account, `AtprotoPublisher` writes
one record, `AtprotoDeleter` removes it again, `AtprotoSessionStore` holds the
host-owned OAuth session and `AtprotoEventSource` reads bounded inbound event
pages. `AtprotoSyncService` keeps the cursor, tombstones, account revocation,
moderation and cached feed in the core; it never opens the transport itself.
`XrpcAtprotoPublisher` is the default adapter for
both record transports over `HttpClient`; fakes cover the network in tests.
`AtprotoFacets` and `AtprotoReplyBuilder` turn text, mentions and a parent URI
into the record's `facets` and `reply` objects through `AtprotoIdentityResolver`
and `AtprotoRecordResolver`, over the same client. `AtprotoEmbed` uploads images
or one video through `AtprotoBlobUploader` (`XrpcAtprotoBlobUploader` calls
`com.atproto.repo.uploadBlob`) and builds the `app.bsky.embed.images` or
`app.bsky.embed.video` object; uploads and record writes share
`AtprotoPdsRequest` for bearer/DPoP auth and the nonce retry.
Account linking UI/callback, credential storage and PDS selection remain
host-owned, so remote delete can only act on an account the host resolves. The
protocol side of linking is local: `AtprotoOAuthMetadataResolver` fetches and
validates the PDS protected-resource and authorization-server metadata, and
`XrpcAtprotoOAuthClient` performs PAR with PKCE S256 and `dpop_jkt`, the
authorization-code exchange with issuer/DID checks, and refresh-token
revocation. `DpopKeyThumbprint` is an optional proof-provider capability (`dpop_jkt`), as
is `DpopResourceProofProvider` for authenticated PDS requests; the ES256
adapter implements both.

OAuth session refresh is a protocol operation, not a route:

```
AtprotoSessionService::current(localUserId)
  └─ AtprotoSessionStore::find
      └─ AtprotoSessionRefresher::refresh when inside the 60-second leeway
          └─ XrpcAtprotoSessionRefresher
              ├─ DpopProofProvider    fresh ES256 proof, optional nonce
              ├─ HttpClient           form-encoded POST to tokenEndpoint
              └─ AtprotoOAuthSession  validate rotated tokens and sub
          └─ AtprotoSessionStore::save
```

The store is a host port because tokens are credentials; the core has no
session table. `InMemoryAtprotoSessionStore` is the test/tool adapter. The
refresher retries exactly one `use_dpop_nonce` challenge and never logs a token
or response body. `XrpcAtprotoPublisher` sends a DPoP resource request when the
host supplies a `DpopResourceProofProvider` (`Es256DpopProofProvider`
implements it, including the `ath` binding) and falls back to the bearer token
otherwise. Account-linking UI/callback, the flow store, credential storage and
PDS selection stay host-owned.

Linking has the same protocol/service split, with no route and no core flow
table:

```
Host (browser redirect, flow store)
  └─ AtprotoOAuthMetadataResolver::resolve(pdsUrl)
      └─ XrpcAtprotoOAuthClient::begin(server, did, pdsUrl, loginHint)
          └─ PAR + PKCE + dpop_jkt ──> authorizationUrl + state/verifier/nonce
  └─ callback ?code&state&iss
      └─ XrpcAtprotoOAuthClient::complete(request, code, iss)
          ├─ checks iss and sub
          └─ AtprotoOAuthSession ──> AtprotoSessionStore::save
      └─ XrpcAtprotoOAuthClient::revoke(server, session)
```

The host must persist the returned request by state between the two browser
requests, compare the callback state, and keep the verifier out of the browser.
The core validates metadata and token responses but does not create a login
session, a linked-account row or a credential store.

Adding a port is a breaking change for both hosts. Add one only when a host
genuinely owns the capability.

## Publishing to AT Protocol

The write path reuses one transport for records and blobs, and one OAuth
session for the account:

```mermaid
sequenceDiagram
    participant Job as atproto.publish job
    participant S as AtprotoPublishService
    participant E as AtprotoEmbed
    participant R as AtprotoPdsRequest
    participant P as PDS
    Job->>S: publish(user, post, media)
    S->>S: validate text, facets, reply ref
    S->>E: build(media, account)
    loop each image / the video
        E->>R: uploadBlob(bytes, Content-Type)
        R->>P: DPoP proof + ath
        P-->>R: 400 use_dpop_nonce
        R->>P: retry once with nonce
        P-->>R: blob ref {cid, mimeType, size}
    end
    E-->>S: app.bsky.embed.images | #video
    S->>R: putRecord(collection, rkey, record)
    R->>P: DPoP proof + ath
    P-->>R: uri + cid
    S->>S: store publication row
```

A profile write uses the same path with collection `app.bsky.actor.profile` and
record key `self`; likes and reposts use `app.bsky.feed.like`/`#.repost` with a
`strongRef` whose CID is read back with `getRecord`. Reads go the other way:
`XrpcAtprotoTimelineReader` calls `app.bsky.feed.getTimeline` with the account's
token and returns `AtprotoTimelineItem` values; the host decides what to render.
A refused read is an `AtprotoTimelineException`, never an empty page.

## The server the hosts build

```mermaid
flowchart TB
    subgraph Edge
        PX[Reverse proxy\nTLS · rate limit]
    end
    subgraph Web process
        IDX[public/index.php] --> K[Core Kernel]
        K --> SV[Services]
        IDX --> AU[Host auth\nsessions · CSRF · scopes]
    end
    subgraph Worker
        WK[bin/worker.php] --> JW[JobWorker::runOnce]
    end
    SV --> DB[(SQL\ncore schemas)]
    SV --> BL[(BlobStore)]
    SV --> QU[(social_job)]
    JW --> QU
    JW --> DB
    SV --> HX[HttpClient + DNS guard]
    HX --> PEER[Fediverse]
    HX --> PDS[PDS / AppView]
    AU --> DB
    PX --> IDX
```

Both processes boot the same `Application::forHost()`; the web process serves
the manifest, the worker drains the queue. Accounts, sessions, roles and the AT
Protocol credential store live in the host. The full build order, configuration
and acceptance checks are in the
[server blueprint](guides/server-architecture.md).

## What is not here yet

| Missing | Where it will attach |
| --- | --- |
| accounts, sessions, roles, password reset and administrator rights | host-owned by [ADR 0006](adr/0006-host-owned-accounts.md); the core accepts an authenticated `Request::$userId` and host-resolved scopes, and stores no user table, credentials, sessions or role model |
| AT Protocol account-linking UI/callback, credential store, PDS selection, relay/Jetstream transport and CAR/MST | host/app; the core owns publishing, media, likes/reposts, profile, an AppView timeline read port, the inbound importer with cursors/tombstones, OAuth session refresh and the authorization-code/PAR/revocation client in `Protocol\Atproto` and `Domain\Atproto` |
| Full Mastodon server API (OAuth/token issuance, public remote timelines, global remote search, remaining remote actions, remote relationship/admin APIs and WebSocket transport) | host/integration work over the local compatibility subset; the standalone host provides a separate SSE transport for six documented channels; the locally implementable remainder (hashtags, filters, followed tags, scheduled posts, follow requests and account management) is listed as Later in the [roadmap](roadmap.md); see [Mastodon-compatible API](guides/mastodon-api.md) |
| admin settings | host pages and host role checks; the core keeps the settings *rules* and never sees an administrator flag ([ADR 0006](adr/0006-host-owned-accounts.md)) |
| migrations runner | the standalone host, executing `*Schema` statements; Nextcloud uses its own schema API |
| Host UI bridges and mount pages | Each host implements `HostBridge`, imports `@alohasocial/ui` and mounts the shared read/write screens; the package under `ui/` is extracted, the bridges and mount pages are host work (M5) |
| Host route parity test | each host compares its registered routes with `bin/export-routes`; required before a cutover (M3) |
| Nextcloud adapter | in `AlohaSocial/social`, implementing `src/Platform`; the concrete mapping is in [the Nextcloud guide](guides/nextcloud-host.md) |
| Nextcloud data import | the `social` host, following the [migration guide](guides/migration-from-nextcloud.md) |
| object-storage adapter | host choice behind `BlobStore`; Core ships `S3BlobStore`, while each host supplies and configures its S3 client |

## Testing strategy

- **Unit** for value objects, formatting and validation.
- **Contract tests** — one abstract case run against every implementation of a
  port (`BlobStoreTestCase`, `PostRepositoryTestCase` (also covers the
  optional `PostSearchRepository`), `AttachmentRepositoryTestCase`,
  `FollowerRepositoryTestCase`, `FollowingRepositoryTestCase`,
  `RemotePostRepositoryTestCase`, `RemoteThreadRepositoryTestCase`,
  `BlockRepositoryTestCase`, `HomeTimelineRepositoryTestCase`,
  `NotificationRepositoryTestCase`, `BoostRepositoryTestCase`, `PollVoteRepositoryTestCase`,
  `AtprotoPublicationRepositoryTestCase`,
  `AtprotoSessionStoreTestCase`,
  `JobQueueTestCase`, `ActivityLogTestCase`). A new adapter is only done when
  it passes the shared case. The PDO queue and log cases also use a real SQLite
  file and a fresh connection, so a restart is part of the contract.
- **Protocol vectors** — a signature is verified by the same code that produced
  it *and* rejected for a changed body, a changed header, a stale date, an
  unsigned digest and a foreign key.
- **End to end** — `Application::inMemory()` is a real object graph; the test
  writes a post over HTTP, drains the queue, and verifies the signature on the
  request that left. AT Protocol publishing follows the same pattern: a real
  post and job, a fake XRPC adapter, and the resulting publication row. The
  delete path starts at the real post-delete route, queues `atproto.delete`,
  sends `deleteRecord`, removes the row and retries after a PDS failure. OAuth
  refresh is tested at the protocol boundary with a real ES256 DPoP proof and a
  fake HTTP token endpoint, plus a service test that rotates only an expiring
  session. The authorization-code client is tested against fake metadata and
  token endpoints for PAR, PKCE, `dpop_jkt`, nonce retries, issuer/DID checks
  and revocation. The UI package has contract/component tests over a network-free
  `FakeHostBridge`, and its route constants are checked against
  `bin/export-routes` from the same test run. `InboundTimelineTest` delivers a signed Create, Announce
  and Delete through the real inbox and reads the result through the
  authenticated home timeline. `ApplicationTest` proves that two followers on
  one server sharing an advertised inbox produce one signed job to the shared
  route, and `InboxTest` delivers a signed Follow to `/inbox/shared` and reads
  the stored edge back. `RemoteOutboxBackfillTest` exercises paging,
  deduplication and scope limits without a network; `RemoteMediaTest` also
  stores a historical post through the backfill, repairs its media after a
  disabled period, repeats the URL without duplicates and proves that a bad or
  blocked historical image leaves the post available. `ApplicationHostTest`
  repeats the Create-to-home path through `forHost()` with SQL repositories,
  `PdoJobQueue` and `PdoActivityLog`. `MediaTest` uploads a PNG through the
  real route into a temporary `LocalBlobStore`, fetches the original and
  thumbnail, attaches it to a post and reads it back through a post and both
  timelines; it also proves wrong, corrupt and oversized uploads write no blob
  and no post. `RemoteMediaTest` delivers a signed Create containing attachments
  through the real inbox while a local HTTP server answers the guarded fetch;
  it covers redirects, SSRF targets, size, corrupt bytes, a false type, a
  timeout, duplicate URLs and historical backfill media. `RemoteThreadTest`
  requests a real local thread fixture through the authenticated route and
  covers ordered ancestors, direct replies, persistence, repeat idempotence,
  depth/reply limits, auth, unfollowed/deleted/blocked targets, disabled
  fetching, an invalid target, a blocked ancestor, an SSRF ancestor and
  oversized/slow targets. `CurlHttpClientTest` covers the production client's
  body cap and address pinning against the same fixture server.
  `MastodonApiTest` drives the optional compatibility routes through the same
  kernel, including JSON/form writes, poll creation (options, both expiry
  forms, expiry flip, validation with no partial rows, idempotent retry),
  poll read/voting (viewer state, multiple choices, idempotent retry,
  changed-vote rejection, expiry, private visibility, auth/scope/disabled),
  reblog/unreblog and their counts/flags/wrapper, reply context and counts,
  mention/reblog notifications, media upload/update/delete, local
  follow/unfollow and relationship reads, local search, scopes,
  disabled-before-auth, cursor/offset pagination, idempotency and media
  projection; `ApplicationHostTest` repeats the
  idempotent write, poll persistence and a SQL search over SQL repositories.
  `MastodonCompatibilityTest` covers the prefix, scope and route metadata;
  `PollVoteRepositoryTestCase` covers the in-memory and SQL vote stores and
  their atomic poll/option counters.
  `FollowerRepositoryTestCase` covers the local edge and its exclusion from
  delivery; the post contract now also covers poll round-tripping, soft-delete
  retention and `PostSearchRepository` visibility, author filtering and offset
  paging.
