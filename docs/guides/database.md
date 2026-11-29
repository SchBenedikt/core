# Database

The core talks SQL through `Platform\Db\Connection`; it never touches PDO
directly. The standalone host constructs `PdoConnection` from its own PDO
handle, the Nextcloud host does the same with Nextcloud's.

## The port

| Method | Returns |
| --- | --- |
| `execute($sql, $params)` | affected rows |
| `fetchAll($sql, $params)` | list of associative rows |
| `fetchOne($sql, $params)` | one row or null |
| `fetchValue($sql, $params)` | first column of the first row or null |
| `transaction(callable)` | the callable's result (see also `TransactionRunner`) |
| `driver()` | `sqlite`, `mysql`, `pgsql`, … |

`TransactionRunner` is the narrow service-facing transaction port:

```php
interface TransactionRunner
{
    public function transaction(callable $work): mixed;
}
```

`PdoConnection` implements both `Connection` and `TransactionRunner`, so
`Application::forHost()` detects it automatically. A host with a non-PDO
adapter should implement `TransactionRunner` on that adapter (or pass a
dedicated implementation as `transactions:`); without one the post service
runs its writes directly, which is only appropriate for the in-memory
assembly. Nested calls join the outer transaction, and an exception at any
depth rolls the whole chain back.

Named parameters are written without a prefix in the array (`['id' => …]`) and
may be written with one in the SQL (`:id`); the connection adds the prefix when
binding. Booleans become 0/1, `DateTimeImmutable` becomes the canonical
timestamp, and anything else is refused.

## Schemas

Each table's definition lives next to its repository or adapter:

- `src/Domain/Post/PostSchema.php` → `social_post` (including the reversible `archived_at` marker), `social_post_attachment`, ordered `social_post_recipient`, normalized `social_post_hashtag` rows, normalized `social_post_link` rows (the link feed and trending links index, derived data rebuilt on write) and the `social_post_revision` history of edits
- `src/Domain/Post/PostPinSchema.php` → `social_post_pin` (at most five explicit one-based positions per owner, unique by owner and post)
- `src/Domain/Collection/MediaCollectionSchema.php` → `social_media_collection` and ordered `social_media_collection_item` (owner title, description, audience and per-collection post order)
- `src/Domain/Post/PollSchema.php` → `social_poll`, ordered `social_poll_option` and `social_poll_vote` (one row per voter and poll; sorted zero-based positions)
- `src/Domain/Post/FavouriteSchema.php` → `social_favourite` (per-user post favourites, keyed by user and post)
- `src/Domain/Filter/FilterSchema.php` → `social_filter` (one per-reader keyword rule with action, JSON contexts and keyword list; no shared row is ever rewritten by another reader)
- `src/Domain/Scheduling/ScheduledPostSchema.php` → `social_scheduled_post` (pending, publishing, published, cancelled and failed writes, with a reserved post id whose unique key makes retries idempotent)
- `src/Domain/Interaction/ReactionSchema.php` → `social_reaction` (inbound/outbound Like and EmojiReact state plus outbound remote Announce boosts, keyed by direction, subject, object, kind and emoji; unique key is the interaction identity)
- `src/Domain/Post/BookmarkSchema.php` → `social_bookmark` (private per-user bookmarks, keyed by user and post)
- `src/Domain/Federation/MuteSchema.php` → `social_mute` (private per-user mutes of local accounts or remote actor URLs, with a nullable expiry)
- `src/Domain/Federation/HiddenDomainSchema.php` → `social_domain_hide` (private per-user hides of whole remote domains, unique by user and domain)
- `src/Domain/Discovery/DismissedSuggestionSchema.php` → `social_suggestion_dismissal` (private per-reader dismissed account suggestions, unique by reader and target)
- `src/Domain/Timeline/AccountListSchema.php` → `social_account_list` and `social_account_list_member` (private lists and their local account membership)
- `src/Domain/Timeline/FollowedHashtagSchema.php` → `social_followed_hashtag` (private per-user followed tags)
- `src/Domain/Account/FeaturedTagSchema.php` → `social_featured_tag` (public per-account pinned profile hashtags, keyed by user and normalized tag)
- `src/Domain/Account/AccountNoteSchema.php` → `social_account_note` (private per-owner notes about another account, keyed by owner and target, never federated)
- `src/Domain/Account/AccountEndorsementSchema.php` → `social_account_endorsement` (public per-owner featured accounts with a stable endorsement id, unique by owner and target)
- `src/Domain/Post/BoostSchema.php` → `social_boost` (local reblogs, unique by user and post, with an Announce-compatible id)
- `src/Domain/Notification/NotificationSchema.php` → `social_notification` (local favourites, follows, mentions and reblogs, keyed by a deterministic event id, with a nullable `read_at` marker and nullable `status`, `conversation_id`, `policy_category` and `policy_action` audit columns)
- `src/Domain/Notification/NotificationPolicySchema.php` → `social_notification_policy` (one JSON category-action map and new-account threshold per recipient)
- `src/Domain/Notification/NotificationSenderSchema.php` → `social_notification_sender` (one held, allowed or dismissed sender decision per recipient and actor, with the remembered category)
- `src/Domain/Notification/ConversationMuteSchema.php` → `social_conversation_mute` (private thread-root notification mutes, unique by user and conversation root)
- `src/Domain/Conversation/ConversationMarkerSchema.php` → `social_conversation_marker` (private per-account direct-message read and dismiss watermarks, unique by user and thread root)
- `src/Domain/Timeline/FeedMarkerSchema.php` → `social_feed_marker` (private per-account read anchors for named feeds, unique by user and feed, advanced monotonically)
- `src/Domain/Timeline/FeedPreferenceSchema.php` → `social_feed_preference` (one row per reader with the persisted hide-replies/hide-boosts display choices and the `thread_sort` reply order; deleting the row restores defaults)
- `src/Domain/Preference/UserPreferenceSchema.php` → `social_user_preference` (one row per reader with the posting defaults — visibility, language, sensitive — and the reading controls: media choice (`NULL` follows the instance `reading.media_policy`), hide-AI and hide-counts; deleting the row restores defaults)
- `src/Domain/Search/SearchIndexSchema.php` → `social_search_index` (public local and cached remote accounts/posts with source, aliases, hashtags and cache timestamp)
- `src/Domain/Search/TrendSchema.php` → `social_search_trend` (one hashtag row per indexed record, unique by entry and hashtag, with a time index for bounded trend windows)
- `src/Domain/Media/AttachmentSchema.php` → `social_attachment` (including nullable `source_url` and its unique index, `media_kind`, `duration_seconds`, `animated`, the optional focal point `focus_x`/`focus_y`, the processing lifecycle columns `processing_state`/`processing_error`/`processing_attempts`, the derived caption columns `captions_key`/`caption_language` and the remote revalidation columns `source_etag`/`source_last_modified`/`source_fingerprint`; `upgradeStatements()` adds the earlier columns to an older installation and `upgradeRemoteSourceValidators()` adds the validator columns idempotently)
- `src/Domain/Media/MediaRenditionSchema.php` → `social_media_rendition` (one row per adaptive rung of a processed video: bounded media-playlist TEXT with the `{media}` placeholder, mime type, dimensions, bandwidth and byte size, indexed by attachment and ordinal; `upgrade()` creates the table and index on an older installation)
- `src/Domain/Emoji/EmojiSchema.php` → `social_emoji` (the host-owned instance catalog: shortcode, optional category, picker-visibility flag and the attachment id of the validated icon; `EmojiSchema::upgrade()` adds the table and its attachment index to an older installation)
- `src/Domain/Gif/GifSchema.php` → `social_gif` (the host-owned curated GIF catalog: slug, title, optional attribution/license credit and the attachment id of the validated picture; `GifSchema::upgrade()` adds the table and its attachment index to an older installation)
- `src/Domain/Federation/AccountMoveSchema.php` → `social_account_move` (stable Move event id, origin/target actor and inbox, direction/state, and JSON progress lists for idempotent batch resume)
- `src/Domain/Federation/FollowerSchema.php` → `social_follower` (including nullable `shared_inbox_url`, `is_local`, the `pending`/`accepted` follow state and the original Follow activity JSON kept for Accept/Reject)
- `src/Domain/Federation/FollowingSchema.php` → `social_following` (outgoing follow state `pending`/`accepted`/`rejected` and the exact Follow activity id used by Accept/Reject)
- `src/Domain/Story/StorySchema.php` → `social_story` (local and remote followers-only stories with a stable object id, one media reference and an indexed expiry), `social_story_view` (one receipt per story and viewer), `social_story_reaction` (private emoji reaction per story, user and emoji), `social_story_reply` (private reply text, never a post) and `social_story_tombstone` (a Delete that arrived before its Add)
- `src/Domain/Recommendation/RecommendationSchema.php` → `social_recommendation_preference` (one opt-in row per reader, with JSON interests/languages and an explicit behavioral-consent flag), `social_recommendation_feedback` (one more/less/hide verdict per reader and candidate) and `social_recommendation_signal` (append-only, owner-scoped explicit interactions, capped by the service). Snapshots are a 300-second cache and are not stored
- `src/Domain/Post/QuoteGrantSchema.php` → `social_quote_grant` (one FEP-044f grant per quoting object, with both object URLs, both actors and the revocable state)
- `src/Domain/Post/ReplyGrantSchema.php` → `social_reply_grant` (one reply authorization per remote reply, with the target and reply object URLs, the replier and the approving local author; a unique index keeps one grant per reply)
- `src/Domain/Federation/RemotePollSchema.php` → `social_remote_poll` (peer-owned Question options and counts as JSON) and `social_remote_poll_vote` (one optimistic local vote per viewer, with its queue state)
- `src/Domain/Federation/RemotePostSchema.php` → `social_remote_post` (including nullable `updated_at`, bounded `object_type`, optional `object_metadata` JSON and the `quoted_object_id`/`in_reply_to_id`/`media_urls`/`reply_policy` columns with their indexes) and `social_remote_post_attachment` (the ordered per-link rows, each carrying its own nullable `alt_text` so posts sharing one imported attachment keep separate descriptions); `RemotePostSchema::upgradeQuoteIndex()` adds the quote index and `RemotePostSchema::upgradeAttachmentAltText()` the per-link alt column to an older installation
- `src/Domain/Federation/RemoteEmojiSchema.php` → `social_remote_emoji` (per-activity Emoji tags with origin-scoped names, validated icon URL and the locally imported attachment id, so a shortcode collision across origins never cross-resolves)
- `src/Domain/Federation/PendingRemoteUpdateSchema.php` → `social_pending_remote_update` (bounded, expiring queue of `Update` activities whose post has not arrived yet)
- `src/Domain/Federation/RemoteObjectTombstoneSchema.php` → `social_remote_object_tombstone` (owner-scoped, bounded, expiring record of remote objects an actor deleted, so a late Create, Update, backfill or thread fetch cannot resurrect them)
- `src/Domain/Federation/PostDeliverySchema.php` → `social_post_delivery` (one row per queued post delivery, keyed by job id and advanced by the worker lifecycle observer, so the author's delivery view survives the queue deleting completed jobs; bounded by a seven-day retention window)
- `src/Domain/Federation/InteractionDeliverySchema.php` → `social_interaction_delivery` (one row per queued interaction delivery — Like/Announce/Undo and replies — keyed by job id with the subject, actor, object and activity ids plus inbox and host captured once at enqueue; the same lifecycle observer advances it through `waiting`/`sending`/`failing`/`delivered`/`abandoned`/`dropped`, so a policy-blocked send keeps its recorded reason; bounded by the same seven-day retention window)
- `src/Domain/Federation/PeerCapabilitySchema.php` → `social_peer_capability` (one NodeInfo `software.name` answer per remote host with its check time; bounded by a seven-day freshness window and a 256-row cap, oldest evicted first)
- `src/Domain/Federation/RemoteEngagementTotalsSchema.php` → `social_remote_engagement_totals` (one peer-reported like/share total row per remote object with its fetch time; bounded by a one-hour freshness window and a 2,048-row cap, oldest evicted first)
- `src/Domain/Federation/RemoteThreadSchema.php` → `social_remote_thread_post`
- `src/Domain/LinkCard/LinkCardSchema.php` → `social_link_card` (one preview per post revision and normalized first link: bounded title/description text and the imported preview image's attachment id; `LinkCardSchema::upgrade()` adds the table and its image index to an older installation)
- `src/Domain/Federation/BlockSchema.php` → `social_block`
- `src/Domain/Federation/InboundBlockSchema.php` → `social_inbound_block` (remote actor blocks per local account, with the owning Block activity URI)
- `src/Domain/Federation/RemoteBackfillCheckpointSchema.php` → `social_remote_backfill_checkpoint` (one durable row per remote actor for the queued outbox backfill: outbox URL, state, page cursor, batch limits, cumulative counters and the last failure reason)
- `src/Jobs/JobSchema.php` → `social_job` (including the optional `subject_type`/`subject_id` envelope used to cancel one account's queued work, the `last_error` text of the last failure, and the nullable `retried_at`/`retried_by` audit pair stamped when an operator revives a dead-lettered row)
- `src/Domain/Account/AccountDeletionSchema.php` → `social_account_deletion` (the durable `frozen`/`erasing`/`erased` tombstone, requested/completed timestamps, deletion report and lease)
- `src/Domain/Federation/ActivityLogSchema.php` → `social_activity_log`
- `src/Domain/Atproto/AtprotoPublicationSchema.php` → `social_atproto_publication`
- `src/Domain/Atproto/AtprotoInteractionSchema.php` → `social_atproto_interaction` (confirmed outbound likes and reposts, keyed by local account, ATProto DID, post and kind; stores the PDS record URI/key for idempotent retry and deletion)
- `src/Domain/Atproto/AtprotoFollowSchema.php` → `social_atproto_follow`
- `src/Domain/Atproto/AtprotoFeedSubscriptionSchema.php` → `social_atproto_feed_subscription` (saved `app.bsky.feed.generator` subscriptions, keyed by local user, linked account DID and generator AT URI, with the subscribe-time display snapshot and a pin flag)
- `src/Domain/Atproto/AtprotoInboundSchema.php` → `social_atproto_sync_checkpoint`, `social_atproto_remote_record` and `social_atproto_remote_account`
- `src/Domain/Atproto/AtprotoLabelerSchema.php` → `social_atproto_labeler_subscription` (per-viewer labeler subscriptions, keyed by local user, linked account DID and labeler DID) and `social_atproto_label_preference` (per-viewer hide/warn/ignore actions per label value, `*` wildcard included)
- `src/Domain/Atproto/AtprotoPendingEventSchema.php` → `social_atproto_pending_event` (the durable verification queue for destructive hints from unverified sources, keyed by source, kind and subject with an attempt counter)
- `src/Domain/Atproto/Pds/PdsSchema.php` → `social_pds_identity`, `social_pds_key`, `social_pds_record`, `social_pds_commit`, `social_pds_block`, `social_pds_blob`, `social_pds_event`, `social_pds_sequence` and `social_pds_plc_operation`. Private keys are stored only as sealed payloads; binary blocks and firehose CAR payloads are base64 text so the same schema runs on SQLite and relational databases. Blob bytes live in the host `BlobStore`, while the table carries only DID, CID, media type, size and creation time. A commit, its blocks, the affected records, the identity head and the firehose event are written in one transaction. `social_pds_sequence` makes the firehose `seq` global and gap-free. `PdsSchema::upgrade()` adds the blob and firehose tables to an older installation
- `src/Domain/Atproto/Pds/PdsMigrationSchema.php` → `social_pds_migration` (one row per AT Protocol account move-in/move-out attempt: direction, local user, DID, handle, peer PDS, state, resumable step, the JSON checkpoint, confirmation and error fields; `PdsMigrationSchema::upgrade()` adds the table and its indexes to an older installation)
- `src/Domain/Moderation/ReportSchema.php` → `social_report` (pending, reviewing, resolved and rejected reports, with the reporter, canonical target and bounded evidence JSON; the service reuses an open report per reporter and target)
- `src/Domain/Moderation/ModerationActionSchema.php` → `social_moderation_action` (auditable actor, post and domain actions with an optional reversal note; active rows are never deleted)
- `src/Domain/Moderation/HeldPostSchema.php` → `social_held_post` (the pending first-post draft, its JSON payload, hold reason and the published post id once approved)
- `src/Domain/Team/TeamSchema.php` → `social_team_account` (the shared team actor identity), `social_team_membership` (live role rows per team and user), `social_team_audit` (append-only member and delegation history) and `social_post_delegation` (the human author behind a post the team published)
- `src/Domain/Tagging/PhotoTagSchema.php` → `social_photo_tag` (whole-list photo tags per post and subject, keyed by post and subject, covering local users and remote actors alike)

`social_account_deletion` keeps one row per deletion request: `user_id`, the
`state` (`frozen`, `erasing` or `erased`), `requested_at`/`updated_at`/
`completed_at`, the JSON `deleted_counts`, `blobs_deleted`, JSON
`blob_failures`, `attempts` and a short `lease_until`. The row deliberately
survives the account rows and blobs: it is both the write gate and the
inspectable result. An existing `social_job` table adds nullable
`subject_type`/`subject_id` columns, the `last_error` text column, the
nullable `retried_at`/`retried_by` audit pair and the `social_job_subject`
index; old rows stay null and are treated as unattributable, which is why
they are listed in the export's `not_attributable` map. A fresh installation
also calls `InteractionDeliverySchema::create()` for
`social_interaction_delivery`; it is a new additive table with no backfill.

Both hosts create the same columns. The standalone runs the statements from its
migration step; the Nextcloud host maps them onto its schema API. A dump can
therefore move between the two databases. A fresh installation calls
`JobSchema::create()` and `AccountDeletionSchema::create()`. An existing one
calls `JobSchema::upgrade($connection)` and
`AccountDeletionSchema::upgrade($connection)` instead: the upgrade methods
inspect the catalogue, add only the missing subject columns/index and the
tombstone table/index, and can be rerun safely. `create()` is not an upgrade
path and must not be used on a table that already exists.

### Archived posts in SQL

`archived_at` is a local discovery marker, not a tombstone. Any query that
enumerates posts for a feed, search, profile, thread listing or outbox must add
`archived_at IS NULL`; a lookup by id deliberately does **not** filter it,
because the detail URL and the federated note id stay addressable. Deleted and
archived are independent: `deleted_at` still wins, and unarchiving only clears
`archived_at`.

The direct readers are `PdoPostRepository`, `PdoHomeTimelineRepository` and
`PdoRecommendationCandidateSource`; all three apply the predicate, and the
post-repository contract, home-timeline contract, recommendation-source test
and archive API test fail if a later query forgets it.

An existing `social_notification` table gains nullable `status`,
`conversation_id`, `policy_category` and `policy_action` columns plus the
`(recipient_id, status, created_at, id)` index. A null `status` is a legacy row
and is read as visible, so the migration needs no backfill; existing rows stay
in the list and unread count. The three new policy tables are additive and
contain no data that has to be derived from old notifications.

`social_post` stores an optional BCP 47 `language`; edit history retains the
language from each prior revision. Older rows keep a null language. `social_post`
also has nullable `in_reply_to_id` and an index on
`(in_reply_to_id, published_at)`. A direct post's local audience is stored in
`social_post_recipient` as ordered `(post_id, recipient_id, position)` rows;
both PDO reads (hydrating a post and the reader's own/direct home timeline)
use those rows, so the audience is not duplicated in a JSON column. Existing
hosts add the nullable column and create the recipient table before enabling
direct posts or replies; rows without a reply/audience need no backfill.

Adding a column means changing the schema class **and** both hosts' migration
paths in the same release. For `social_following`, add
`state VARCHAR(16) NOT NULL DEFAULT 'accepted'` and nullable
`follow_activity_id VARCHAR(512)` plus its unique index; old rows remain
accepted, and the write path inserts pending rows. There is no automatic
migration runner in the core:
it would need to know the host's migration mechanism, which is exactly the kind of host concern ports exist to keep out. Account moves need the new `social_account_move` table produced by
`AccountMoveSchema`; it is additive and has no backfill. Existing follower
tables need the
nullable `social_follower.shared_inbox_url VARCHAR(512)` column; rows with
`NULL` keep delivering to `inbox_url`, so no backfill is required. See
[shared inboxes](shared-inboxes.md). For the Mastodon-compatible local follow
routes, add `social_follower.is_local SMALLINT NOT NULL DEFAULT 0`; existing
rows stay remote (`0`) and need no backfill. Local edges are excluded from
`inboxesFor()`, and an unfollow removes the row. Locked accounts also need
`social_follower.state VARCHAR(16) NOT NULL DEFAULT 'accepted'` and nullable
`follow_activity JSON`; existing rows stay accepted, and a rejected request is
deleted rather than stored. Only accepted rows appear in follower pages,
inbox delivery and counts; `pending()` reads the unaccepted requests for the
owner. See [locked accounts and profile fields](host-integration.md#locked-accounts-and-profile-fields).

`social_job` is the durable queue used by `PdoJobQueue`; `social_activity_log`
is the replay guard used by `PdoActivityLog`. The queue reserves a row with a
conditional update in a transaction, and the activity log's primary key is the
claim. Both rely on the database, not on a process-local cache, so a restart or
a second worker does not lose a delivery or accept a replayed activity.
`complete()` and `deadLetter()` additionally require `reserved_at IS NOT NULL`: a
stale worker cannot delete a pending row or dead-letter a job it does not own.

A post write is one unit of work when a `TransactionRunner` is configured:
the `social_post` row, ordered attachment/hashtag/recipient rows, the poll and
its options, the scheduled AT Protocol publication and every federation
delivery job commit or roll back together. A failed attachment link, hashtag
insert, poll option, AT Protocol job or queue push therefore leaves no visible
post and no orphaned job. Notification writes are the one deliberate
exception: a successful notification insert joins the transaction, but
`NotificationService` treats a missing or failing notification table as
best-effort, logs it and does not undo the primary post. The deterministic
notification id remains the dedupe boundary, so a retry repairs a missed row
without creating a second one. Deleting a post wraps the soft delete, the AT
Protocol delete job and the delivery jobs in the same boundary.

`social_remote_post` stores signed `Create` and `Announce` content from
followed remote actors. Its primary key is the activity id, which makes a
duplicate delivery impossible even after the 24-hour activity-log window. It
keeps the object id, object author, signing actor, kind (`post`/`boost`),
object type, typed metadata JSON, content, optional content warning,
published time and `deleted_at`. The metadata JSON is decoded leniently on
read, so a malformed or older value degrades the card instead of hiding the
row. The home
timeline joins the table to `social_following`; remote rows are shared by all
local followers and the join, rather than a per-user copy, scopes visibility.
`social_remote_post_attachment` is the ordered link between a remote activity
and imported local attachment rows; the attachment source URL is unique, so
one remote image is stored once and reused. Each link row carries its own
nullable `alt_text`: the description belongs to the post that advertised it,
so two posts sharing one remote URL keep different alt texts and a revision
that rewords `name` updates only its own row.
`RemotePostSchema::upgradeAttachmentAltText()` adds the column to an
installation created before it existed. `hashtags` keeps the normalized
tag set the newest applied revision claims — `#tag` markers in the body plus
`Hashtag` entries in `tag` — as JSON for hydration, and
`social_remote_post_tag` is the `(hashtag, activity_id)` index the federated
public and hashtag timelines read. `RemotePostSchema::upgradeHashtags()` adds
both to an existing installation and is idempotent.

`social_remote_thread_post` is the on-demand context cache used by
`GET /api/v1/remote-posts/{id}/thread`. Its primary key is the remote object id,
not an activity id: an ancestor or reply may never have been delivered to this
instance. It stores the author, content, optional content warning, publication
time, `in_reply_to_id` and `fetched_at`. The parent and fetched indexes support
direct-child queries and the retention job. Upserts by object id make a repeat
or a shared ancestor idempotent; the core `cleanup` job removes rows by
`fetched_at` and `deleteFetchedBefore()` remains the lower-level API. Rows are
deliberately not shown in the home timeline and do not import media blobs.
`social_poll` is keyed by `post_id` and stores the two flags, the canonical
`expires_at` and the aggregate counts; `social_poll_option` stores the ordered
titles (`position` 0-based) and their counts. Both are written by
`PdoPostRepository::insert()` inside the existing post transaction, so a
rejected poll leaves no post and a failed post insert leaves no poll rows. The
repository loads a page of polls in one query for the poll rows and one for the
option rows, then attaches them to their posts; there is no per-post query.
`expired` is derived from `expires_at` and the clock, so no expiry row or job
is needed. A post soft delete keeps the poll rows for the host's cleanup, just
like attachments and favourites; a hard delete should remove the option rows
and the poll row in that order (the core schema adds no foreign key). An
existing host must create both tables with `PollSchema::statements()` before
serving a status whose repository reads them or accepting a `poll` parameter.
`social_poll_vote` is keyed by `(post_id, user_id)` and stores the viewer's
sorted zero-based positions. `PdoPollVoteRepository::insert()` writes the row
and advances the poll and option counters in one transaction; a duplicate key
is the race-safe no-second-vote boundary. Status and poll reads degrade to
`voted: false` until the table exists, while the vote route answers `503
polls_not_configured`; these writes are not imported from a legacy host.
`social_block` is unique by (local user, actor) and is applied to the same
home query with a `NOT EXISTS`, so a block hides a remote actor only for the
reader who created it. The local-follow half filters the same table by the
derived actor URL; see [blocks](blocks.md). `social_favourite` is unique by
(local user, post) and stores the creation time. The composite primary key
makes a repeat favourite idempotent, the post index serves public counts and
the `(user, created_at)` index supports a future favourites timeline. A post
deletion is a soft delete and does not cascade here; the host may remove
orphaned favourites on its own cleanup schedule. `social_bookmark` uses the
same composite key and also stores `created_at`; it is private, so there is no
	public count. Its `(user_id, created_at, post_id)` ordering supports the
newest-first bookmark list and its exclusive cursor. Bookmarks are not
notifications and do not federate; a host may prune rows for soft-deleted
posts on the same schedule as favourites. `social_mute` is unique by
(local user, actor), where the actor is a local account id or an absolute
remote actor URL, and stores the notification flag plus a nullable
`expires_at`. Reads filter expired rows with `expires_at > now`, so a short
mute stops hiding content without a cleanup job; the home query and the
notification count both use the same table. There is no public count and no
federation activity. `social_account_list` stores a private list per local
user with its title, replies policy and exclusive flag; the
`(user_id, created_at, id)` index serves the owner's newest-first list.
`social_account_list_member` stores ordered `(list_id, account_id,
created_at)` rows with a composite primary key, so adding an existing member
is idempotent and membership is shared across renames. It contains only known
local account ids; deleting a list deletes its member rows, while an account
deletion is a host cleanup concern. The exclusive flag is read by the
local-follow home timeline to hide members' posts and boosts, not by a second
follow table. `social_followed_hashtag` stores one normalized tag per local
user with the original `created_at`; `(user_id, hashtag)` is the primary key,
so following twice keeps the first timestamp, and `(user_id, created_at,
hashtag)` serves the newest-first tag page. The core enforces a 100-tag limit
per account so the followed-tag timeline query stays bounded. The table is
private, does not federate and has no backfill; the timeline joins it against
`social_post_hashtag`, so a host that imported posts without hashtag rows
needs to backfill those rows before the followed-tag timeline can see them.

Search has no table of its own: `PdoPostRepository` implements
`PostSearchRepository` over the existing `social_post` rows, and the host's
local account directory may implement `LocalActorSearch`. Account search does
not add a user table to the core. A large host can add a database index on its
content column or replace the adapter behind the port; the core route needs no
schema migration.

`social_notification` stores one local event per recipient, type, actor and
optional post. Its primary key is a deterministic hash of that tuple, so a
repeated favourite or Follow cannot create a second row; no random id or
secondary idempotency table is involved. The `(recipient_id, created_at, id)`
index serves the newest-first page and its id tie-break; the
`(recipient_id, read_at, created_at, id)` unread index serves the filtered
list and count. `read_at` is null until the recipient dismisses one row or
clears all unread rows, and the list omits rows with a marker. A notification
is historical: unfavouriting, unfollowing or deleting the post does not delete
it. A deleted post is omitted from the projected notification. The core
cleanup job removes only **read** rows whose `read_at` is older than the
configured retention; unread rows are never eligible. Existing listing-only
hosts must add the nullable column and unread index before the read routes
work; old rows remain unread and are therefore not removed by the cleanup job.

`social_atproto_publication` stores the idempotency mapping from a local post
to an AT Protocol record for one linked identity. Its primary key is
`(local_user_id, account_did, post_id)` and `(account_did, rkey)` is unique; `rkey` is
the deterministic TID, `uri` is the PDS-returned `at://` URI, and `cid` stores
the content revision (nullable for older rows). `published_at` is the canonical timestamp. The row is written only after the
PDS accepted the record, so a failed publish leaves no partial row. A local
post deletion queues `atproto.delete` for each mapped DID, calls
`com.atproto.repo.deleteRecord`, and removes each row only after that PDS accepted it; a failed delete leaves
the row for the normal retry. `removeForPost()` remains the cleanup hook for a
host that deliberately drops a mapping. OAuth sessions are not stored here either: the access and
refresh tokens are host credentials, and `AtprotoSessionStore` keeps them in
the host's secret store. The core's only session adapter is the in-memory fake
for tests. See [AT Protocol publishing](atproto.md).

`social_atproto_interaction` stores the PDS-confirmed record URI and key for
each locally requested AT Protocol like or repost. Its primary key
`(local_user_id, account_did, post_id, kind)` prevents duplicate records for
one connected identity; `(account_did, rkey)` prevents assigning one PDS record
to two local interactions. A retry returns the stored URI without writing a
second record, and unlike/undo deletes the stored record key. Failed PDS
deletes leave the ledger row available for another cleanup attempt. The rows
also support account export and erasure.

`AtprotoInboundSchema` stores the host-fed inbound sync. A checkpoint row per
source holds the opaque cursor, the last sequence and event time, the last
attempt/error and the `stale`/`reconcile_required` flags. Every remote record
is keyed by `(source, uri)` and keeps the raw record JSON, CID, revision,
sequence, publication time and a tombstone flag, so a delete does not erase
the knowledge that the record existed. `(source, did, collection, deleted,
published_at)` serves the cached author feed; `(source, sequence)` supports
reconciliation scans. Account rows are keyed by `(source, did)` with a handle,
status and active flag; a handle is unique per source in the service, and an
inactive account purges its records and refuses later record events until it
is active again. The three tables are additive and have no backfill from the
outbound publication table. See [AT Protocol publishing](atproto.md#inbound-sync).

Instance metadata and statistics add no table. The public responses read the
`social/instance.*` configuration and, when available, count through the
optional `LocalActorCount`, `PostCount` and `RemoteDomainCount` capabilities on
the existing directory and post/remote-post repositories. `PostCount` filters
`social_post.deleted_at IS NULL`; `RemoteDomainCount` derives distinct hosts
from live `social_remote_post.actor_id` rows. A host that omits a capability
reports `0`; nothing needs to be backfilled, migrated or cleaned up.

`social_attachment` stores only metadata; the original and thumbnail bytes live
under the keys in the host's `BlobStore`. `source_url` is nullable for local
uploads and unique for imported remote media; `source_etag`,
`source_last_modified` and `source_fingerprint` record the validators and byte
fingerprint of the last fetch so a later revision can revalidate the remote
object conditionally. `social_post_attachment` is the
ordered join between a local post and its attachments; both are written by the
post insert transaction. A remote post uses
`social_remote_post_attachment` instead. `PdoAttachmentRepository::findMany`
deliberately does not promise SQL row order; callers such as the presenter
order the attachments by the position list. See [media](media.md).

### Retention cleanup

Version `0.7.0` adds `TransactionRunner` and the post transaction boundary;
it adds no table or column, so an existing schema needs no migration. Version
`0.6.0` adds the `cleanup` job and `CleanupService`. It adds no table
and no migration; it deletes rows through the existing schemas:

```sql
-- media: metadata only; no local or remote-post link may reference the id
DELETE FROM social_attachment
WHERE id = :id
  AND NOT EXISTS (SELECT 1 FROM social_post_attachment WHERE attachment_id = :id)
  AND NOT EXISTS (SELECT 1 FROM social_remote_post_attachment WHERE attachment_id = :id);

-- notifications: read marker is required and must be older than the cutoff
DELETE FROM social_notification
WHERE id IN (SELECT id FROM social_notification
  WHERE read_at IS NOT NULL AND read_at < :cutoff
  ORDER BY read_at ASC, id ASC LIMIT :limit);

-- thread cache: fetched_at is the only age signal
DELETE FROM social_remote_thread_post
WHERE object_id IN (SELECT object_id FROM social_remote_thread_post
  WHERE fetched_at < :cutoff
  ORDER BY fetched_at ASC, object_id ASC LIMIT :limit);
```

The attachment query is rechecked by `deleteIfUnattached()` at delete time. A
soft-deleted post still has its link row and therefore protects the attachment.
The attachment candidate and delete queries check both `social_post_attachment`
and `social_remote_post_attachment`, so a shared remote image survives even
when no local post references it. The cleanup service deletes both blob keys
after the metadata delete commits;
a blob failure is logged as `cleanup_blob_delete_failed` and leaves an orphan
object for the host's storage sweep, never a row that points at missing bytes.
Notifications require `read_at`, so unread events survive regardless of age.
Thread rows are a cache and do not touch remote posts or media. The
`limit` is per kind, bounded to 1000, and the next run continues with the next
oldest page. See [retention cleanup](../guides/retention-cleanup.md).

## Transactions and uniqueness

`PdoJobQueue::reserve()` uses `transaction()` to select due rows and update the
ones it wins. The conditional `UPDATE` is what makes a concurrent reservation
safe; a select followed by an unconditional update would not be.
`PdoActivityLog::claim()` deliberately does not use a select-then-insert: the
`activity_id` primary key rejects the duplicate, and the adapter checks the row
after a rejected insert so a real database error is not reported as a replay.

## Timestamps

Every stored timestamp is UTC with second precision, in the fixed-width form
`2026-11-11T18:14:00Z` (`Support\Time`). Two consequences:

1. lexicographic order equals chronological order on SQLite, PostgreSQL and
   MySQL — no timezone conversion in a query;
2. a value that made a round trip equals the value that was written, which the
   tests assert.

Never store a local time or a substring of `NOW()`. Never compare a stored
string with a non-canonical one.

## Ordering and cursors

Lists order by `timestamp DESC, id DESC`. The id breaks ties so pagination is
stable when two rows share a second: without it, the same row could appear on
two pages. `before` is exclusive (`<`), which is what makes "give me the next
page" unambiguous.

## Transactions

`transaction()` joins nested calls: only the outermost commits, and an
exception at any depth marks the whole chain rollback-only, even if an inner
caller catches it. Partial commits are never what a caller meant.

## Portability notes

- Index key length: MySQL with utf8mb4 allows 3072 bytes; `(local_user_id,
  actor_id)` at 255 + 255 characters fits, `(visibility, published_at)` and
  `(author_id, published_at)` are smaller still. The remote-post primary key
  is 512 characters (2048 bytes at utf8mb4) and its object index is
  512 + 16 characters, both below the limit.
- `LIMIT` is inlined as an integer, never bound: some drivers refuse a bound
  `LIMIT`, and the value is a clamped integer from the service.
- `INSERT`/`UPDATE` avoid `RETURNING` and upsert syntax; both differ across the
  three supported databases. Uniqueness is a database guarantee, the service
  checks first for a friendly answer. The activity log uses a plain `INSERT`
  and treats the resulting duplicate-key error as the replay answer.
- `social_job` reserves with `UPDATE ... WHERE id = ... AND (reserved_at IS
  NULL OR reserved_at <= ...)`, which works on SQLite, PostgreSQL and MySQL
  without vendor-specific locking syntax.
