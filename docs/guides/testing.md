# Testing

```sh
composer test
php vendor/bin/phpunit tests/Http
php vendor/bin/phpunit --filter HttpSignatureTest
```

`phpunit.xml` fails on warnings, risky tests and unexpected output, so a test
that prints or skips is a failure.

## Layout

| Directory | What lives there |
| --- | --- |
| `tests/Platform` | clock, config, PDO connection, blob stores and image processing |
| `tests/Domain` | post, poll, poll-vote, favourite, bookmark, boost, account-list, attachment, follower, followed-actor, remote-post, remote-thread and block entities, local/remote/thread/block/timeline/attachment/favourite/bookmark/account-list/poll-vote repository contracts (including poll round-tripping, viewer-scoped votes and counters, local follower edges, their delivery exclusion, attachment-link and alt-text update semantics, private list ownership and membership) and the activity-log contract |
| `tests/Service` | post, boost, timeline, follower and account-list rules |
| `tests/Protocol` | ActivityStreams documents, RSA keys, signatures |
| `tests/Security` | the secret box |
| `tests/Jobs` | queue contract, PDO persistence/retry, dead letters and the worker |
| `tests/Http` | request, response, router, kernel |
| `tests/Contract` | the route manifest and the documentation consistency check |
| `tests/Contract/DocumentationTest.php` | the route reference lists every manifest route exactly once, the advertised route counts in the reference, roadmap and README match the manifest, and every `*Schema` class appears in the database guide |
| `tests/Recommendation/RecommendationServiceTest.php` | deterministic ranking and reasons, interests, freshness, languages, private/own/sensitive/blocked/muted exclusion, snapshot cursors, expiry, malformed cursors, hide feedback, consent-gated signals and owner-scoped export/reset |
| `tests/Recommendation/PdoRecommendationRepositoryTest.php` | preference round trip and update, per-owner feedback upsert and newest-first signals, plus reset isolation on SQLite |
| `tests/Api/RecommendationsTest.php` | the seven recommendation routes: feed, preferences, feedback, signal consent 403, export, reset, 401, invalid cursor 400 and the disabled 503 gate |
| `tests/Domain/StoryRepositoryTestCase.php` | the shared story-repository contract: insert/find, active and expired queries, view uniqueness, reaction upsert/removal, bounded newest-first replies and owner-scoped tombstones, run against the in-memory and SQL adapters |
| `tests/Service/StoryServiceTest.php` | owner/follower access, private receipts, media authorization, expiry and local-media cleanup, disabled 503, Add/Delete federation shape, remote follow gating and public-audience rejection, Delete-before-Add tombstoning, and the checked-in Pixelfed Add/Delete fixtures in `tests/Fixtures/` |
| `tests/Service/PinServiceTest.php` | own-public-only pins, idempotent add/remove, the five-pin bound and pin cleanup on archive/delete |
| `tests/Service/MediaCollectionServiceTest.php` | owner-scoped collections, image/video eligibility, anonymous/follower/owner visibility, per-item `getVisible` filtering, duplicate item ids and delete-without-post-loss |
| `tests/Domain/PostPinRepositoryTestCase.php` | the shared pin contract (owner scoping, explicit order, duplicate post/position refusal and idempotent removal) against the in-memory and SQL adapters |
| `tests/Domain/MediaCollectionRepositoryTestCase.php` | the shared collection contract (newest-first listing, update, ordered unique items, pagination and item removal with the collection) against the in-memory and SQL adapters |
| `tests/Api/PinsAndCollectionsApiTest.php` | archive/unarchive/archived-list visibility, the detail URL, search and actor outbox after archiving, owned pins and the derived Mastodon `pinned`/`featured` projection, plus collection API ownership and item lifecycle |
| `tests/Domain/HomeTimelineRepositoryTestCase.php` | the shared combined-timeline contract for own posts, local boosts, remote posts, archived posts, cursor boundaries, visibility, blocks and mutes across the in-memory and SQL readers |
| `tests/Recommendation/PdoRecommendationCandidateSourceTest.php` | public-only candidate selection, deleted/unlisted rejection, archived-post exclusion and ingest-proven remote language metadata in the SQL recommendation source |
| `tests/Recommendation/RecommendationEvaluationTest.php` | offline evaluation against `tests/Fixtures/recommendations/corpus.php`: relevance@10, language coverage, author/domain/protocol/topic diversity floors, the pinned reference order and the bounded candidate/page resource budget |
| `tests/Api/StoryApiTest.php` | the authenticated story routes end to end: feed, show, view receipt, owner-only viewers, reactions, replies, delete, anonymous 401, foreign-reader 404 and the disabled 503 gate |
| `tests/Protocol/ActivityPub/StoryActivityTest.php` | `Add`/`Story` addressing and `endTime`, the attachment media type and the `Delete` tombstone object id |
| `tests/ApplicationTest.php` | end to end through the in-memory assembly, including one batched signed job for two followers sharing an inbox and the individual-inbox fallback |
| `tests/Api/TwoApplicationFederationTest.php` | two complete in-memory applications federating in both directions: the only seam is an `HttpClient` that routes signed POSTs into the peer's real inbox route, so signature verification, inbox processing, outbound signing and the durable queue are all production code. Covers Follow/Accept, Create, Like, a dead-lettered Undo revived through `POST /api/v1/federation/deliveries/{id}/retry` (same job id, same activity id) and the 404/409 answers of that route. The socket-level real-peer harness (a live Mastodon/Pixelfed instance) stays host-side |
| `tests/Api/ApiContractFixtureTest.php` + `tests/Fixtures/api-contract/` | differential API contract fixtures: recorded request/response exchanges for the essential `/api/v1` capabilities (posts, accounts, timelines, interactions, notifications, search, scheduled posts, collections, lists/markers, conversations, account data, remote posts) so hosts can diff behaviour. Runtime-generated identifiers are normalized to `{{capture}}`/`«gen-N»` placeholders; regenerate after an intentional contract change with `ALOHASOCIAL_CONTRACT_UPDATE=1 vendor/bin/phpunit --filter ApiContractFixtureTest` |
| `tests/Service/Cleanup/CleanupServiceTest.php` | dry run and real run, linked local/remote media, fresh and unread rows, per-kind limits, idempotence, a missing blob store and a terminal invalid payload; `CleanupOptionsTest` covers defaults and every payload reason; `tests/ApplicationHostTest.php` runs the job through the SQL assembly |
| `tests/Api/InboxTest.php` | signed follow/undo and refusal paths, including a signed Follow to `/inbox/shared`, the stored shared inbox and the remote-follow notification read back through the Mastodon route |
| `tests/Api/InboundTimelineTest.php` | signed inbox request → persistence → authenticated home timeline, including delete, boost, duplicate, unfollowed, policy-blocked and per-user-blocked actors |
| `tests/Api/BlockApiTest.php` | authenticated per-user block create, list, idempotence, ownership and removal |
| `tests/Api/BoostTest.php` | authenticated boost/unboost through the core routes, idempotent repeats, storage counts, auth, missing ids and refusal of a followers-only post |
| `tests/Domain/PollVoteTest.php` | Poll vote value-object validation: empty/duplicate/out-of-range positions, canonical order and timestamp precision. |
| `tests/Api/MediaTest.php` | multipart upload into a temporary local store, original/thumbnail fetch, post and timeline presentation, and no-write rejection of wrong, corrupt and oversized files |
| `tests/Api/RemoteMediaTest.php` | signed inbound Create → guarded fetch from a local HTTP server → local original/thumbnail → home timeline, plus SSRF, redirect, oversized, corrupt, false type, 404, timeout, duplicate URL and attachment-limit cases; outbox backfill of a historical post, repair of an existing post after disabled media, idempotent repeats, SSRF/corrupt backfill entries and preservation of existing links when one candidate disappears |
| `tests/Api/RemoteThreadTest.php` | authenticated thread request → guarded target/parent/reply fetch from a local HTTP server → cache → JSON; ordered ancestors, direct replies, depth/reply limits, idempotent repeats, auth, missing/unfollowed/deleted/blocked targets, disabled fetching, invalid target, blocked ancestor, SSRF ancestor and oversized/slow targets |
| `tests/Api/AtprotoPublishTest.php` | post creation → queued AT Protocol job → fake XRPC `putRecord` → publication row → JSON; explicit route, repeat idempotency, unsupported/disabled/auth/missing-account and PDS-failure paths; publication-state read before/after publish, author-only 404, anonymous 401 and an unknown post; post delete → `deleteRecord` → row removal, retry after failure and no-publication/no-duplicate cases |
| `tests/Domain/InMemoryAtprotoInboundRepositoryTest.php`, `tests/Domain/PdoAtprotoInboundRepositoryTest.php` | the `AtprotoInboundRepositoryTestCase` contract: checkpoint/cursor/stale round trips, live records and tombstones, retained labels with negation/expiry/subject, newest-first tuple cursors, account purge, handle lookup and source isolation on both adapters, plus the `labels_json` upgrade on a pre-existing record table |
| `tests/Service/AtprotoSyncServiceTest.php` | account and post events, reply/image projection, duplicate and out-of-order idempotency, sequence gaps, delete-before-create, takedown purge and blocked later records, handle rebinding refusal, labeler/author moderation, unsafe external cards, stale cached feed after source failure, retention-bounded backfill, feed pagination and cursor validation, CID conflicts and source mismatch, label retention on stored records and per-viewer hide/warn/ignore verdicts with fail-closed reads |
| `tests/Service/AtprotoSyncTransactionTest.php` | a failed checkpoint write rolls the page's records back in the same PDO transaction |
| `tests/Domain/AtprotoOAuthSessionTest.php` | DID, token endpoint, client id, rotating tokens, mandatory `atproto` scope and the refresh leeway |
| `tests/Domain/InMemoryAtprotoSessionStoreTest.php` | the `AtprotoSessionStoreTestCase` contract: round trip, replacement, per-user isolation and empty lookup |
| `tests/Protocol/XrpcAtprotoSessionRefresherTest.php` | exact form-encoded token request, refresh-token rotation, DPoP nonce retry, terminal `invalid_grant`, retryable server/transport failures, missing nonce, wrong `sub`/scope and malformed responses |
| `tests/Protocol/AtprotoFacetsTest.php` | byte offsets with umlauts and emoji, tag/mention/link boundaries, trailing punctuation, overlap suppression, handle resolution success and refusal, a mention without a resolver and facet ordering |
| `tests/Protocol/AtprotoReplyBuilderTest.php` | parent as root, inherited root without a second fetch, CID lookup for a root without one, unreadable parent, unreadable root and a non-`at://` inherited root |
| `tests/Protocol/XrpcAtprotoIdentityResolverTest.php` | the exact `resolveHandle` GET, a resolved DID, unknown handle, transport failure, malformed DID and an invalid handle that is never sent |
| `tests/Protocol/XrpcAtprotoRecordResolverTest.php` | the exact `getRecord` GET with uri and cid, a missing record, a record without a CID, transport failure and a malformed body |
| `tests/Protocol/XrpcAtprotoBlobUploaderTest.php` | the exact `uploadBlob` POST with media Content-Type and raw body, the bearer and DPoP variants, local metadata fallback, a refused upload, transport failure and a success without a blob reference |
| `tests/Protocol/AtprotoProfileRecordTest.php` | the `self` profile record with only the given fields, the bounds and the image-only avatar rule |
| `tests/Service/AtprotoProfileServiceTest.php` | avatar upload then `putRecord`, the refused banner and oversized avatar without a request, the delete and the disabled switch |
| `tests/Protocol/XrpcAtprotoTimelineReaderTest.php` | the page with cursor and author, the limit clamp, an empty feed, a refused request and a page without a feed |
| `tests/Protocol/AtprotoInteractionRecordTest.php` | the `app.bsky.feed.like` and `#.repost` record shape with subject URI and CID, and the strong-reference validation |
| `tests/Service/AtprotoInteractionServiceTest.php` | like and repost over `putRecord` with the subject CID from `getRecord`, the undo deleting the same rkey and collection, the disabled switch, no account, no publication, an unreadable subject and a missing post |
| `tests/Protocol/AtprotoEmbedTest.php` | one to four images, a video, images-plus-video as a refusal, the missing/empty/long alt cases, unsupported type, oversized and empty files, a second video, incomplete aspect ratio and no media |
| `tests/Protocol/Es256DpopProofProviderTest.php` | verifiable ES256 JWS, `dpop+jwt` header, public JWK, `htu` normalization, nonce claim, fresh `jti`, the `ath`-bound resource proof, RSA-key and invalid-method rejection |
| `tests/Service/AtprotoSessionServiceTest.php` | a valid session is reused, an expiring session is refreshed and saved, an unknown user is null, a failed refresh keeps the old session and a changed DID is rejected |
| `tests/Domain/PollVoteRepositoryTestCase.php` | Shared poll-vote contract for the in-memory and PDO stores: viewer scoping, duplicate votes, multiple choices, atomic poll/option counters and missing polls/options. |
| `tests/Api/MastodonApiTest.php` | optional compatibility routes through the real kernel: instance metadata, contact/registration fields, local stats and advertised poll/media/status limits, public timeline, media upload (success/description/media-in-status/auth/scope/disabled/invalid/corrupt/oversized/no-orphan/idempotency), media update (JSON/form/multipart, absent/empty description, ownership, attached refusal, binary refusal) and delete (empty object, blob cleanup, attached refusal, foreign/missing ids, scopes/disabled), create (form/JSON), poll creation (options, `expires_in`/`expires_at`, expiry flip, validation with no partial status, idempotent retry, projection on read/timeline), poll read/voting (viewer state, multiple choices, idempotent retry, changed-vote rejection, expiry, private visibility, missing ids, auth/scope/disabled and SQL counters), read, favourite/unfavourite (counts, viewer flags, repeat idempotency, absent no-op, auth, scope, deleted status), reblog/unreblog (nested wrapper, counts, viewer flag, repeat/absent idempotency, notification and fetch by boost id), reply context/counts and mention notifications, local mutes (pair/upsert idempotency, notification flag, duration/expiry, relationship and `muted` projection, home-timeline and notification filtering, remote actor list projection, cursor, self/unknown/invalid settings, auth/scope/disabled), private lists (CRUD, trimming/defaults, ownership, membership idempotency, account and status cursors, list timeline visibility, replies policies, boosts, mutes and the exclusive home filter, auth/scope/disabled), local follow/unfollow and relationship reads (flags, repeat idempotency, self/unknown targets, home-timeline visibility, a local actor block hiding and restoring a followed account's local posts, scalar and `id[]`, deduplication, missing/empty input, 100-id limit, auth/scope/disabled), notifications (favourite/follow creation, repeat idempotency, survival after unfavourite, self suppression, type filters, pagination, remote actor projection, auth/scope/disabled, cursor ownership and a missing-table failure that leaves the primary favourite/follow intact while listing answers 503), notification dismiss/clear/unread_count (read-marker projection and hiding, repeated dismiss/clear idempotency, new events after clear, foreign/missing ids, count filters/cap, auth/scope/disabled and 503), local search (account/status matches, type filters, following filter, offset pages, private/deleted exclusion, invalid input, auth/scope/disabled and missing capabilities), account profiles and paged local follower/following lists (local/unknown/remote ids, local actor-URL mapping, remote target projection, cursor ownership, `max_id`/`since_id`/`min_id`, limits, `Link` and disabled feature), account statuses with viewer-scoped followers-only visibility, verify, delete and cursor pagination |
| `tests/Service/MastodonCompatibilityTest.php` | prefix validation and non-overlap, feature default, parent/granular scope matching and route auth/scope/rate-limit metadata, including media upload/update/delete, favourites, private bookmarks, local mutes, private lists, poll read/voting, local follow/relationship routes, account profile/follower/following routes, the four notification routes, reblog/unreblog/context and search |
| `tests/Service/MastodonSearchTest.php` | a direct service call without `PostSearchRepository` answers `503 search_not_configured` for statuses, while `type=hashtags` needs no optional ports |
| `tests/Domain/InMemoryFavouriteRepositoryTest.php`, `tests/Domain/PdoFavouriteRepositoryTest.php` | the shared `FavouriteRepositoryTestCase`: pair uniqueness, per-user removal, batch public counts and viewer flags |
| `tests/Domain/InMemoryBoostRepositoryTest.php`, `tests/Domain/PdoBoostRepositoryTest.php` | the shared `BoostRepositoryTestCase`: pair uniqueness, per-user removal, batch counts/flags, newest-first user timeline and cursor |
| `tests/Domain/InMemoryBookmarkRepositoryTest.php`, `tests/Domain/PdoBookmarkRepositoryTest.php` | the shared `BookmarkRepositoryTestCase`: pair uniqueness, per-user removal, batch flags and the newest-first private timeline with its `(created_at, post_id)` cursor |
| `tests/Domain/InMemoryMuteRepositoryTest.php`, `tests/Domain/PdoMuteRepositoryTest.php` | the shared `MuteRepositoryTestCase`: pair upsert, per-user removal, newest-first `(created_at, actor_id)` cursor, active-only reads, expiry hiding and notification actor filtering |
| `tests/Domain/InMemoryAccountListRepositoryTest.php`, `tests/Domain/PdoAccountListRepositoryTest.php` | the shared `AccountListRepositoryTestCase`: owner-scoped CRUD, newest-first lists, idempotent membership, deduplication, account ordering, removal, cascade on delete and exclusive-member aggregation |
| `tests/Service/AccountListServiceTest.php` | title trimming/length, replies-policy parsing, exclusive defaults, owner scoping, partial updates, membership validation, 100-id limit and empty-list timeline behaviour |
| `tests/Service/MuteServiceTest.php` | mute settings, duration and expiry boundaries, idempotent update/unmute, invalid duration/empty target refusal, scoped reads and cursor paging |
| `tests/Service/BoostServiceTest.php` | boost storage, reblog notifications, narrow-visibility refusal, one `Announce` job per follower, unboost `Undo(Announce)` and idempotent repeats |
| `tests/Domain/InMemoryNotificationRepositoryTest.php`, `tests/Domain/PdoNotificationRepositoryTest.php` | the shared `NotificationRepositoryTestCase`: insert/find projection, duplicate-id refusal, recipient scoping, newest-first ordering with the id tie-break, exclusive cursors, type filters before the limit, excluded-actor filters, scoped/idempotent read markers, hidden read rows, clear and filtered unread counts |
| `tests/Protocol/XrpcAtprotoPublisherTest.php` | exact `putRecord`/`deleteRecord` requests, bearer and DPoP authorization with `ath`, the single `use_dpop_nonce` retry and its limits, successful URI, 404-as-idempotent-delete, non-2xx status without leaking the body, transport failure and malformed success |
| `tests/Protocol/TidTest.php`, `tests/Protocol/AtprotoPostRecordTest.php` | deterministic valid TIDs, record shape, content-warning labels and AT Protocol text limits |
| `tests/Protocol/Repository/CidTest.php`, `DagCborTest.php`, `CarTest.php`, `MstTest.php`, `RepoCommitTest.php` | official CID/DAG-CBOR/CAR/MST/commit vectors, CID and block hash verification, canonical map ordering, MST prefix/layer/range checks, the reference multi-layer MST root and block set, duplicate/missing/cyclic blocks, malformed CAR framing and a signed commit verified with a fixed P-256 key |
| `tests/Integration/PdsHttpTest.php` | a real PHP HTTP server over SQLite: DID creation and resolution, record create/get/list/describe, signed commit and MST verification from the CAR, process restart with unchanged data, key rotation and proof that only the new signing key validates the next commit |
| `tests/Service/Federation/RemoteMediaFetcherTest.php` | guard reasons for private IPv4/IPv6, redirect revalidation, redirect budget, HTTP error, timeout, size limit and disabled switch |
| `tests/Platform/Http/CurlHttpClientTest.php` | production curl body cap and validated-address pinning against the local fixture server |
| `tests/Api/FollowPolicyTest.php` | a refused inbound Follow writes nothing and the same activity can be retried after the policy accepts it |
| `tests/Service/RemoteOutboxBackfillTest.php` | paging, deduplication, foreign/malformed entries, the item limit, blocked/unfollowed refusal before any fetch and cross-origin pagination; the application-level backfill→media path is covered by `RemoteMediaTest` |
| `tests/Service/InstanceInfoTest.php` | configurable instance metadata, language parsing, legacy email fallback, stale/missing capabilities and the optional local/SQL count projections |
| `tests/ApplicationHostTest.php` | `Application::forHost()` with SQL repositories, a signed inbox Create, the SQL home timeline, instance metadata plus SQL user/post/domain stats, an idempotent Mastodon status write, a SQL poll row/option round-trip and vote counters, graceful poll reads before the vote table exists, a SQL status search, a SQL favourite row, a SQL private bookmark row with its list/unbookmark round-trip, a SQL boost row, a SQL account list with membership/list-timeline/exclusive-home round-trip, a SQL reply count, a SQL notification row with dismiss/read-marker persistence and an AT Protocol remote delete over SQL |

## Contract tests

An abstract test case is the definition of a port. Two implementations, one
case:

```php
final class InMemoryPostRepositoryTest extends PostRepositoryTestCase { … }
final class PdoPostRepositoryTest extends PostRepositoryTestCase { … }
final class InMemoryAttachmentRepositoryTest extends AttachmentRepositoryTestCase { … }
final class PdoAttachmentRepositoryTest extends AttachmentRepositoryTestCase { … }
final class PdoJobQueueTest extends JobQueueTestCase { … }
final class PdoActivityLogTest extends ActivityLogTestCase { … }
final class InMemoryRemotePostRepositoryTest extends RemotePostRepositoryTestCase { … }
final class PdoRemotePostRepositoryTest extends RemotePostRepositoryTestCase { … }
final class InMemoryRemoteThreadRepositoryTest extends RemoteThreadRepositoryTestCase { … }
final class PdoRemoteThreadRepositoryTest extends RemoteThreadRepositoryTestCase { … }
final class InMemoryBlockRepositoryTest extends BlockRepositoryTestCase { … }
final class PdoBlockRepositoryTest extends BlockRepositoryTestCase { … }
final class InMemoryFavouriteRepositoryTest extends FavouriteRepositoryTestCase { … }
final class PdoFavouriteRepositoryTest extends FavouriteRepositoryTestCase { … }
final class InMemoryBookmarkRepositoryTest extends BookmarkRepositoryTestCase { … }
final class PdoBookmarkRepositoryTest extends BookmarkRepositoryTestCase { … }
final class InMemoryNotificationRepositoryTest extends NotificationRepositoryTestCase { … }
final class PdoNotificationRepositoryTest extends NotificationRepositoryTestCase { … }
final class InMemoryHomeTimelineRepositoryTest extends HomeTimelineRepositoryTestCase { … }
final class PdoHomeTimelineRepositoryTest extends HomeTimelineRepositoryTestCase { … }
final class InMemoryAtprotoPublicationRepositoryTest extends AtprotoPublicationRepositoryTestCase { … }
final class PdoAtprotoPublicationRepositoryTest extends AtprotoPublicationRepositoryTestCase { … }
final class InMemoryAtprotoSessionStoreTest extends AtprotoSessionStoreTestCase { … }
```

If a behaviour is not in the case, the two implementations may drift. Add the
expectation to the case, not to one subclass. `PostRepositoryTestCase` also
exercises poll round-tripping, soft-delete retention, the optional
`PostSearchRepository` and `PostCount` implementations; the
`RemotePostRepositoryTestCase` covers distinct live-host counting through
`RemoteDomainCount`. `InMemoryActorSearchTest` covers the directory's
`LocalActorSearch` implementation directly, and `InstanceInfoTest` covers the
metadata and optional count projection. The PDO queue and activity-log
tests also open a fresh SQLite connection to prove that a reservation, a retry
and a replay decision survive a restart; the in-memory versions cannot prove
that.

## Fakes and determinism

- `FrozenClock` — time moves only when the test says so; never `sleep()`.
- `RandomIdGenerator` — ids are random; assert shape, not value.
- `FakeHttpClient` — records requests and answers from a queue (default 202);
  also implements the bounded path.
- `LocalHttpClient` — maps the guarded test hostname to a real local HTTP
  fixture server for end-to-end tests; `RemoteMediaServer` starts that server
  and `remote-media-router.php` also serves the thread fixture objects.
- `FixedInboxResolver` — pretends the follow graph has entries.
- `RecordingJobHandler` / `FailingJobHandler` — worker tests without work.
- `SequenceIdGenerator` — deterministic ids when a test needs them.

Prefer a real object over a mock. Only ports with a remote side (`HttpClient`)
need a fake; everything else has an in-memory implementation.

## What to test

- Every new branch and every refusal: validation, 401/403/404, expired
  signature, changed body, replayed activity, actor mismatch, policy-blocked
  actor, per-user block filtering, inbound content from an unfollowed actor,
  disabled feature gates and insufficient token scopes.
- Every new port implementation against the existing contract case.
- A new endpoint end to end: request in, response out, side effect visible.

A bug fix starts with a failing test. If the test cannot fail, it is not a test.

## Running on several PHP versions

The suite runs on 8.3, 8.4 and 8.5; CI covers all three. Locally, a static PHP
build is enough:

```sh
"$HOME/.local/php-8.3.9/php" vendor/bin/phpunit
```

If OpenSSL cannot find a config in a static build, point it at the system one:

```sh
OPENSSL_CONF=/etc/ssl/openssl.cnf "$HOME/.local/php-8.3.9/php" vendor/bin/phpunit
```
