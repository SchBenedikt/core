<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Contract;

use AlohaSocial\Core\Http\Route;
use AlohaSocial\Core\Http\RouteManifest;
use AlohaSocial\Core\Version;
use InvalidArgumentException;
use JsonException;

use function array_keys;
use function array_map;
use function count;
use function hash;
use function implode;
use function in_array;
use function json_encode;
use function sort;
use function str_starts_with;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The executable feature and API parity baseline (issue #174).
 *
 * One row per product capability, classified for every implementation of the
 * product: this core, the Nextcloud Social app and the standalone server. The
 * core side is never hand-maintained: routes, verbs, authentication, scopes
 * and visibility are derived from `Routes::manifest()`, and the capability
 * flags are cross-checked against the `CapabilityManifest` a real assembly
 * reports, so a new route or flag that nobody classified fails the build
 * instead of silently drifting.
 *
 * The two host columns are curated snapshots. Neither host can be introspected
 * from this repository, so each entry records the repository, the commit it
 * was read at and the document it was read from; `captured_at` dates the
 * judgement. A host that wants live data generates the inventory itself with
 * `ParityInventory::toJson()` — the class ships inside the Composer package.
 *
 * Classification vocabulary, per implementation column:
 *
 * - `equivalent`     — the host implements the capability with the same
 *                      behaviour contract the core exposes.
 * - `partial`        — the host implements a subset, or a divergent variant
 *                      clients must treat differently.
 * - `unsupported`    — the host does not implement the capability. On the
 *                      `core` column this is a gap unless `intentional` is set.
 * - `host-specific`  — only meaningful on a host column: the capability is
 *                      that host's own extension and the core will not grow
 *                      it (see `exclusions()`).
 * - `not-applicable` — the capability does not apply to that host's product.
 */
final class ParityInventory
{
	public const FORMAT = 'alohasocial.parity-inventory';

	public const VERSION = 1;

	public const HOST_NEXTCLOUD = 'nextcloud';

	public const HOST_STANDALONE = 'standalone';

	public const STATUS_EQUIVALENT = 'equivalent';

	public const STATUS_PARTIAL = 'partial';

	public const STATUS_UNSUPPORTED = 'unsupported';

	public const STATUS_HOST_SPECIFIC = 'host-specific';

	public const STATUS_NOT_APPLICABLE = 'not-applicable';

	/**
	 * Where the committed baseline lives; `bin/parity-inventory --check`
	 * compares generated output against it.
	 */
	public const BASELINE_PATH = 'docs/reference/parity-inventory.json';

	private const HOST_STATUSES = [
		self::STATUS_EQUIVALENT,
		self::STATUS_PARTIAL,
		self::STATUS_UNSUPPORTED,
		self::STATUS_HOST_SPECIFIC,
		self::STATUS_NOT_APPLICABLE,
	];

	private const CORE_STATUSES = [
		self::STATUS_EQUIVALENT,
		self::STATUS_PARTIAL,
		self::STATUS_UNSUPPORTED,
	];

	/**
	 * Every product capability, exactly once.
	 *
	 * `route_prefixes` claim manifest route names by their dotted prefix
	 * (`posts` owns `posts.create` and everything under `posts.`). A route no
	 * prefix claims — or two capabilities claim — is a build error, which is
	 * what makes the baseline regression-proof.
	 *
	 * `core_features` names the `CapabilityManifest` flags the capability
	 * covers; together they must equal the manifest's feature set exactly.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function capabilities(): array
	{
		return [
			self::capability(
				'instance',
				'Instance identity and health',
				'Liveness probe, the public instance document and the runtime '
					. 'capability manifest clients read before offering features.',
				'core',
				['health', 'instance.get', 'capabilities.get'],
				[],
				self::STATUS_EQUIVALENT,
				'public',
				'contract',
				self::STATUS_EQUIVALENT,
				'The app answers the Mastodon `instance` entities under its own '
					. 'API; the neutral health/capabilities pair is served through '
					. 'the mounted core.',
				['docs/API.md — Mastodon-compatible API, "Instance and app metadata"'],
				self::STATUS_EQUIVALENT,
				'Mounts the core contract; `/api/v2/instance` aliases the v1 '
					. 'document for Mastodon clients.',
				['docs/features.md — "Instance pages"'],
				['tests/Api/CapabilitiesApiTest.php'],
				['docs/reference/routes.md'],
			),
			self::capability(
				'federation',
				'ActivityPub federation surface',
				'The server-to-server edge: shared and per-actor inboxes, actor '
					. 'documents and collections, the outbox and WebFinger discovery.',
				'core',
				['inbox', 'webfinger', 'actors', 'federation'],
				[
					'federation_inbox',
					'federation_actor',
					'federation_delivery',
					'federation_remote_actors',
					'outbox_backfill',
				],
				self::STATUS_EQUIVALENT,
				'federated',
				'activitypub',
				self::STATUS_EQUIVALENT,
				'Full ActivityPub federation plus legacy OStatus; actor URLs are '
					. 'host-prefixed per the host-integration guide.',
				['docs/API.md — "ActivityPub Federation", "Legacy OStatus"'],
				self::STATUS_EQUIVALENT,
				'The host serves the core federation contract; identity stays '
					. 'host-owned per ADR 0006.',
				['docs/features.md — core contract mount'],
				['tests/Api/InboxTest.php', 'tests/Api/FederationInteropTest.php'],
				['docs/guides/federation.md', 'docs/guides/inbound-federation.md', 'docs/guides/host-integration.md'],
			),
			self::capability(
				'accounts',
				'Accounts and profiles',
				'Local account lookup, profile statuses, follow/unfollow by handle '
					. 'and account moves between instances.',
				'core',
				['accounts', 'teams'],
				['account_moves'],
				self::STATUS_EQUIVALENT,
				'mixed',
				'contract',
				self::STATUS_EQUIVALENT,
				'Mastodon accounts API plus profile fields, avatar/banner and the '
					. 'custom migration routes.',
				['docs/API.md — "Accounts", "Custom Local API — Migration"'],
				self::STATUS_EQUIVALENT,
				'Account entities and profile updates ride the mounted core '
					. 'contract; host accounts stay host-owned.',
				['docs/features.md — "Account moves"'],
				['tests/Api/AccountStatusesTest.php', 'tests/Api/AccountMoveTest.php'],
				['docs/guides/host-integration.md', 'docs/guides/nextcloud-host.md'],
			),
			self::capability(
				'account-data',
				'Account data export and deletion',
				'Owner-scoped export of account data, deletion requests and their '
					. 'status.',
				'core',
				['account'],
				['account_data'],
				self::STATUS_EQUIVALENT,
				'owner-only',
				'contract',
				self::STATUS_PARTIAL,
				'The migration section documents exports, imports and move-in; '
					. 'deletion-status parity is not spelled out in the snapshot.',
				['docs/API.md — "Custom Local API — Migration"'],
				self::STATUS_EQUIVALENT,
				'Dedicated "Account export and deletion" section; runs on the '
					. 'core AccountDataService.',
				['docs/features.md — "Account export and deletion"'],
				['tests/Api/AccountDataApiTest.php'],
				['docs/guides/host-integration.md'],
			),
			self::capability(
				'preferences',
				'User preferences',
				'Reader preferences: feed markers and link-feed settings, display '
					. 'toggles for counts and AI labels.',
				'core',
				['preferences', 'feed', 'social'],
				[],
				self::STATUS_EQUIVALENT,
				'owner-only',
				'contract',
				self::STATUS_PARTIAL,
				'Filters and account settings exist; the neutral preference '
					. 'toggles (hide counts, hide AI labels, link-feed markers) are '
					. 'not all documented.',
				['docs/API.md — "Keyword filters", account settings'],
				self::STATUS_PARTIAL,
				'Host preferences and draft backup exist; per-key parity with '
					. 'the neutral preference routes is not fully documented.',
				['docs/features.md — "Reading, organising and scheduling"'],
				['tests/Api/FeedPreferencesTest.php'],
				['docs/guides/posts-and-timelines.md'],
			),
			self::capability(
				'posts',
				'Posts, edits, boosts and quotes',
				'Local posts with media, edits and revision history, boosts, '
					. 'archives, quote authorization and post engagement reads.',
				'core',
				['posts', 'quote-authorizations', 'reply-authorizations', 'compose'],
				['posts', 'boosts'],
				self::STATUS_EQUIVALENT,
				'mixed',
				'contract',
				self::STATUS_EQUIVALENT,
				'Statuses API with create/edit/delete, boosts, quotes and the '
					. 'long-form Pixelfed variants.',
				['docs/API.md — "Statuses"'],
				self::STATUS_EQUIVALENT,
				'Post create/edit/schedule and polls ride the core contract and '
					. 'the Mastodon surface.',
				['docs/features.md — "Reading, organising and scheduling"'],
				['tests/Api/LocalSocialApiTest.php', 'tests/Api/BoostTest.php'],
				['docs/guides/posts-and-timelines.md'],
			),
			self::capability(
				'remote-content',
				'Remote posts, threads and polls',
				'Reading and interacting with cached remote ActivityPub content: '
					. 'remote posts and their engagement, thread fetch and remote '
					. 'Question polls.',
				'core',
				['remote-posts', 'remote-polls', 'threads'],
				['remote_threads', 'reactions'],
				self::STATUS_EQUIVALENT,
				'mixed',
				'mixed',
				self::STATUS_EQUIVALENT,
				'Remote actors, outbox sync, thread fetch and Bluesky profile/post '
					. 'reads are all documented; interactions go through the '
					. 'Mastodon and local routes.',
				['docs/API.md — "Statuses", "Remote profile synchronization metadata"'],
				self::STATUS_EQUIVALENT,
				'"Remote profiles and Bluesky" covers ActivityPub and Bluesky '
					. 'remote reads on the core remote-post services.',
				['docs/features.md — "Remote profiles and Bluesky"'],
				['tests/Api/RemoteThreadTest.php', 'tests/Api/RemotePollApiTest.php'],
				['docs/guides/remote-threads.md', 'docs/guides/remote-backfill.md'],
			),
			self::capability(
				'timelines',
				'Timelines and markers',
				'Home, public, hashtag, link and direct timelines plus per-user '
					. 'read markers.',
				'core',
				['timelines', 'markers'],
				['timelines'],
				self::STATUS_EQUIVALENT,
				'mixed',
				'contract',
				self::STATUS_EQUIVALENT,
				'The timelines routes cover home/public/tag/followed-tags/link/'
					. 'direct; markers exist on the Mastodon surface.',
				['docs/API.md — "Timelines and notifications"'],
				self::STATUS_EQUIVALENT,
				'Timeline reads and markers mount the core contract.',
				['docs/features.md — "Reading, organising and scheduling"'],
				['tests/Api/InboundTimelineTest.php'],
				['docs/guides/posts-and-timelines.md'],
			),
			self::capability(
				'discovery',
				'Search, trends, tags and suggestions',
				'Full-text and federated search, trending tags and links, related '
					. 'tags, the actor directory and follow suggestions.',
				'core',
				['search', 'directory', 'trends', 'tags', 'suggestions'],
				['search', 'discovery'],
				self::STATUS_EQUIVALENT,
				'mixed',
				'contract',
				self::STATUS_EQUIVALENT,
				'Mastodon v2 search, tag trends, related tags, directory search '
					. 'and suggestion dismissal are all documented.',
				['docs/API.md — "Search (Mastodon v2)", "Discovery, trends and relationships"'],
				self::STATUS_EQUIVALENT,
				'Cross-network search and remote lookup sections map onto the '
					. 'core search and discovery services.',
				['docs/features.md — "Reading, organising and scheduling"'],
				['tests/Api/DiscoveryApiTest.php'],
				['docs/guides/peer-discovery.md'],
			),
			self::capability(
				'social-graph',
				'Follow graph',
				'Follow and unfollow of local and remote actors, follow requests, '
					. 'followers/following lists and followed hashtags.',
				'core',
				['followers', 'following', 'follow_requests', 'followed_tags'],
				[],
				self::STATUS_EQUIVALENT,
				'mixed',
				'contract',
				self::STATUS_EQUIVALENT,
				'Follow/unfollow, follow requests and followed hashtags are all '
					. 'in the Mastodon-compatible surface.',
				['docs/API.md — "Accounts", "Followed hashtags"'],
				self::STATUS_EQUIVALENT,
				'Follow edges, requests and retry ride the core follow services.',
				['docs/features.md — "Reading, organising and scheduling"'],
				['tests/Api/FollowPolicyTest.php', 'tests/Api/FollowedHashtagApiTest.php'],
				['docs/guides/follow-graph.md'],
			),
			self::capability(
				'blocks',
				'Blocks and hidden domains',
				'Per-user actor blocks plus the per-user hidden-domain list that '
					. 'filters timelines and search.',
				'core',
				['blocks', 'domain_hides'],
				[],
				self::STATUS_EQUIVALENT,
				'owner-only',
				'contract',
				self::STATUS_PARTIAL,
				'Actor block/unblock exist; a per-user hidden-domain list is not '
					. 'clearly documented in the snapshot.',
				['docs/API.md — account relationships'],
				self::STATUS_PARTIAL,
				'Block and mute screens exist; hidden-domain parity is not '
					. 'documented.',
				['docs/features.md — "Reading, organising and scheduling"'],
				['tests/Api/BlockApiTest.php', 'tests/Api/DomainHideApiTest.php'],
				['docs/guides/blocks.md'],
			),
			self::capability(
				'moderation',
				'Reports and moderation',
				'User reports of posts, actors and domains into the instance '
					. 'moderation queue.',
				'core',
				['reports'],
				[],
				self::STATUS_EQUIVALENT,
				'authenticated',
				'contract',
				self::STATUS_PARTIAL,
				'Reports and a large admin API exist; the neutral report route '
					. 'maps onto the app report flow.',
				['docs/API.md — "Reports", "Admin API (Mastodon)", "Moderation (moderators only)"'],
				self::STATUS_PARTIAL,
				'A full administration and moderation section exists; report '
					. 'parity with the neutral route is plausible but unverified.',
				['docs/features.md — "Administration and moderation"'],
				['tests/Api/ModerationTest.php'],
				['docs/guides/security.md', 'docs/architecture.md'],
			),
			self::capability(
				'media',
				'Media, emoji and GIFs',
				'Attachment upload and delivery with renditions, captions and '
					. 'processing status, plus custom emoji and GIF catalogs.',
				'core',
				['media', 'emoji', 'gif'],
				['media', 'remote_media', 'emoji'],
				self::STATUS_EQUIVALENT,
				'mixed',
				'contract',
				self::STATUS_EQUIVALENT,
				'Media upload/update/delete, custom emojis and GIF endpoints are '
					. 'documented; remote media is cached like the core.',
				['docs/API.md — "Media", "Custom emojis"'],
				self::STATUS_EQUIVALENT,
				'Media upload with the same size limits and the Mastodon media '
					. 'routes; custom emoji is explicitly empty on this host.',
				['docs/features.md — "Administration and moderation"'],
				['tests/Api/MediaAccessTest.php'],
				['docs/guides/media.md', 'docs/guides/storage.md'],
			),
			self::capability(
				'notifications',
				'Notifications',
				'The notification inbox: list, dismiss, clear, unread counts, '
					. 'sender policy, held requests and conversation mutes.',
				'core',
				['notifications'],
				['notifications'],
				self::STATUS_EQUIVALENT,
				'owner-only',
				'contract',
				self::STATUS_EQUIVALENT,
				'Notification list/dismiss/clear plus the notification-control '
					. 'routes are documented.',
				['docs/API.md — "Timelines and notifications"'],
				self::STATUS_EQUIVALENT,
				'"Notification controls" and the Mastodon notification surface '
					. 'cover the core contract.',
				['docs/features.md — "Notification controls"'],
				['tests/Api/NotificationPolicyApiTest.php'],
				['docs/guides/posts-and-timelines.md'],
			),
			self::capability(
				'conversations',
				'Conversations and direct messages',
				'Persistent conversations: list, read, dismiss, mute and delete.',
				'core',
				['conversations'],
				[],
				self::STATUS_PARTIAL,
				'owner-only',
				'contract',
				self::STATUS_EQUIVALENT,
				'A dedicated "Conversations" section documents the direct-message '
					. 'surface.',
				['docs/API.md — "Conversations"'],
				self::STATUS_PARTIAL,
				'Conversation routes mount with the core contract; dedicated '
					. 'host UI coverage is not documented in the snapshot.',
				['docs/features.md'],
				['tests/Api/ConversationApiTest.php'],
				['docs/guides/host-integration.md'],
			),
			self::capability(
				'scheduled-posts',
				'Scheduled posts',
				'Durable scheduled publishing: create, list, edit and cancel '
					. 'pending posts.',
				'core',
				['scheduled-posts'],
				['scheduled_posts'],
				self::STATUS_EQUIVALENT,
				'owner-only',
				'contract',
				self::STATUS_EQUIVALENT,
				'"Scheduled statuses" plus composer scheduling are documented.',
				['docs/API.md — "Scheduled statuses"'],
				self::STATUS_EQUIVALENT,
				'"Reading, organising and scheduling" documents re-timing, '
					. 'editing and cancelling scheduled posts.',
				['docs/features.md — "Reading, organising and scheduling"'],
				['tests/Api/ScheduledPostApiTest.php'],
				['docs/guides/jobs-and-delivery.md'],
			),
			self::capability(
				'filters',
				'Keyword filters',
				'Per-reader keyword filters with hide/warn actions, contexts '
					. 'and expiry.',
				'core',
				['filters'],
				['filters'],
				self::STATUS_EQUIVALENT,
				'owner-only',
				'contract',
				self::STATUS_EQUIVALENT,
				'"Keyword filters" section documents the full filter-rule '
					. 'surface.',
				['docs/API.md — "Keyword filters"'],
				self::STATUS_EQUIVALENT,
				'Filter CRUD with action, contexts, keywords and expiry is '
					. 'listed in the feature table.',
				['docs/features.md — "Reading, organising and scheduling"'],
				['tests/Api/FilterApiTest.php'],
				['docs/guides/posts-and-timelines.md'],
			),
			self::capability(
				'recommendations',
				'Recommendations and For You',
				'Optional consent-aware For You recommendations: preferences, '
					. 'explicit feedback, interaction signals and data export/'
					. 'deletion.',
				'core',
				['recommendations'],
				['recommendations'],
				self::STATUS_EQUIVALENT,
				'owner-only',
				'contract',
				self::STATUS_EQUIVALENT,
				'"For you" documents recommendation preferences and feedback.',
				['docs/API.md — "For you"'],
				self::STATUS_PARTIAL,
				'For You evaluation exists in docs; live recommendation parity '
					. 'is not confirmed in the snapshot.',
				['docs/features.md'],
				['tests/Recommendation/RecommendationServiceTest.php'],
				['docs/guides/posts-and-timelines.md'],
			),
			self::capability(
				'stories',
				'Stories',
				'Followers-only ephemeral stories with media, views, reactions '
					. 'and replies.',
				'core',
				['stories'],
				['stories'],
				self::STATUS_EQUIVALENT,
				'mixed',
				'contract',
				self::STATUS_EQUIVALENT,
				'Pixelfed-compatible stories with Add/Delete federation are '
					. 'documented.',
				['docs/API.md — "Stories"'],
				self::STATUS_PARTIAL,
				'"Reading lists and text stories" suggests a narrower, text-'
					. 'oriented story surface than the core media stories.',
				['docs/features.md — "Reading lists and text stories"'],
				['tests/Api/StoryApiTest.php', 'tests/Service/StoryServiceTest.php'],
				['docs/guides/host-integration.md', 'docs/roadmap.md'],
			),
			self::capability(
				'pins',
				'Profile pins',
				'Ordered own-public profile pins backed by a derived featured '
					. 'collection.',
				'core',
				['pins'],
				['pins'],
				self::STATUS_EQUIVALENT,
				'owner-only',
				'contract',
				self::STATUS_PARTIAL,
				'Featured tags and pinned-status filters exist; ordered pin '
					. 'management parity is unclear in the snapshot.',
				['docs/API.md — account featured/pinned surfaces'],
				self::STATUS_PARTIAL,
				'Pinned-post display exists via the Mastodon surface; ordered '
					. 'pin management is not documented.',
				['docs/features.md'],
				['tests/Service/PinServiceTest.php'],
				['docs/guides/host-integration.md'],
			),
			self::capability(
				'collections',
				'Media collections',
				'Owner-curated media collections/albums with audience, order '
					. 'and per-item post references.',
				'core',
				['collections'],
				['collections'],
				self::STATUS_EQUIVALENT,
				'mixed',
				'contract',
				self::STATUS_EQUIVALENT,
				'"Collections" documents owner-curated albums; actors expose '
					. 'them as ActivityPub collections.',
				['docs/API.md — "Collections"'],
				self::STATUS_PARTIAL,
				'Collection routes mount with the core contract; host UI '
					. 'coverage is not documented in the snapshot.',
				['docs/features.md'],
				['tests/Api/CollectionPagingTest.php'],
				['docs/guides/host-integration.md'],
			),
			self::capability(
				'atproto',
				'AT Protocol and PDS',
				'AT Protocol publishing, feeds, inbound relay/Jetstream sync '
					. 'and the optional native PDS XRPC surface.',
				'core',
				['atproto', 'xrpc'],
				['atproto_publish', 'atproto_feeds', 'atproto_search', 'atproto_sync', 'atproto_pds', 'atproto_migrations', 'atproto_labelers'],
				self::STATUS_EQUIVALENT,
				'mixed',
				'mixed',
				self::STATUS_PARTIAL,
				'Deep Bluesky integration — AppView reads, OAuth connect, '
					. 'publish and native-PDS identity for likes — but the app is '
					. 'a client of the network, not a documented PDS host.',
				['docs/API.md — Bluesky sections', 'docs/Atproto-Compatibility.md'],
				self::STATUS_PARTIAL,
				'Bluesky connect/publish/diagnostics plus `describeServer`; full '
					. 'PDS parity depends on the optional `atproto_pds` flag.',
				['docs/features.md — "Remote profiles and Bluesky"'],
				['tests/Api/AtprotoPublishTest.php', 'tests/Integration/PdsHttpTest.php'],
				['docs/guides/atproto.md', 'docs/guides/atproto-repository.md'],
			),
			self::capability(
				'mastodon-compat',
				'Mastodon compatibility API',
				'The disabled-by-default Mastodon v1/v2 client surface plus the '
					. '/api/v1 compatibility aliases: statuses, accounts, '
					. 'timelines, lists, markers, filters, scheduled statuses, '
					. 'polls, media and notifications.',
				'core',
				['mastodon', 'compat.mastodon'],
				['mastodon_api', 'translation'],
				self::STATUS_EQUIVALENT,
				'mixed',
				'mastodon',
				self::STATUS_EQUIVALENT,
				'This app is the reference implementation of the surface; some '
					. 'endpoints are documented stubs.',
				['docs/API.md — "Mastodon-compatible API"'],
				self::STATUS_EQUIVALENT,
				'Enabled by default in `HostConfig`; browser clients get the '
					. 'documented CORS surface and SSE streaming endpoint.',
				['docs/features.md — "Reading, organising and scheduling"'],
				['tests/Api/MastodonApiTest.php'],
				['docs/guides/mastodon-api.md'],
			),
			self::capability(
				'host-extensions',
				'Host-specific extensions',
				'Product surface that belongs to a host, not the shared core: '
					. 'starter packs, push notifications, the Kokua board, host '
					. 'pages and host UI extensions.',
				'host',
				[],
				[],
				self::STATUS_UNSUPPORTED,
				'not-applicable',
				'host',
				self::STATUS_HOST_SPECIFIC,
				'Starter packs, places, channels, announcements, annual '
					. 'reports and the admin API are the app\'s own surface.',
				['docs/API.md — "Pixelfed\'s own routes", "Starter packs", "Admin API (Mastodon)", "Places", "Channels", "Announcements"'],
				self::STATUS_HOST_SPECIFIC,
				'Starter packs, Kokua board, instance pages, push notifications '
					. 'and host UI extensions live in the server, not the core.',
				['docs/features.md — "Host UI extensions", "Starter packs", "Kokua board", "Push notifications"'],
				[],
				['docs/guides/host-integration.md'],
				true,
			),
		];
	}

	/**
	 * Surfaces intentionally outside the parity contract.
	 *
	 * These are host integrations and host-owned plumbing. They are listed so
	 * a reviewer can see the exclusion was decided, not forgotten.
	 *
	 * @return list<array{id: string, title: string, hosts: list<string>, reason: string, evidence: list<string>}>
	 */
	public static function exclusions(): array
	{
		return [
			[
				'id' => 'nextcloud-files-adapter',
				'title' => 'Nextcloud Files adapter routes',
				'hosts' => [self::HOST_NEXTCLOUD],
				'reason' => 'Routes that read or write the person\'s Nextcloud '
					. 'files take the Nextcloud session (app password + '
					. '`OCS-APIRequest`), never the Social OAuth token. They are '
					. 'host integrations, not Social API surface, so the core '
					. 'contract does not carry them.',
				'evidence' => ['docs/API.md — "Which credentials a route takes" (WEB_SESSION_ONLY)'],
			],
			[
				'id' => 'nextcloud-calendar-adapter',
				'title' => 'Nextcloud Calendar import',
				'hosts' => [self::HOST_NEXTCLOUD],
				'reason' => 'Importing a federated event into the signed-in '
					. 'user\'s writable Nextcloud calendar is a host-calendar '
					. 'integration behind the web session; bearer tokens are '
					. 'refused by design.',
				'evidence' => ['docs/API.md — "Which credentials a route takes"'],
			],
			[
				'id' => 'host-accounts-and-sessions',
				'title' => 'Host accounts, sessions, roles and credentials',
				'hosts' => [self::HOST_NEXTCLOUD, self::HOST_STANDALONE],
				'reason' => 'Identity is host-owned per ADR 0006: the core only '
					. 'ever sees a `local_user_id`. Login, sessions, app '
					. 'passwords, roles and the OAuth authorization server stay '
					. 'in each host.',
				'evidence' => ['docs/adr/0006-host-owned-accounts.md'],
			],
			[
				'id' => 'admin-and-moderation-ui',
				'title' => 'Admin pages and moderation UI',
				'hosts' => [self::HOST_NEXTCLOUD, self::HOST_STANDALONE],
				'reason' => 'Administration is a host surface: settings pages, '
					. 'the moderation queue UI and instance configuration are '
					. 'not part of the shared social contract.',
				'evidence' => ['docs/API.md — "Admin API (Mastodon)", "Moderation (moderators only)"', 'docs/features.md — "Administration and moderation"'],
			],
			[
				'id' => 'frontend-and-document-pages',
				'title' => 'HTML frontend and document-serving routes',
				'hosts' => [self::HOST_NEXTCLOUD],
				'reason' => 'Profile/post HTML pages, navigation and OStatus '
					. 'document serving belong to the app\'s frontend, not the '
					. 'API contract.',
				'evidence' => ['docs/API.md — "Frontend / Document serving", "Legacy OStatus"'],
			],
			[
				'id' => 'async-queue-plumbing',
				'title' => 'Async queue and internal plumbing endpoints',
				'hosts' => [self::HOST_NEXTCLOUD],
				'reason' => 'Queue workers and cron plumbing are deployment '
					. 'details of the host, not API surface clients rely on.',
				'evidence' => ['docs/API.md — "Async Queue"'],
			],
		];
	}

	/**
	 * Provenance of every column. The host entries are curated snapshots:
	 * `ref` is the commit the classification was read at and `sources` the
	 * documents it was read from, so a reviewer can re-check the judgement.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function provenance(): array
	{
		return [
			'core' => [
				'repository' => 'SchBenedikt/core',
				'package_version' => Version::CURRENT,
				'method' => 'derived: Routes::manifest() and the CapabilityManifest '
					. 'of Application::inMemory() at generation time',
			],
			self::HOST_NEXTCLOUD => [
				'label' => 'Nextcloud Social app',
				'repository' => 'AlohaSocial/social',
				'ref' => '4cbec36a5f02ad46b2aae8a1d08f60f9ce02b34a',
				'captured_at' => '2026-11-29',
				'method' => 'curated snapshot of the documented API surface; '
					. 'the app is not introspected at build time',
				'sources' => [
					['path' => 'docs/API.md', 'url' => 'https://github.com/AlohaSocial/social/blob/4cbec36a5f02ad46b2aae8a1d08f60f9ce02b34a/docs/API.md'],
					['path' => 'docs/User-Guide.md', 'url' => 'https://github.com/AlohaSocial/social/blob/4cbec36a5f02ad46b2aae8a1d08f60f9ce02b34a/docs/User-Guide.md'],
				],
			],
			self::HOST_STANDALONE => [
				'label' => 'Standalone server',
				'repository' => 'SchBenedikt/server',
				'ref' => '0b55de191b7ba95787f45e40ab4af137c6354af5',
				'captured_at' => '2026-11-29',
				'method' => 'curated snapshot of the documented feature surface; '
					. 'the server mounts this core contract, so route-level parity '
					. 'is structural',
				'sources' => [
					['path' => 'docs/features.md', 'url' => 'https://github.com/SchBenedikt/server/blob/0b55de191b7ba95787f45e40ab4af137c6354af5/docs/features.md'],
					['path' => 'docs/parity-fixtures.md', 'url' => 'https://github.com/SchBenedikt/server/blob/0b55de191b7ba95787f45e40ab4af137c6354af5/docs/parity-fixtures.md'],
				],
			],
		];
	}

	/**
	 * The full inventory: curated classification merged with the derived core
	 * surface.
	 *
	 * @param array<string, array{enabled: bool, reason: string|null}> $capabilityFeatures
	 *        the `features` map of a real `CapabilityManifest::toArray()`
	 *
	 * @return array<string, mixed>
	 */
	public static function toArray(RouteManifest $manifest, array $capabilityFeatures): array
	{
		$capabilities = self::capabilities();

		$ids = [];
		foreach ($capabilities as $capability) {
			if (isset($ids[$capability['id']])) {
				throw new InvalidArgumentException('Duplicate parity capability: ' . $capability['id']);
			}
			$ids[$capability['id']] = true;
		}

		$claims = self::claimRoutes($manifest, $capabilities);
		self::assertFeatureCoverage($capabilities, $capabilityFeatures);

		$provenance = self::provenance();
		$provenance['core']['route_manifest_sha256'] = hash('sha256', $manifest->toJson());
		$provenance['core']['capability_manifest_sha256'] = hash(
			'sha256',
			json_encode($capabilityFeatures, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
		);

		return [
			'format' => self::FORMAT,
			'version' => self::VERSION,
			'provenance' => $provenance,
			'capabilities' => array_map(
				static fn (array $capability): array => self::emitCapability(
					$capability,
					$claims[$capability['id']] ?? [],
				),
				$capabilities,
			),
			'exclusions' => self::exclusions(),
		];
	}

	/**
	 * @throws JsonException
	 * @param array<string, mixed> $capabilityFeatures
	 */
	public static function toJson(RouteManifest $manifest, array $capabilityFeatures): string
	{
		return json_encode(
			self::toArray($manifest, $capabilityFeatures),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
		);
	}

	/**
	 * Assign every manifest route to exactly one capability.
	 *
	 * @param list<array<string, mixed>> $capabilities
	 *
	 * @return array<string, list<Route>> capability id to its routes
	 */
	private static function claimRoutes(RouteManifest $manifest, array $capabilities): array
	{
		$claims = [];
		$owners = [];

		foreach ($capabilities as $capability) {
			$id = $capability['id'];
			$claims[$id] = [];

			foreach ($capability['route_prefixes'] as $prefix) {
				foreach ($manifest->routes() as $route) {
					if ($route->name !== $prefix && !str_starts_with($route->name, $prefix . '.')) {
						continue;
					}

					if (isset($owners[$route->name]) && $owners[$route->name] !== $id) {
						throw new InvalidArgumentException(
							'The route ' . $route->name . ' is claimed by both '
							. $owners[$route->name] . ' and ' . $id . '.',
						);
					}

					$owners[$route->name] = $id;
					$claims[$id][] = $route;
				}
			}
		}

		$unclassified = [];
		foreach ($manifest->routes() as $route) {
			if (!isset($owners[$route->name])) {
				$unclassified[] = $route->name;
			}
		}

		if ($unclassified !== []) {
			sort($unclassified);
			throw new InvalidArgumentException(
				'The parity inventory does not classify these routes: '
				. implode(', ', $unclassified)
				. '. Add a route_prefix to the owning capability in '
				. 'src/Contract/ParityInventory.php.',
			);
		}

		return $claims;
	}

	/**
	 * The capability flags a real assembly reports must be covered by exactly
	 * one capability each: a new flag that nobody classified is a gap the
	 * baseline must not hide.
	 *
	 * @param list<array<string, mixed>> $capabilities
	 * @param array<string, array{enabled: bool, reason: string|null}> $capabilityFeatures
	 */
	private static function assertFeatureCoverage(array $capabilities, array $capabilityFeatures): void
	{
		$referenced = [];
		foreach ($capabilities as $capability) {
			foreach ($capability['core_features'] as $feature) {
				if (isset($referenced[$feature])) {
					throw new InvalidArgumentException(
						'The capability flag ' . $feature . ' is classified by both '
						. $referenced[$feature] . ' and ' . $capability['id'] . '.',
					);
				}

				$referenced[$feature] = $capability['id'];

				if (!isset($capabilityFeatures[$feature])) {
					throw new InvalidArgumentException(
						$capability['id'] . ' references the unknown capability flag '
						. $feature . '.',
					);
				}
			}
		}

		$uncovered = [];
		foreach (array_keys($capabilityFeatures) as $feature) {
			if (!isset($referenced[$feature])) {
				$uncovered[] = $feature;
			}
		}

		if ($uncovered !== []) {
			sort($uncovered);
			throw new InvalidArgumentException(
				'The capability manifest reports flags no parity capability '
				. 'classifies: ' . implode(', ', $uncovered)
				. '. Add them to a capability in src/Contract/ParityInventory.php.',
			);
		}
	}

	/**
	 * @param list<Route> $routes
	 *
	 * @return array<string, mixed>
	 * @param array<string, mixed> $capability
	 */
	private static function emitCapability(array $capability, array $routes): array
	{
		$verbs = [];
		$scopes = [];
		$authenticated = 0;
		$public = 0;

		$routeRows = [];
		foreach ($routes as $route) {
			$verbs[$route->method] = true;
			foreach ($route->requiredScopes as $scope) {
				$scopes[$scope] = true;
			}
			$route->requiresAuth ? $authenticated++ : $public++;

			$routeRows[] = [
				'name' => $route->name,
				'method' => $route->method,
				'path' => $route->path,
				'handler' => $route->handler,
				'requires_auth' => $route->requiresAuth,
				'rate_limit' => $route->rateLimit,
				'required_scopes' => $route->requiredScopes,
				'summary' => $route->summary,
			];
		}

		$verbList = array_keys($verbs);
		sort($verbList);
		$scopeList = array_keys($scopes);
		sort($scopeList);

		$authentication = match (true) {
			$routes === [] => 'none',
			$public === 0 => 'authenticated',
			$authenticated === 0 => 'public',
			default => 'mixed',
		};

		return [
			'id' => $capability['id'],
			'title' => $capability['title'],
			'summary' => $capability['summary'],
			'owner' => $capability['owner'],
			'core' => [
				'status' => $capability['core_status'],
				'note' => $capability['core_note'],
				'intentional' => $capability['intentional'],
				'features' => $capability['core_features'],
				'routes' => $routeRows,
				'route_count' => count($routeRows),
				'verbs' => $verbList,
				'authentication' => $authentication,
				'scopes' => $scopeList,
				'visibility' => $capability['visibility'],
				'error_shape' => $capability['error_shape'],
			],
			'hosts' => [
				self::HOST_NEXTCLOUD => [
					'status' => $capability['nextcloud_status'],
					'notes' => $capability['nextcloud_notes'],
					'evidence' => $capability['nextcloud_evidence'],
				],
				self::HOST_STANDALONE => [
					'status' => $capability['standalone_status'],
					'notes' => $capability['standalone_notes'],
					'evidence' => $capability['standalone_evidence'],
				],
			],
			'tests' => $capability['tests'],
			'docs' => $capability['docs'],
		];
	}

	/**
	 * @param list<string> $routePrefixes
	 * @param list<string> $coreFeatures
	 * @param list<string> $tests
	 * @param list<string> $docs
	 * @param list<string> $nextcloudEvidence
	 * @param list<string> $standaloneEvidence
	 * @param bool         $intentional   the core gap is deliberate, not a hole
	 *
	 * @return array<string, mixed>
	 */
	private static function capability(
		string $id,
		string $title,
		string $summary,
		string $owner,
		array $routePrefixes,
		array $coreFeatures,
		string $coreStatus,
		string $visibility,
		string $errorShape,
		string $nextcloudStatus,
		string $nextcloudNotes,
		array $nextcloudEvidence,
		string $standaloneStatus,
		string $standaloneNotes,
		array $standaloneEvidence,
		array $tests = [],
		array $docs = [],
		bool $intentional = false,
	): array {
		if (!in_array($owner, ['core', 'host'], true)) {
			throw new InvalidArgumentException('A parity owner is "core" or "host": ' . $owner);
		}

		if (!in_array($coreStatus, self::CORE_STATUSES, true)) {
			throw new InvalidArgumentException('Invalid core status for ' . $id . ': ' . $coreStatus);
		}

		foreach ([self::HOST_NEXTCLOUD => $nextcloudStatus, self::HOST_STANDALONE => $standaloneStatus] as $host => $status) {
			if (!in_array($status, self::HOST_STATUSES, true)) {
				throw new InvalidArgumentException('Invalid ' . $host . ' status for ' . $id . ': ' . $status);
			}
		}

		if ($owner === 'host' && $routePrefixes !== []) {
			throw new InvalidArgumentException('A host-owned capability cannot claim core routes: ' . $id);
		}

		return [
			'id' => $id,
			'title' => $title,
			'summary' => $summary,
			'owner' => $owner,
			'route_prefixes' => $routePrefixes,
			'core_features' => $coreFeatures,
			'core_status' => $coreStatus,
			'core_note' => $coreStatus === self::STATUS_PARTIAL
				? 'Routes exist but do not cover the whole capability contract; '
					. 'see the capability notes and linked issues.'
				: ($coreStatus === self::STATUS_UNSUPPORTED
					? 'No core implementation.'
					: 'Implemented by the core contract.'),
			'visibility' => $visibility,
			'error_shape' => $errorShape,
			'nextcloud_status' => $nextcloudStatus,
			'nextcloud_notes' => $nextcloudNotes,
			'nextcloud_evidence' => $nextcloudEvidence,
			'standalone_status' => $standaloneStatus,
			'standalone_notes' => $standaloneNotes,
			'standalone_evidence' => $standaloneEvidence,
			'tests' => $tests,
			'docs' => $docs,
			'intentional' => $intentional,
		];
	}
}
