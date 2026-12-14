<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Atproto\AtprotoFollow;
use AlohaSocial\Core\Domain\Atproto\AtprotoFollowRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoIdentifiers;
use AlohaSocial\Core\Domain\Conversation\Conversation;
use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileWriter;
use AlohaSocial\Core\Domain\Federation\LocalActorSearch;
use AlohaSocial\Core\Domain\Federation\Mute;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostImporter;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Federation\UnknownActorException;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Moderation\DomainHides;
use AlohaSocial\Core\Domain\Notification\Notification;
use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Domain\Post\Bookmark;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\Poll;
use AlohaSocial\Core\Domain\Post\PollOption;
use AlohaSocial\Core\Domain\Post\PollVote;
use AlohaSocial\Core\Domain\Post\PollVoteRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostAccessDeniedException;
use AlohaSocial\Core\Domain\Post\PostConflictException;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\PostSearchRepository;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPoll;
use AlohaSocial\Core\Domain\Search\RemoteActorSearch;
use AlohaSocial\Core\Domain\Search\RemoteHandle;
use AlohaSocial\Core\Domain\Search\RemoteSearchException;
use AlohaSocial\Core\Domain\Search\TrendRepository;
use AlohaSocial\Core\Domain\Timeline\AccountList;
use AlohaSocial\Core\Domain\Timeline\AccountListMemberNotEligibleException;
use AlohaSocial\Core\Domain\Timeline\AccountListNotFoundException;
use AlohaSocial\Core\Domain\Timeline\FeedMarker;
use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\FeedPreferenceRepository;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagRepository;
use AlohaSocial\Core\Domain\Timeline\ListRepliesPolicy;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Storage\StorageException;
use AlohaSocial\Core\Service\AccountListService;
use AlohaSocial\Core\Service\AccountNoteService;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\BlockActor;
use AlohaSocial\Core\Service\BlockService;
use AlohaSocial\Core\Service\BoostService;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\ConversationService;
use AlohaSocial\Core\Service\EmojiService;
use AlohaSocial\Core\Service\EndorsementService;
use AlohaSocial\Core\Service\FamiliarFollowersService;
use AlohaSocial\Core\Service\FeaturedTagLimitException;
use AlohaSocial\Core\Service\FeaturedTagService;
use AlohaSocial\Core\Service\FeedDisplayFilter;
use AlohaSocial\Core\Service\FeedMarkerService;
use AlohaSocial\Core\Service\FollowingBlockedException;
use AlohaSocial\Core\Service\FollowingNotConfiguredException;
use AlohaSocial\Core\Service\FollowRequestNotFoundException;
use AlohaSocial\Core\Service\FollowRequestService;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\PendingFollowCursorUnavailableException;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\NotificationService;
use AlohaSocial\Core\Service\PostHeldException;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Service\Federation\ActorProfileUpdateService;
use AlohaSocial\Core\Service\Federation\DeliveryFailedException;
use AlohaSocial\Core\Service\Federation\DeliveryRejectedException;
use AlohaSocial\Core\Service\Federation\RemotePollException;
use AlohaSocial\Core\Service\Federation\RemotePollService;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\MuteService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ReactionException;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Service\ReplyAudienceService;
use AlohaSocial\Core\Service\TimelinePageBudget;
use AlohaSocial\Core\Service\TimelineService;
use AlohaSocial\Core\Service\UserPreferenceService;
use AlohaSocial\Core\Service\Translation\TranslationFailedException;
use AlohaSocial\Core\Service\Translation\TranslationService;
use AlohaSocial\Core\Service\Translation\TranslationUnavailableException;
use AlohaSocial\Core\Service\Translation\UnsupportedTranslationLanguageException;
use AlohaSocial\Core\Service\UpdatePost;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The disabled-by-default Mastodon compatibility surface.
 *
 * It reuses the existing post service for writes and the existing repositories
 * for reads. There is no second status table: a Mastodon status is a core
 * post with an API-shaped projection. Streaming is intentionally outside this
 * slice. Remote follows and reactions to cached remote posts use the shared
 * federation lifecycle, and remote poll reads/votes require an accepted follow
 * because stored Questions do not retain their original audience.
 * Local favourites, boosts, follow edges and notifications use the shared
 * repositories; outgoing remote follows use the shared federation lifecycle.
 * Notifications are recorded from local favourites/follows/replies/boosts and verified
 * inbound Follows, and read from the notification repository without a second
 * account or post model.
 */
final class MastodonService
{
	public const DEFAULT_LIMIT = 20;

	public const MAX_LIMIT = 40;

	public const MAX_SEARCH_OFFSET = 1000;

	/**
	 * Derived group keys are recomputed per row, so resolving one walks at
	 * most this many pages of unread notifications.
	 */
	private const GROUPED_KEY_SCAN_PAGES = 10;

	private const GROUPED_KEY_SCAN_PAGE = 200;

	public const DEFAULT_ACCOUNT_LIST_LIMIT = 40;

	public const MAX_ACCOUNT_LIST_LIMIT = 80;

	public const DEFAULT_NOTIFICATION_COUNT_LIMIT = 100;

	public const MAX_NOTIFICATION_COUNT_LIMIT = 1000;

	private const SEARCH_TYPES = ['accounts', 'statuses', 'hashtags'];

	public function __construct(
		private readonly Config $config,
		private readonly PostRepository $posts,
		private readonly PostService $postService,
		private readonly MastodonPresenter $presenter,
		private readonly ?LocalActorDirectory $localActors = null,
		private readonly ?MediaService $media = null,
		private readonly ?FavouriteRepository $favourites = null,
		private readonly ?Clock $clock = null,
		private readonly ?LocalRelationshipService $relationships = null,
		private readonly ?NotificationService $notifications = null,
		private readonly ?PostSearchRepository $searchPosts = null,
		private readonly ?LocalActorSearch $searchActors = null,
		private readonly ?PollVoteRepository $pollVotes = null,
		private readonly ?BoostRepository $boosts = null,
		private readonly ?BoostService $boostService = null,
		private readonly ?BookmarkRepository $bookmarks = null,
		private readonly ?MuteService $mutes = null,
		private readonly ?AccountListService $lists = null,
		private readonly ?TrendRepository $trends = null,
		private readonly ?LocalActorProfileProvider $profiles = null,
		private readonly ?FollowingService $federatedFollowing = null,
		private readonly ?FollowingRepository $followingRepository = null,
		private readonly ?RemoteActorFetcher $remoteActors = null,
		private readonly ?BlockRepository $blocks = null,
		private readonly ?InboundBlockRepository $inboundBlocks = null,
		private readonly ?RemotePollService $remotePolls = null,
		private readonly ?ReactionService $reactions = null,
		private readonly ?TimelineService $homeTimelines = null,
		private readonly ?RemotePostRepository $remotePosts = null,
		private readonly ?RemoteActorSearch $remoteAccountSearch = null,
		private readonly ?FollowRequestService $followRequests = null,
		private readonly ?TranslationService $translation = null,
		private readonly ?FeedMarkerService $feedMarkers = null,
		private readonly ?HiddenDomainRepository $hiddenDomains = null,
		private readonly ?RemotePostImporter $remotePostImporter = null,
		private readonly ?ConversationService $conversations = null,
		private readonly ?ReactionRepository $reactionStore = null,
		private readonly ?EmojiService $emojis = null,
		private readonly ?FeaturedTagService $featuredTags = null,
		private readonly ?FollowedHashtagRepository $followedHashtags = null,
		private readonly ?AtprotoFollowRepository $atprotoFollows = null,
		private readonly ?FeedPreferenceRepository $feedPreferences = null,
		private readonly ?AccountNoteService $accountNotes = null,
		private readonly ?EndorsementService $endorsements = null,
		private readonly ?FamiliarFollowersService $familiarFollowers = null,
		private readonly ?UserPreferenceService $userPreferences = null,
		private readonly ?AiContentService $aiContent = null,
		private readonly ?BlockService $blockService = null,
		private readonly ?RemotePostAccess $remoteAccess = null,
		private readonly ?LocalActorProfileWriter $profileWriter = null,
		private readonly ?ActorProfileUpdateService $profileUpdates = null,
	) {
	}

	public function isEnabled(): bool
	{
		return MastodonApiConfig::enabled($this->config);
	}

	public function requireEnabled(): void
	{
		if (!$this->isEnabled()) {
			throw new MastodonRequestException(
				404,
				'mastodon_api_disabled',
				'The Mastodon-compatible API is disabled on this instance.',
			);
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function publicTimeline(int $limit, ?string $maxId, ?string $sinceId, ?string $minId, ?string $userId = null): array
	{
		$this->requireEnabled();
		[$before, $beforeId, $after, $afterId] = $this->cursor($maxId, $sinceId ?? $minId);

		$posts = $this->posts->publicTimeline(
			$this->clamp($limit),
			$before,
			$beforeId,
			$after,
			$afterId,
			hideReplies: $this->replyMode($userId) === FeedPreference::REPLY_MODE_NONE,
		);

		$posts = $this->visibleReplies($posts, $userId);

		// This surface only ever serves local posts, so a stored `remote`
		// source selection empties it and `local` keeps it; languages apply
		// per row. Both are display choices on top of the same visibility
		// rules, exactly as on the native public timeline.
		$preference = $this->feedPreference($userId);
		$posts = FeedDisplayFilter::rows(
			$posts,
			$preference?->sources ?? FeedPreference::SOURCES,
			$preference?->languages ?? [],
		);

		return $this->presenter->statuses($this->withoutHiddenDomains($posts, $userId), $userId);
	}

	/**
	 * Public local statuses carrying a hashtag, in the Mastodon status shape.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function hashtagTimeline(string $tag, int $limit, ?string $maxId, ?string $userId, ?string $sinceId = null, ?string $minId = null): array
	{
		$this->requireEnabled();
		if ($this->homeTimelines === null) {
			throw new MastodonRequestException(503, 'timeline_not_configured', 'Hashtag timeline storage is not configured.');
		}
		$since = $sinceId !== null && $sinceId !== '' ? $sinceId : ($minId !== null && $minId !== '' ? $minId : null);
		if ($maxId !== null && $maxId !== '' && $since !== null) {
			throw new MastodonRequestException(422, 'validation_failed', 'max_id and since_id/min_id cannot be combined.');
		}
		[$before, $beforeId] = [null, null];
		if ($maxId !== null && $maxId !== '') {
			$post = $this->cursorPost($maxId);
			$before = $post->publishedAt;
			$beforeId = $post->id;
		}
		[$after, $afterId] = [null, null];
		if ($since !== null) {
			$post = $this->cursorPost($since);
			$after = $post->publishedAt;
			$afterId = $post->id;
		}

		try {
			$posts = $this->homeTimelines->tag(
				$tag,
				$this->clamp($limit),
				$before?->format('Y-m-d\\TH:i:s\\Z'),
				$beforeId,
				hideReplies: $this->replyMode($userId) === FeedPreference::REPLY_MODE_NONE,
				viewerId: $userId,
				after: $after?->format('Y-m-d\\TH:i:s\\Z'),
				afterId: $afterId,
			);
		} catch (\AlohaSocial\Core\Service\InvalidHashtagException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		$posts = $this->visibleReplies($posts, $userId);

		$preference = $this->feedPreference($userId);
		$posts = FeedDisplayFilter::rows(
			$posts,
			$preference?->sources ?? FeedPreference::SOURCES,
			$preference?->languages ?? [],
		);

		return $this->presenter->statuses($posts, $userId);
	}

	/**
	 * The authenticated account's combined local and followed-remote timeline.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function homeTimeline(string $userId, int $limit, ?string $maxId, ?string $sinceId, ?string $minId = null): array
	{
		$this->requireEnabled();
		if ($this->homeTimelines === null || $this->remotePosts === null) {
			throw new MastodonRequestException(503, 'timeline_not_configured', 'Home timeline storage is not configured.');
		}

		$sinceId = $sinceId !== null && $sinceId !== '' ? $sinceId : ($minId !== null && $minId !== '' ? $minId : null);
		if ($maxId !== null && $maxId !== '' && $sinceId !== null) {
			throw new MastodonRequestException(422, 'validation_failed', 'max_id and since_id/min_id cannot be combined.');
		}

		$cursorId = null;
		$cursorTime = null;
		if ($maxId !== null && $maxId !== '') {
			[$cursorTime, $cursorId] = $this->homeCursor($userId, $maxId);
		}

		$after = null;
		$afterId = null;
		if ($sinceId !== null && $sinceId !== '') {
			[$after, $afterId] = $this->homeCursor($userId, $sinceId);
		}

		// The compatibility timeline gets the same bounded scan as the native
		// one: a page may come back short when moderation rejects a long run,
		// and the Link header still lets the client continue from the last
		// visible status. A stored feed preference steers replies and boosts;
		// without one the historical Mastodon surface keeps showing both.
		$preference = $this->feedPreference($userId);
		$replyMode = $preference?->replyMode ?? FeedPreference::REPLY_MODE_ALL;
		$entries = $this->homeTimelines->homePage(
			$userId,
			$this->clamp($limit),
			$cursorTime?->format('Y-m-d\\TH:i:s\\Z'),
			$cursorId,
			hideReplies: $replyMode === FeedPreference::REPLY_MODE_NONE,
			hideBoosts: $preference?->hideBoosts ?? false,
			scanLimit: TimelinePageBudget::fromConfig($this->config)->homeScanLimit,
		)->entries;

		$followedReplies = $replyMode === FeedPreference::REPLY_MODE_FOLLOWED
			? $this->replyAudience()?->followedSet($userId)
			: null;
		if ($followedReplies !== null) {
			$entries = array_values(array_filter(
				$entries,
				static fn (TimelineEntry $entry): bool => !ReplyAudienceService::isHiddenReply($entry, $followedReplies),
			));
		}

		// The stored source/language preferences apply here exactly as on the
		// native home timeline; the compatibility surface has no per-request
		// override, matching how it already treats reply_mode.
		$entries = FeedDisplayFilter::entries(
			$entries,
			$preference?->sources ?? FeedPreference::SOURCES,
			$preference?->languages ?? [],
		);

		if ($after !== null && $afterId !== null) {
			$entries = array_values(array_filter($entries, static fn (TimelineEntry $entry): bool =>
				$entry->publishedAt > $after
				|| ($entry->publishedAt == $after && strcmp($entry->id, $afterId) > 0)
			));
		}

		// Classify the page first so every cached remote object is projected in
		// one batched hydration pass. Local and remote rows are pre-loaded in
		// bounded batches too: a page otherwise cost one find per entry plus
		// one per remote boost's target object.
		$jobs = [];
		$remoteToProject = [];
		$entryIds = array_map(static fn (TimelineEntry $entry): string => $entry->id, $entries);
		$remoteById = $this->remotePosts->findByActivityIds($entryIds);
		$localIds = $entryIds;
		foreach ($entries as $boostEntry) {
			if ($boostEntry->isBoost()) {
				$localIds[] = $boostEntry->objectId;
			}
		}
		$localById = $this->posts->findMany($localIds);
		$remoteBoostObjectIds = [];
		foreach ($remoteById as $remoteRow) {
			if ($remoteRow->isBoost()) {
				$remoteBoostObjectIds[] = $remoteRow->objectId;
			}
		}
		$remoteBoostObjects = $remoteBoostObjectIds === []
			? []
			: $this->remotePosts->findPostsByObjectIds($remoteBoostObjectIds);

		foreach ($entries as $entry) {
			if ($entry->isBoost()) {
				$boost = $this->boosts?->find($entry->id);
				if ($boost !== null) {
					$post = $localById[$entry->objectId] ?? null;
					if ($post !== null && !$post->isDeleted()) {
						$jobs[] = ['boost' => [$boost, $post]];
					}
					continue;
				}
			}

			$localPost = $localById[$entry->id] ?? null;
			if ($localPost !== null && !$localPost->isDeleted()) {
				$jobs[] = ['local' => $localPost];
				continue;
			}

			$remote = $remoteById[$entry->id] ?? null;
			if ($remote === null || $remote->deletedAt !== null) {
				continue;
			}

			if ($remote->isBoost()) {
				$object = $remoteBoostObjects[$remote->objectId] ?? null;
				if ($object === null || $object->deletedAt !== null) {
					continue;
				}

				$jobs[] = ['remote_boost' => [$remote, $object]];
				$remoteToProject[$object->activityId] = $object;
				continue;
			}

			$jobs[] = ['remote' => $remote];
			$remoteToProject[$remote->activityId] = $remote;
		}

		$remoteStatuses = $remoteToProject === []
			? []
			: $this->presenter->remoteStatuses(array_values($remoteToProject), $userId);

		$statuses = [];
		foreach ($jobs as $job) {
			if (isset($job['boost'])) {
				[$boost, $post] = $job['boost'];
				$statuses[] = $this->presenter->boostStatus($boost, $post, $userId);
				continue;
			}

			if (isset($job['local'])) {
				$statuses[] = $this->presenter->status($job['local'], $userId);
				continue;
			}

			if (isset($job['remote_boost'])) {
				[$remote, $object] = $job['remote_boost'];
				$original = $remoteStatuses[$object->activityId] ?? null;
				if ($original !== null) {
					$statuses[] = $this->presenter->remoteBoostStatus(
						$remote,
						$this->withRemotePoll($original, $object, $userId),
					);
				}
				continue;
			}

			$remote = $job['remote'];
			$status = $remoteStatuses[$remote->activityId] ?? null;
			if ($status !== null) {
				$statuses[] = $this->withRemotePoll($status, $remote, $userId);
			}
		}

		return $statuses;
	}

	/**
	 * The reader's stored feed display preference, or null when none was ever
	 * saved. These are display choices only — visibility, blocks and content
	 * warnings are applied downstream exactly as without them.
	 */
	private function feedPreference(?string $userId): ?FeedPreference
	{
		if ($userId === null || $userId === '' || $this->feedPreferences === null) {
			return null;
		}

		return $this->feedPreferences->preference($userId);
	}

	/**
	 * The reply mode the compatibility surface runs with. Like the native
	 * API the stored preference is the default and there is no per-request
	 * override; a reader who never saved one keeps the historical Mastodon
	 * behaviour of showing replies.
	 */
	private function replyMode(?string $userId): string
	{
		return $this->feedPreference($userId)?->replyMode ?? FeedPreference::REPLY_MODE_ALL;
	}

	/**
	 * The audience service for the `followed` reply mode, built lazily from
	 * the follow graphs this service already holds. Null when no graph is
	 * wired, in which case `followed` degrades to `all` — a display choice,
	 * never an authorization one.
	 */
	private function replyAudience(): ?ReplyAudienceService
	{
		if ($this->followingRepository === null && $this->atprotoFollows === null && $this->relationships === null) {
			return null;
		}

		return new ReplyAudienceService($this->followingRepository, $this->atprotoFollows, $this->relationships);
	}

	/**
	 * Applies the `followed` reply mode to a page of local/remote posts.
	 *
	 * @param list<Post|RemotePost> $posts
	 *
	 * @return list<Post|RemotePost>
	 */
	private function visibleReplies(array $posts, ?string $userId): array
	{
		if ($this->replyMode($userId) !== FeedPreference::REPLY_MODE_FOLLOWED || $userId === null) {
			return $posts;
		}

		$followed = $this->replyAudience()?->followedSet($userId);

		return ReplyAudienceService::visiblePosts($posts, $followed);
	}

	/**
	 * Resolve a Mastodon status id to a cursor that is present in this user's
	 * home timeline. Foreign and pending-follow rows cannot be used as cursors.
	 *
	 * @return array{0: DateTimeImmutable, 1: string}
	 */
	private function homeCursor(string $userId, string $id): array
	{
		$localFollowing = array_fill_keys($this->relationships?->localFollowingUserIds($userId) ?? [], true);
		$post = $this->posts->find($id);
		if ($post !== null && !$post->isDeleted()
			&& ($post->authorId === $userId || isset($localFollowing[$post->authorId]))
		) {
			return [$post->publishedAt, $post->id];
		}

		$boost = $this->boosts?->find($id);
		if ($boost !== null
			&& ($boost->userId === $userId || isset($localFollowing[$boost->userId]))
		) {
			return [$boost->createdAt, $boost->id];
		}

		$remote = $this->remotePosts?->findByActivityId($id)
			?? $this->remotePosts?->findPostByObjectId($id);
		if ($remote !== null && $remote->deletedAt === null
			&& $this->followingRepository?->find($userId, $remote->actorId)?->state === FollowState::Accepted
		) {
			return [$remote->publishedAt, $remote->activityId];
		}

		throw new MastodonRequestException(404, 'not_found', 'Home timeline cursor not found.');
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function accountStatuses(
		string $accountId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		?string $viewerId = null,
	): array {
		$this->requireEnabled();
		if ($this->isRemoteActorTarget($accountId)) {
			return $this->remoteAccountStatuses(
				$accountId,
				$limit,
				$maxId,
				$sinceId,
				$minId,
				$viewerId,
			);
		}

		$this->requireLocalAccount($accountId);
		[$before, $beforeId, $after, $afterId] = $this->cursor($maxId, $sinceId ?? $minId);

		$includeFollowers = $viewerId !== null
			&& ($viewerId === $accountId
				|| $this->relationships?->isLocalFollower($viewerId, $accountId) === true);

		$posts = $this->posts->authorTimeline(
			$accountId,
			$this->clamp($limit),
			$before,
			$beforeId,
			$after,
			$afterId,
			$includeFollowers,
		);

		return $this->presenter->statuses($posts, $viewerId);
	}

	/**
	 * `GET /accounts/{id}/statuses` for a remote actor.
	 *
	 * Only cached remote rows are served — the compatibility surface never
	 * fetches an actor's outbox on demand. Each row passes the same
	 * per-viewer read rule remote status reads apply: public and unlisted
	 * content is open, followers-only and unknown audiences need an accepted
	 * follow of the author, direct content is refused, and a block in either
	 * direction hides the entry. Mutes hide the actor's rows the same way
	 * they do on the list timeline. Like the local timeline, replies and
	 * the actor's boosts of other objects are included.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function remoteAccountStatuses(
		string $actorId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		?string $viewerId,
	): array {
		if ($this->remotePosts === null) {
			throw new MastodonRequestException(
				503,
				'timeline_not_configured',
				'Remote timeline storage is not configured.',
			);
		}

		if ($maxId !== null && $maxId !== ''
			&& (($sinceId !== null && $sinceId !== '') || ($minId !== null && $minId !== ''))
		) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$after = null;
		if ($maxId !== null && $maxId !== '') {
			$before = $this->remoteStatusCursor($actorId, $maxId);
		}
		$since = $sinceId ?? $minId;
		if ($since !== null && $since !== '') {
			$after = $this->remoteStatusCursor($actorId, $since);
		}

		$scan = max(100, $this->clamp($limit) * 4);
		$rows = $this->remotePosts->timelineForActors([$actorId], $scan, $before, $after);

		$muted = $viewerId === null
			? []
			: array_fill_keys($this->mutes?->actorIds($viewerId) ?? [], true);

		// Two passes so every boost target resolves in one bounded read
		// instead of one findPostByObjectId per boost row in the scan.
		$visible = [];
		$boostObjectIds = [];
		foreach ($rows as $remote) {
			if (!$this->remoteTimelineEntryVisible($remote, $viewerId, $muted)) {
				continue;
			}

			$visible[] = $remote;
			if ($remote->isBoost()) {
				$boostObjectIds[] = $remote->objectId;
			}
		}
		$boostObjects = $boostObjectIds === []
			? []
			: $this->remotePosts->findPostsByObjectIds($boostObjectIds);

		$jobs = [];
		$toProject = [];
		foreach ($visible as $remote) {
			if ($remote->isBoost()) {
				$object = $boostObjects[$remote->objectId] ?? null;
				if ($object === null || $object->deletedAt !== null
					|| !$this->remoteTimelineEntryVisible($object, $viewerId, $muted)
				) {
					continue;
				}

				$jobs[] = ['boost' => [$remote, $object]];
				$toProject[$object->activityId] = $object;
				continue;
			}

			$jobs[] = ['post' => $remote];
			$toProject[$remote->activityId] = $remote;
		}

		$statuses = $toProject === []
			? []
			: $this->presenter->remoteStatuses(array_values($toProject), $viewerId);

		$result = [];
		foreach ($jobs as $job) {
			if (isset($job['boost'])) {
				[$remote, $object] = $job['boost'];
				$original = $statuses[$object->activityId] ?? null;
				if ($original !== null) {
					$result[] = $this->presenter->remoteBoostStatus(
						$remote,
						$this->withRemotePoll($original, $object, $viewerId),
					);
				}
				continue;
			}

			$remote = $job['post'];
			$status = $statuses[$remote->activityId] ?? null;
			if ($status !== null) {
				$result[] = $this->withRemotePoll($status, $remote, $viewerId);
			}
		}

		return array_slice($result, 0, $this->clamp($limit));
	}

	/**
	 * Resolves a remote status id back to the stored row's pagination key for
	 * one actor's timeline. A post projects its object id, a boost projects
	 * its Announce activity id, so each id shape resolves through the lookup
	 * that owns it; the row must still belong to the timeline's actor.
	 */
	private function remoteStatusCursor(string $actorId, string $statusId): TimelineCursor
	{
		$post = $this->remotePosts?->findPostByObjectId($statusId);
		if ($post !== null && $post->actorId === $actorId && $post->deletedAt === null) {
			return new TimelineCursor($post->publishedAt, $post->activityId);
		}

		$boost = $this->remotePosts?->findByActivityId($statusId);
		if ($boost !== null && $boost->isBoost()
			&& $boost->actorId === $actorId && $boost->deletedAt === null
		) {
			return new TimelineCursor($boost->publishedAt, $boost->activityId);
		}

		throw new MastodonRequestException(404, 'not_found', 'Status cursor not found.');
	}

	/**
	 * The per-viewer read rule for one remote timeline row, plus the mute
	 * filter the list timeline applies. `$muted` maps actor ids the viewer
	 * muted; a boost is hidden when either the boosting actor or the
	 * announced author is muted.
	 *
	 * @param array<string, bool> $muted
	 */
	private function remoteTimelineEntryVisible(RemotePost $post, ?string $viewerId, array $muted): bool
	{
		$authorId = $post->objectAuthorId ?? $post->actorId;
		if ($viewerId !== null
			&& (isset($muted[$post->actorId]) || isset($muted[$authorId]))
		) {
			return false;
		}

		if ($this->remoteAccess !== null) {
			return $this->remoteAccess->viewerMayRead($post, $viewerId);
		}

		// Without the shared access policy only openly addressed audiences
		// are safe to enumerate, matching the presenter's reply-parent rule.
		return $post->audience === Visibility::Public || $post->audience === Visibility::Unlisted;
	}

	/**
	 * The public profile of one local account.
	 *
	 * The shape is deliberately the same minimal account used by statuses and
	 * notifications; profile detail fields stay host-owned. Without a local
	 * directory there is no way to tell a local id from a remote one, so the
	 * host has opted out of that check and the projection is returned for the
	 * requested id.
	 *
	 * @return array<string, mixed>
	 */
	public function account(string $accountId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($accountId);

		return $this->presenter->account($accountId);
	}

	/**
	 * Look up a local account or resolve one exact remote Mastodon handle.
	 *
	 * @return array<string, mixed>
	 */
	public function lookupAccount(string $userId, string $acct): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		$acct = trim($acct);
		if (str_starts_with($acct, '@')) {
			$acct = substr($acct, 1);
		}

		$localAccountId = $this->localAccountIdForAcct($acct);
		if ($localAccountId !== null) {
			return $this->presenter->account($localAccountId);
		}

		$handle = RemoteHandle::tryFrom($acct);
		if ($handle === null) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}
		if ($this->remoteAccountSearch === null) {
			throw new MastodonRequestException(
				503,
				'search_not_configured',
				'Remote account lookup is not configured.',
			);
		}

		try {
			$profile = $this->remoteAccountSearch->lookup($handle);
		} catch (RemoteSearchException) {
			throw new MastodonRequestException(503, 'remote_search_failed', 'Remote account lookup failed.');
		}

		if ($profile === null
			|| $this->blocks?->findByActor($userId, $profile->actorId) !== null
			|| $this->inboundBlocks?->isBlocked($userId, $profile->actorId) === true
		) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		return $this->presenter->remoteAccount($profile);
	}

	private function localAccountIdForAcct(string $acct): ?string
	{
		if (str_contains($acct, '@')) {
			$separator = strrpos($acct, '@');
			$username = substr($acct, 0, $separator);
			$domain = strtolower(substr($acct, $separator + 1));
			$instanceHost = strtolower((string) parse_url($this->presenter->baseUrl(), PHP_URL_HOST));
			if ($domain !== $instanceHost) {
				return null;
			}
			$acct = $username;
		}

		return $acct !== '' && $this->localActors?->has($acct) === true ? $acct : null;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function accountFollowers(
		string $accountId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		?string $viewerId = null,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($accountId);
		$relationships = $this->requireRelationships();

		if ($this->profiles?->profile($accountId)?->hideCollections === true && $viewerId !== $accountId) {
			return [];
		}

		return $this->accountPage(
			$relationships->followerAccountIds($accountId),
			$limit,
			$maxId,
			$sinceId,
			$minId,
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function accountFollowing(
		string $accountId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		?string $viewerId = null,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($accountId);
		$relationships = $this->requireRelationships();

		if ($this->profiles?->profile($accountId)?->hideCollections === true && $viewerId !== $accountId) {
			return [];
		}

		return $this->accountPage(
			$relationships->followingAccountIds($accountId),
			$limit,
			$maxId,
			$sinceId,
			$minId,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function status(string $postId, ?string $viewerId): array
	{
		$this->requireEnabled();
		if ($this->isRemoteObjectTarget($postId)) {
			if ($viewerId === null) {
				throw new MastodonRequestException(404, 'not_found', 'Status not found.');
			}

			$post = $this->remotePost($viewerId, $postId);
			$this->requireAiVisible($post, $viewerId);
			$interaction = $this->requireReactionService()->remoteInteractionsFor($viewerId, $post);

			return $this->remoteStatus($post, $interaction['viewer']['favourited'], $interaction['viewer']['reblogged'], $viewerId);
		}

		$boost = $this->boosts?->find($postId);
		if ($boost !== null) {
			$post = $this->visiblePost($boost->postId, $viewerId);
			$this->requireAiVisible($post, $viewerId);

			return $this->presenter->boostStatus($boost, $post, $viewerId);
		}

		$post = $this->visiblePost($postId, $viewerId);
		$this->requireAiVisible($post, $viewerId);

		return $this->presenter->status($post, $viewerId);
	}

	/**
	 * `GET {prefix}/custom_emojis` and `{prefix}/instance/custom_emojis`.
	 *
	 * The whole catalog is returned with each entry's `visible_in_picker`
	 * flag, matching Mastodon's contract: clients filter for their picker
	 * while rendering follows the shortcode wherever it is written.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function customEmojis(): array
	{
		$this->requireEnabled();

		return $this->emojis?->catalogEntries() ?? [];
	}

	/**
	 * Languages the configured translation provider advertises, in the
	 * Mastodon `translation_languages` shape. Empty when no provider exists.
	 *
	 * @return list<array{code: string, name: string}>
	 */
	public function translationLanguages(): array
	{
		$this->requireEnabled();

		return $this->translation?->languages() ?? [];
	}

	/**
	 * `POST /statuses/{id}/translate` in the Glitch-soc shape.
	 *
	 * Only local statuses are translated in this slice; remote object ids get
	 * the same 404 as an unknown status so the response reveals nothing.
	 *
	 * @return array{content: string}
	 */
	public function translateStatus(string $postId, string $targetLanguage, ?string $viewerId): array
	{
		$this->requireEnabled();
		if ($this->isRemoteObjectTarget($postId)) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		}
		if ($this->translation === null) {
			throw new MastodonRequestException(503, 'translation_unavailable', 'Translation is not configured on this instance.');
		}

		try {
			$result = $this->translation->translate($postId, $targetLanguage, $viewerId);
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		} catch (UnsupportedTranslationLanguageException $exception) {
			throw new MastodonRequestException(422, 'unsupported_language', $exception->getMessage());
		} catch (TranslationFailedException) {
			throw new MastodonRequestException(502, 'translation_failed', 'The translation provider failed.');
		} catch (TranslationUnavailableException) {
			throw new MastodonRequestException(503, 'translation_unavailable', 'Translation is not configured on this instance.');
		}

		return ['content' => $this->presenter->html($result['content'])];
	}

	/**
	 * Both statuses and their direct replies, visible to the caller.
	 *
	 * The parent chain stops at the first post the viewer cannot see, so a
	 * public reply does not disclose a private ancestor. The descendant walk
	 * uses the same visibility check and a hard bound, so a long thread cannot
	 * turn one request into an unbounded traversal.
	 *
	 * @return array{ancestors: list<array<string, mixed>>, descendants: list<array<string, mixed>>}
	 */
	public function context(string $postId, ?string $viewerId): array
	{
		$this->requireEnabled();
		$post = $this->visiblePost($postId, $viewerId);
		$this->requireAiVisible($post, $viewerId);

		$ancestors = [];
		$parentId = $post->inReplyToId;
		$seen = [$post->id => true];
		while ($parentId !== null && count($ancestors) < 20 && !isset($seen[$parentId])) {
			$parent = $this->posts->find($parentId);
			if ($parent === null || $parent->isDeleted()) {
				break;
			}

			try {
				$parent = $this->visiblePost($parentId, $viewerId);
			} catch (MastodonRequestException) {
				break;
			}

			$seen[$parentId] = true;
			array_unshift($ancestors, $parent);
			$parentId = $parent->inReplyToId;
		}

		$descendants = [];
		$queue = [$post->id];
		while ($queue !== [] && count($descendants) < 40) {
			$parentId = array_shift($queue);
			foreach (array_reverse($this->posts->repliesTo($parentId, 40)) as $reply) {
				if (isset($seen[$reply->id])) {
					continue;
				}

				try {
					$reply = $this->visiblePost($reply->id, $viewerId);
				} catch (MastodonRequestException) {
					continue;
				}

				$seen[$reply->id] = true;
				$descendants[] = $reply;
				$queue[] = $reply->id;
				if (count($descendants) >= 40) {
					break;
				}
			}
		}

		return [
			'ancestors' => $this->presenter->statuses($ancestors, $viewerId),
			'descendants' => $this->presenter->statuses($descendants, $viewerId),
		];
	}

	/**
	 * `GET /statuses/{id}/rebloggers`: the accounts that boosted a visible
	 * local status — local boosters plus remote actors whose stored Announce
	 * names this post. Boosts are public by nature (they are federated
	 * activities), so no extra audience check applies beyond the status's own
	 * visibility. Newest first, capped like every bounded collection.
	 *
	 * @return list<array<string, mixed>>
	 */
		public function statusRebloggers(
		string $postId,
		?string $viewerId,
		int $limit,
		?string $maxId = null,
		?string $sinceId = null,
		?string $minId = null,
	): array {
		$this->requireEnabled();
		$post = $this->visiblePost($postId, $viewerId);

		$entries = [];
		foreach ($this->boosts?->forPost($post->id) ?? [] as $boost) {
			$entries[] = [
				'account' => $this->presenter->account($boost->userId),
				'at' => $boost->createdAt,
			];
		}

		$objectId = $this->baseUrl() . '/api/v1/posts/' . $post->id;
		foreach ($this->remotePosts?->boostsForObject($objectId) ?? [] as $remote) {
			$entries[] = [
				'account' => $this->presenter->actorAccount($remote->actorId),
				'at' => $remote->publishedAt,
			];
		}

		usort($entries, static fn (array $a, array $b): int => $b['at'] <=> $a['at'] ?: strcmp((string) $b['account']['id'], (string) $a['account']['id']));

		$accounts = [];
		foreach ($entries as $entry) {
			$id = (string) $entry['account']['id'];
			if (!isset($accounts[$id])) {
				$accounts[$id] = $entry['account'];
			}
		}
		$accounts = array_values($accounts);

		return $this->engagementPage($accounts, $limit, $maxId, $sinceId, $minId);
	}

	/**
	 * `GET /statuses/{id}/favourited_by`: the accounts that liked a visible
	 * local status — local favourites plus remote actors whose stored inbound
	 * Like names this post. Newest first, deduplicated by account and capped
	 * like every bounded collection; only observed engagement is listed.
	 *
	 * @return list<array<string, mixed>>
	 */
		public function statusFavouriters(
		string $postId,
		?string $viewerId,
		int $limit,
		?string $maxId = null,
		?string $sinceId = null,
		?string $minId = null,
	): array {
		$this->requireEnabled();
		$post = $this->visiblePost($postId, $viewerId);
		// Scan past the page: cursors are account ids, and a page may need
		// entries past the first merged chunk when a cursor skips ahead.
		$cap = max(100, $this->clamp($limit) * 4);

		$entries = [];
		foreach ($this->favourites?->forPost($post->id, $cap) ?? [] as $favourite) {
			$entries[] = [
				'account' => $this->presenter->account($favourite->userId),
				'at' => $favourite->createdAt,
			];
		}

		foreach ($this->reactionStore?->likesForPost($post->id, $cap) ?? [] as $reaction) {
			$entries[] = [
				'account' => $this->presenter->actorAccount($reaction->subjectId),
				'at' => $reaction->createdAt,
			];
		}

		usort($entries, static fn (array $a, array $b): int => $b['at'] <=> $a['at'] ?: strcmp((string) $b['account']['id'], (string) $a['account']['id']));

		$accounts = [];
		foreach ($entries as $entry) {
			$id = (string) $entry['account']['id'];
			if (!isset($accounts[$id])) {
				$accounts[$id] = $entry['account'];
			}
		}

		return $this->engagementPage(array_values($accounts), $limit, $maxId, $sinceId, $minId);
	}

	/**
	 * Reblogs a visible local status; a repeat is idempotent.
	 *
	 * @return array<string, mixed>
	 */
	public function reblogStatus(string $userId, string $postId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		if ($this->isRemoteObjectTarget($postId)) {
			$post = $this->remotePost($userId, $postId);
			try {
				$interaction = $this->requireReactionService()->boostRemote($userId, $postId);
			} catch (ReactionException $exception) {
				throw $this->mapRemoteReactionException($exception);
			}

			return $this->remoteStatus($post, $interaction['viewer']['favourited'], $interaction['viewer']['reblogged'], $userId);
		}

		$post = $this->visiblePost($postId, $userId);

		try {
			$result = $this->requireBoostService()->boost($userId, $post->id);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		}

		return $this->presenter->boostStatus($result->boost, $post, $userId);
	}

	/**
	 * Removes the caller's reblog; an absent reblog is a successful no-op.
	 *
	 * @return array<string, mixed>
	 */
	public function unreblogStatus(string $userId, string $postId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		if ($this->isRemoteObjectTarget($postId)) {
			$post = $this->remotePost($userId, $postId);
			try {
				$interaction = $this->requireReactionService()->unboostRemote($userId, $postId);
			} catch (ReactionException $exception) {
				throw $this->mapRemoteReactionException($exception);
			}

			return $this->remoteStatus($post, $interaction['viewer']['favourited'], $interaction['viewer']['reblogged'], $userId);
		}

		$post = $this->visiblePost($postId, $userId);
		$this->requireBoostService()->unboost($userId, $post->id);

		return $this->presenter->status($post, $userId);
	}

	/**
	 * Reads one local poll, including the viewer's own choices when the host
	 * supplied an authenticated user id.
	 *
	 * @return array<string, mixed>
	 */
	public function showPoll(string $pollId, ?string $viewerId): array
	{
		$this->requireEnabled();
		if ($this->isRemotePollId($pollId)) {
			try {
				$this->requireRemotePollAccess($pollId, $viewerId);
				return $this->remoteMastodonPoll($this->requireRemotePolls()->present($pollId, $viewerId));
			} catch (RemotePollException $exception) {
				throw new MastodonRequestException($exception->status, $exception->reason, $exception->getMessage());
			}
		}

		$post = $this->pollPost($pollId, $viewerId);
		$poll = $this->presenter->poll($post, $viewerId);
		if ($poll === null) {
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}

		return $poll;
	}

	/**
	 * Records one local account's choices and returns the updated poll.
	 *
	 * A retry with the same positions is an idempotent success; a different
	 * vote from the same account is refused. The repository's primary key is
	 * the race-safe authority, while this check keeps the response friendly.
	 *
	 * @param list<int|string> $choices option positions from the Mastodon request
	 *
	 * @return array<string, mixed>
	 */
	public function votePoll(string $userId, string $pollId, array $choices): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		if ($this->isRemotePollId($pollId)) {
			$positions = [];
			foreach ($choices as $choice) {
				if (is_int($choice)) {
					$positions[] = $choice;
				} elseif (is_string($choice) && preg_match('/^\\d+$/', trim($choice)) === 1) {
					$positions[] = (int) $choice;
				} else {
					throw new MastodonRequestException(422, 'validation_failed', 'choices must contain poll option positions.');
				}
			}

			try {
				$this->requireRemotePollAccess($pollId, $userId);
				return $this->remoteMastodonPoll($this->requireRemotePolls()->vote($userId, $pollId, $positions, $this->now()));
			} catch (RemotePollException $exception) {
				throw new MastodonRequestException($exception->status, $exception->reason, $exception->getMessage());
			}
		}

		$post = $this->pollPost($pollId, $userId);
		$poll = $post->poll;
		if ($poll === null) {
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}

		if ($poll->isExpired($this->now())) {
			throw new MastodonRequestException(422, 'poll_ended', 'This poll has ended.');
		}

		$positions = $this->pollChoices($choices, $poll);
		$votes = $this->requirePollVotes();
		$existing = $this->findPollVote($votes, $post->id, $userId);
		if ($existing !== null) {
			if ($existing->positions === $positions) {
				return $this->presenter->poll($post, $userId, $existing, true) ?? [];
			}

			throw new MastodonRequestException(422, 'already_voted', 'You have already voted in this poll.');
		}

		$vote = new PollVote(
			postId: $post->id,
			userId: $userId,
			positions: $positions,
			createdAt: $this->now(),
		);

		try {
			$votes->insert($vote);
		} catch (DatabaseException $exception) {
			// Another request may have inserted the same row between the read
			// above and this insert. Return the winner for an identical retry;
			// anything else is either a real conflict or a missing table.
			$existing = $this->findPollVote($votes, $post->id, $userId);
			if ($existing !== null && $existing->positions === $positions) {
				return $this->presenter->poll($post, $userId, $existing, true) ?? [];
			}

			if ($existing !== null) {
				throw new MastodonRequestException(422, 'already_voted', 'You have already voted in this poll.');
			}

			throw new MastodonRequestException(
				503,
				'polls_not_configured',
				'Poll voting storage is not configured.',
			);
		}

		$updated = $this->posts->find($post->id);
		if ($updated === null || $updated->poll === null) {
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}

		return $this->presenter->poll($updated, $userId, $vote, true) ?? [];
	}

	/**
	 * @param list<string> $mediaIds
	 *
	 * @return array<string, mixed>
	 */
	/**
	 * @param array<string, mixed>|null $poll the raw Mastodon `poll` parameter
	 */
	public function createStatus(
		string $userId,
		string $content,
		Visibility $visibility,
		?string $spoilerText,
		array $mediaIds,
		?string $idempotencyKey,
		?array $poll = null,
		?string $inReplyToId = null,
		array $recipientIds = [],
		?string $quotedStatusId = null,
		?string $language = null,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		$pollModel = $poll === null ? null : $this->pollFromInput($poll);
		$postId = $idempotencyKey === null
			? null
			: 'mastodon-' . substr(hash('sha256', $userId . "\0" . $idempotencyKey), 0, 32);
		$command = new CreatePost(
			authorId: $userId,
			content: $content,
			visibility: $visibility,
			contentWarning: $spoilerText,
			attachmentIds: $mediaIds,
			postId: $postId,
			poll: $pollModel,
			inReplyToId: $inReplyToId,
			recipientIds: $recipientIds,
			quotedPostId: $quotedStatusId,
			language: $language,
		);

		try {
			$post = $this->postService->create($command);
		} catch (PostHeldException $exception) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'This status is waiting for moderator review.',
			);
		} catch (DatabaseException $exception) {
			// A repeated idempotency key maps to the same deterministic post id.
			// The row already exists, so return it instead of inserting a
			// duplicate; a real storage failure still propagates.
			if ($postId === null) {
				throw $exception;
			}

			$existing = $this->posts->find($postId);
			if ($existing === null) {
				throw $exception;
			}

			if ($existing->isDeleted()) {
				throw new MastodonRequestException(404, 'not_found', 'Status not found.');
			}

			if (!$command->matchesPost(
				$existing,
				$this->postService->quoteObjectIdOf($quotedStatusId),
			)) {
				throw new MastodonRequestException(
					409,
					'idempotency_conflict',
					'This Idempotency-Key was already used for a different status.',
				);
			}

			$post = $existing;
		}

		return $this->presenter->status($post, $userId);
	}

	public function deleteStatus(string $userId, string $postId): void
	{
		$this->requireEnabled();

		try {
			$this->postService->delete($userId, $postId);
		} catch (PostNotFoundException|PostAccessDeniedException) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		}
	}

	/**
	 * Edits one of the caller's statuses.
	 *
	 * Mastodon treats an edit of a status the caller cannot see as "not
	 * found", so a foreign post and a missing one share the 404. The audience
	 * is not part of a Mastodon edit; only the neutral PATCH route narrows it.
	 *
	 * @param list<string>|null $mediaIds
	 *
	 * @return array<string, mixed>
	 */
	public function updateStatus(
		string $userId,
		string $postId,
		string $content,
		bool $spoilerProvided,
		?string $spoilerText,
		?array $mediaIds,
		?string $language = null,
		bool $languageProvided = false,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		try {
			$post = $this->postService->edit($userId, $postId, new UpdatePost(
				content: $content,
				contentWarning: $spoilerText,
				contentWarningProvided: $spoilerProvided,
				attachmentIds: $mediaIds,
				language: $language,
				languageProvided: $languageProvided,
			));
		} catch (PostNotFoundException|PostAccessDeniedException) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		} catch (PostConflictException) {
			throw new MastodonRequestException(409, 'conflict', 'The status was edited concurrently.');
		}

		return $this->presenter->status($post, $userId);
	}

	/**
	 * Adds the caller's favourite to a visible local status.
	 *
	 * The repository's (user, post) key makes a repeat idempotent; a race is
	 * resolved by re-reading the winner instead of returning a storage error.
	 *
	 * @return array<string, mixed>
	 */
	public function favouriteStatus(string $userId, string $postId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		if ($this->isRemoteObjectTarget($postId)) {
			$post = $this->remotePost($userId, $postId);
			try {
				$interaction = $this->requireReactionService()->likeRemote($userId, $postId);
			} catch (ReactionException $exception) {
				throw $this->mapRemoteReactionException($exception);
			}

			return $this->remoteStatus($post, $interaction['viewer']['favourited'], $interaction['viewer']['reblogged'], $userId);
		}

		$post = $this->visiblePost($postId, $userId);
		$favourites = $this->requireFavourites();

		try {
			$favourites->insert(new Favourite(
				userId: $userId,
				postId: $post->id,
				createdAt: $this->now(),
			));
		} catch (DatabaseException $exception) {
			if (!$favourites->exists($userId, $post->id)) {
				throw $exception;
			}
		}

		if ($post->authorId !== $userId) {
			$this->notifications?->recordFavourite($post->authorId, $userId, $post->id);
		}

		return $this->presenter->status($post, $userId);
	}

	/**
	 * Removes the caller's favourite from a visible local status.
	 *
	 * Removing an absent favourite is a successful no-op, matching Mastodon's
	 * idempotent unfavourite semantics.
	 *
	 * @return array<string, mixed>
	 */
	public function unfavouriteStatus(string $userId, string $postId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		if ($this->isRemoteObjectTarget($postId)) {
			$post = $this->remotePost($userId, $postId);
			try {
				$interaction = $this->requireReactionService()->unlikeRemote($userId, $postId);
			} catch (ReactionException $exception) {
				throw $this->mapRemoteReactionException($exception);
			}

			return $this->remoteStatus($post, $interaction['viewer']['favourited'], $interaction['viewer']['reblogged'], $userId);
		}

		$post = $this->visiblePost($postId, $userId);
		$this->requireFavourites()->remove($userId, $post->id);

		return $this->presenter->status($post, $userId);
	}

	/**
	 * Adds a private bookmark for the caller.
	 *
	 * Bookmarks are not reactions: they have no public count and never create
	 * a notification. A repeated call is idempotent through the (user, post)
	 * key and returns the current status projection.
	 *
	 * @return array<string, mixed>
	 */
	public function bookmarkStatus(string $userId, string $postId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		$post = $this->visiblePost($postId, $userId);
		$bookmarks = $this->requireBookmarks();

		if (!$bookmarks->exists($userId, $post->id)) {
			try {
				$bookmarks->insert(new Bookmark(
					userId: $userId,
					postId: $post->id,
					createdAt: $this->now(),
				));
			} catch (DatabaseException $exception) {
				if (!$bookmarks->exists($userId, $post->id)) {
					throw $exception;
				}
			}
		}

		return $this->presenter->status($post, $userId);
	}

	/**
	 * Removes the caller's bookmark; an absent bookmark is a successful no-op.
	 *
	 * @return array<string, mixed>
	 */
	public function unbookmarkStatus(string $userId, string $postId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		$post = $this->visiblePost($postId, $userId);
		$this->requireBookmarks()->remove($userId, $post->id);

		return $this->presenter->status($post, $userId);
	}

	/**
	 * The caller's private bookmark timeline, newest first.
	 *
	 * Statuses that are no longer visible or were soft-deleted are omitted.
	 * The cursor is a status id that must belong to this caller's bookmarks,
	 * so it cannot be used to probe another account's private list.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function bookmarks(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$bookmarks = $this->requireBookmarks();

		[$before, $beforePostId, $after, $afterPostId] = $this->bookmarkCursor(
			$bookmarks,
			$userId,
			$maxId,
			$sinceId ?? $minId,
		);

		$bookmarkRows = $bookmarks->forUser(
			$userId,
			$this->clamp($limit),
			$before,
			$beforePostId,
			$after,
			$afterPostId,
		);
		$byId = $this->posts->findMany(array_map(
			static fn (Bookmark $bookmark): string => $bookmark->postId,
			$bookmarkRows,
		));
		$candidates = [];
		foreach ($bookmarkRows as $bookmark) {
			$post = $byId[$bookmark->postId] ?? null;
			if ($post !== null) {
				$candidates[] = $post;
			}
		}
		$posts = $this->postService->visiblePosts($candidates, $userId);

		return $this->presenter->statuses($posts, $userId);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function lists(string $userId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		return array_map(
			static fn (AccountList $list): array => $list->toArray(),
			$this->requireLists()->lists($userId),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function list(string $userId, string $listId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		return $this->listEntity($this->ownedList($userId, $listId));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function createList(
		string $userId,
		?string $title,
		?string $repliesPolicy = null,
		?bool $exclusive = null,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		return $this->listEntity($this->requireLists()->create(
			$userId,
			$title,
			$repliesPolicy,
			$exclusive,
		));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function updateList(
		string $userId,
		string $listId,
		?string $title = null,
		?string $repliesPolicy = null,
		?bool $exclusive = null,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		try {
			return $this->listEntity($this->requireLists()->update(
				$userId,
				$listId,
				$title,
				$repliesPolicy,
				$exclusive,
			));
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}
	}

	public function deleteList(string $userId, string $listId): void
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		try {
			$this->requireLists()->delete($userId, $listId);
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function listAccounts(
		string $userId,
		string $listId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		try {
			$memberIds = $this->requireLists()->memberIds($userId, $listId);
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}

		return $this->accountPage(
			$memberIds,
			$limit,
			$maxId,
			$sinceId,
			$minId,
		);
	}

	/**
	 * @param list<string> $accountIds
	 */
	public function addListAccounts(string $userId, string $listId, array $accountIds): void
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		try {
			$this->requireLists()->addMembers($userId, $listId, $accountIds);
		} catch (AccountListMemberNotEligibleException) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}
	}

	/**
	 * @param list<string> $accountIds
	 */
	public function removeListAccounts(string $userId, string $listId, array $accountIds): void
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		try {
			$this->requireLists()->removeMembers($userId, $listId, $accountIds);
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}
	}

	/**
	 * The caller's private list timeline.
	 *
	 * A list may contain local accounts, followed ActivityPub actors and
	 * followed AT Protocol identities. Its timeline is the home timeline
	 * narrowed to members: remote content still requires a currently
	 * accepted or active follow, so unfollowing removes it here too. It
	 * merges member posts and boosts, applies the same mute/block and
	 * visibility rules as the home timeline, and filters replies according
	 * to the list's `replies_policy`.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listTimeline(
		string $userId,
		string $listId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$list = $this->ownedList($userId, $listId);
		[$before, $after] = $this->listCursor($userId, $maxId, $sinceId ?? $minId);

		$preference = $this->feedPreference($userId);
		$entries = FeedDisplayFilter::entries(
			$this->listEntries($list, $userId, $this->clamp($limit), $before, $after),
			$preference?->sources ?? FeedPreference::SOURCES,
			$preference?->languages ?? [],
		);

		return $this->listStatuses($entries, $userId);
	}

	/**
	 * Stores one image through the same MediaService the core upload route uses.
	 *
	 * A client `Idempotency-Key` becomes a deterministic internal source key.
	 * `MediaService::upload()` already re-reads an attachment by source URL
	 * before writing, so a retry returns the original row and blobs without a
	 * second table. The key is scoped to the local user.
	 *
	 * @return array<string, mixed>
	 */
	public function uploadMedia(
		string $userId,
		string $bytes,
		?string $description = null,
		?string $idempotencyKey = null,
		?string $declaredMimeType = null,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$this->requireMedia();

		$sourceUrl = $idempotencyKey === null
			? null
			: 'urn:alohasocial:mastodon-media:' . hash('sha256', $userId . "\0" . $idempotencyKey);

		try {
			$attachment = $this->media->upload(
				ownerId: $userId,
				bytes: $bytes,
				altText: $description,
				declaredMimeType: $declaredMimeType,
				sourceUrl: $sourceUrl,
			);
		} catch (StorageException) {
			throw new MastodonRequestException(
				503,
				'media_storage_unavailable',
				'The media file could not be stored.',
			);
		}

		return $this->presenter->media($this->media->present($attachment));
	}

	/**
	 * Updates the description of an unattached attachment the caller owns.
	 *
	 * Mastodon only exposes metadata updates before the media is attached to a
	 * status. Keeping the same rule here means a published post cannot keep a
	 * link to an attachment whose description later changed.
	 *
	 * @return array<string, mixed>
	 */
	public function updateMedia(
		string $userId,
		string $mediaId,
		bool $hasDescription,
		?string $description,
		bool $hasFocus = false,
		?float $focusX = null,
		?float $focusY = null,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$media = $this->requireMedia();

		$attachment = $this->ownedUnattachedMedia($media, $userId, $mediaId);
		if ($hasDescription) {
			$attachment = $media->updateAltText($attachment, $description);
		}

		if ($hasFocus) {
			$attachment = $media->updateFocus($attachment, $focusX, $focusY);
		}

		return $this->presenter->media($media->present($attachment));
	}

	/**
	 * Deletes an unattached attachment the caller owns.
	 *
	 * A missing or foreign id is hidden as 404. An attached attachment is a
	 * 422 because Mastodon distinguishes that usage conflict explicitly.
	 */
	public function deleteMedia(string $userId, string $mediaId): void
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$media = $this->requireMedia();

		$attachment = $media->find($mediaId);
		if ($attachment === null || $attachment->ownerId !== $userId) {
			throw new MastodonRequestException(404, 'not_found', 'Media attachment not found.');
		}

		if ($media->isAttachedToPost($attachment)) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'Media attachment is currently used by a status.',
			);
		}

		$media->discard($attachment);
	}

	/**
	 * Follows one local account and returns the resulting relationship.
	 *
	 * A repeat is idempotent through the follower identity; the route returns
	 * the same relationship without creating a second edge.
	 *
	 * @return array<string, mixed>
	 */
	public function followAccount(string $userId, string $targetId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		if ($this->isRemoteActorTarget($targetId)) {
			$existing = $this->followingRepository?->find($userId, $targetId);
			if ($existing !== null && $existing->state !== FollowState::Rejected) {
				return $this->remoteRelationship($userId, $targetId);
			}

			$actor = $this->fetchRemoteActor($targetId);
			$following = $this->federatedFollowing ?? throw new MastodonRequestException(
				503,
				'follows_not_configured',
				'Remote following is not configured.',
			);

			try {
				$following->follow($userId, $actor->actorId, $actor->inboxUrl);
			} catch (FollowingBlockedException $exception) {
				throw new MastodonRequestException(403, 'blocked_actor', $exception->getMessage());
			} catch (FollowingNotConfiguredException $exception) {
				throw new MastodonRequestException(503, 'follows_not_configured', $exception->getMessage());
			} catch (DeliveryFailedException|DeliveryRejectedException|HttpClientException $exception) {
				throw new MastodonRequestException(502, 'delivery_failed', 'The remote inbox did not accept the Follow.');
			} catch (ValidationException $exception) {
				throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
			}

			return $this->remoteRelationship($userId, $actor->actorId);
		}

		$this->requireLocalAccount($targetId);
		$this->requireRelationships()->follow($userId, $targetId);

		return $this->requireRelationships()->relationship($userId, $targetId);
	}

	/**
	 * Removes a local follow and returns the resulting relationship.
	 *
	 * Unfollowing an absent local edge is a successful no-op, matching
	 * Mastodon's idempotent unfollow response.
	 *
	 * @return array<string, mixed>
	 */
	public function unfollowAccount(string $userId, string $targetId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		if ($this->isRemoteActorTarget($targetId)) {
			$following = $this->federatedFollowing ?? throw new MastodonRequestException(
				503,
				'follows_not_configured',
				'Remote following is not configured.',
			);
			try {
				$following->unfollow($userId, $targetId);
			} catch (FollowingNotConfiguredException $exception) {
				throw new MastodonRequestException(503, 'follows_not_configured', $exception->getMessage());
			} catch (DeliveryFailedException|DeliveryRejectedException|HttpClientException) {
				throw new MastodonRequestException(502, 'delivery_failed', 'The remote inbox did not accept the Unfollow.');
			}

			return $this->remoteRelationship($userId, $targetId);
		}

		$this->requireLocalAccount($targetId);
		$this->requireRelationships()->unfollow($userId, $targetId);

		return $this->requireRelationships()->relationship($userId, $targetId);
	}

	/**
	 * Mutes a local account or a remote actor URL and returns the relationship.
	 *
	 * The mute hides the target from the caller's home timeline. With
	 * `notifications` it also hides events caused by the target from the
	 * notification list and unread count. Repeating the call updates the same
	 * row; a duration of null means indefinite.
	 *
	 * @return array<string, mixed>
	 */
	public function muteAccount(
		string $userId,
		string $targetId,
		bool $notifications = false,
		?int $duration = null,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$targetId = trim($targetId);
		$this->requireMuteTarget($targetId);

		if ($targetId === $userId) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'You cannot mute yourself.',
			);
		}

		try {
			$this->requireMutes()->mute($userId, $targetId, $notifications, $duration);
		} catch (InvalidArgumentException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->muteRelationship($userId, $targetId);
	}

	/**
	 * Removes a mute and returns the resulting relationship.
	 *
	 * Removing an absent or expired mute is a successful no-op, matching the
	 * idempotent Mastodon unmute response.
	 *
	 * @return array<string, mixed>
	 */
	public function unmuteAccount(string $userId, string $targetId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$targetId = trim($targetId);
		$this->requireMuteTarget($targetId);
		$this->requireMutes()->unmute($userId, $targetId);

		return $this->muteRelationship($userId, $targetId);
	}

	/**
	 * The caller's active mutes as Mastodon accounts, newest first.
	 *
	 * The cursor is the account id of a mute; because Mastodon has no mute
	 * entity id, the account id is the only stable cursor a client can send.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function mutes(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$mutes = $this->requireMutes();
		[$before, $beforeActorId, $after, $afterActorId] = $this->muteCursor(
			$mutes,
			$userId,
			$maxId,
			$sinceId ?? $minId,
		);

		return array_map(
			fn (Mute $mute): array => $this->presenter->actorAccount($mute->actorId),
			$mutes->forUser(
				$userId,
				$this->clampAccountList($limit),
				$before,
				$beforeActorId,
				$after,
				$afterActorId,
			),
		);
	}

	/**
	 * `POST /accounts/{id}/block` — blocks a local account or a remote actor
	 * and returns the resulting relationship.
	 *
	 * The stored target is the actor URL, the same identity the native block
	 * API and inbound Block activities use, so a local account blocks through
	 * the exact row its relationship projection already reads. Repeating the
	 * call is idempotent through {@see BlockService}; a self-block is a
	 * validation error like Mastodon's.
	 *
	 * @return array<string, mixed>
	 */
	public function blockAccount(string $userId, string $targetId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$targetId = $this->requireBlockTarget($targetId);
		$actorUrl = $this->blockActorUrl($targetId);

		// The account id and its own actor URL name the same account; both
		// forms of a self-block are the validation error Mastodon answers.
		$base = $this->baseUrl();
		if ($targetId === $userId
			|| ($base !== '' && $actorUrl === $base . '/@' . rawurlencode($userId))
		) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'You cannot block yourself.',
			);
		}

		try {
			$this->requireBlockService()->block(new BlockActor($userId, $actorUrl));
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->accountRelationship($userId, $targetId);
	}

	/**
	 * `POST /accounts/{id}/unblock` — removes the caller's block. Unblocking
	 * an absent block is a successful no-op, matching Mastodon's idempotent
	 * unblock response.
	 *
	 * @return array<string, mixed>
	 */
	public function unblockAccount(string $userId, string $targetId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$targetId = $this->requireBlockTarget($targetId);

		$block = $this->requireBlocks()->findByActor($userId, $this->blockActorUrl($targetId));
		if ($block !== null) {
			$this->requireBlockService()->unblock($userId, $block->id);
		}

		return $this->accountRelationship($userId, $targetId);
	}

	/**
	 * `GET /blocks` — the caller's blocked accounts as Mastodon account
	 * entities, newest first.
	 *
	 * The cursor is the blocked account's id: a remote actor id is its actor
	 * URL, which is also the stored block target; a local account id resolves
	 * to the same actor URL the block row carries.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function blocks(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		if ($maxId !== null && $maxId !== ''
			&& (($sinceId !== null && $sinceId !== '') || ($minId !== null && $minId !== ''))
		) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforeActor = null;
		if ($maxId !== null && $maxId !== '') {
			[$before, $beforeActor] = $this->blockCursor($userId, $maxId);
		}

		$after = null;
		$afterActor = null;
		$since = $sinceId ?? $minId;
		if ($since !== null && $since !== '') {
			[$after, $afterActor] = $this->blockCursor($userId, $since);
		}

		return array_map(
			fn (\AlohaSocial\Core\Domain\Federation\Block $block): array
				=> $this->presenter->actorAccount($block->actorId),
			$this->requireBlocks()->blocks(
				$userId,
				$this->clampAccountList($limit),
				$before,
				$beforeActor,
				$after,
				$afterActor,
			),
		);
	}

	/**
	 * `PUT /accounts/update_credentials` — updates the signed-in account's
	 * public profile fields and returns the account entity.
	 *
	 * Accepted fields are `display_name`, `note` (stored as the plain-text
	 * profile summary), `avatar` and `header` (owned media attachment ids,
	 * resolved to their absolute URLs). Profile data is host-owned: the write
	 * goes through the {@see LocalActorProfileWriter} port, and a host that
	 * does not implement it answers `503 profile_writes_not_configured`
	 * instead of pretending the edit persisted. When the shared profile
	 * update service is wired, a signed `Update(Person)` is queued for the
	 * account's followers.
	 *
	 * @param array<string, mixed> $fields
	 *
	 * @return array<string, mixed>
	 */
	public function updateCredentials(string $userId, array $fields): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$writer = $this->profileWriter ?? throw new MastodonRequestException(
			503,
			'profile_writes_not_configured',
			'Profile updates are not configured on this host.',
		);

		$current = $this->profiles?->profile($userId);

		$displayName = $current?->displayName ?? $userId;
		if (array_key_exists('display_name', $fields)) {
			$provided = $fields['display_name'];
			if (!is_string($provided)) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'display_name must be a string.',
				);
			}

			$provided = trim($provided);
			if ($provided !== '') {
				$displayName = $provided;
			}
		}

		$summary = $current?->summary ?? '';
		if (array_key_exists('note', $fields)) {
			$note = $fields['note'];
			if (!is_string($note)) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'note must be a string.',
				);
			}

			// The stored summary is plain text; the account projection escapes
			// it again, so incoming Mastodon HTML is reduced to its text.
			$summary = trim(html_entity_decode(strip_tags($note), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		}

		$avatarUrl = $current?->avatarUrl;
		if (array_key_exists('avatar', $fields)) {
			$avatarUrl = $this->credentialMediaUrl($userId, $fields['avatar']);
		}

		$headerUrl = $current?->headerUrl;
		if (array_key_exists('header', $fields)) {
			$headerUrl = $this->credentialMediaUrl($userId, $fields['header']);
		}

		try {
			$writer->save(new LocalActorProfile(
				userId: $userId,
				displayName: $displayName,
				summary: $summary,
				avatarUrl: $avatarUrl,
				headerUrl: $headerUrl,
				attachmentUrls: $current?->attachmentUrls ?? [],
				fields: $current?->fields ?? [],
				locked: $current?->locked ?? false,
				hideCollections: $current?->hideCollections ?? false,
				updatedAt: $this->now(),
				createdAt: $current?->createdAt,
			));
		} catch (InvalidArgumentException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		$this->profileUpdates?->publish($userId);

		return $this->presenter->account($userId);
	}

	/**
	 * Resolves one `avatar`/`header` media id to the absolute URL the profile
	 * projection requires. The attachment must belong to the caller; a
	 * missing or foreign id is the same 404 Mastodon answers for unknown
	 * media.
	 */
	private function credentialMediaUrl(string $userId, mixed $mediaId): string
	{
		if (!is_string($mediaId) || trim($mediaId) === '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'The media id must be a non-empty string.',
			);
		}

		$media = $this->requireMedia();
		$attachment = $media->find(trim($mediaId));
		if ($attachment === null || $attachment->ownerId !== $userId) {
			throw new MastodonRequestException(404, 'not_found', 'Media attachment not found.');
		}

		if (!in_array($attachment->mimeType, Attachment::IMAGE_MIME_TYPES, true)) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'Profile media must be an image attachment.',
			);
		}

		return (string) ($media->present($attachment)['url'] ?? '');
	}

	/**
	 * The actor URL a Mastodon account id blocks under. A local account id
	 * maps to its ActivityPub actor URL — the identity block rows and the
	 * relationship projection share — while a remote account id already is
	 * the actor URL.
	 */
	private function blockActorUrl(string $targetId): string
	{
		if ($this->isRemoteActorTarget($targetId)) {
			return $targetId;
		}

		$base = $this->baseUrl();
		if ($base === '') {
			throw new MastodonRequestException(
				503,
				'instance_not_configured',
				'The instance URL is not configured.',
			);
		}

		return $base . '/@' . rawurlencode($targetId);
	}

	/**
	 * Accepts a local account id or an absolute remote actor URL for the
	 * block routes, with the same unknown-target rule as account notes.
	 */
	private function requireBlockTarget(string $targetId): string
	{
		return $this->requireAccountTarget($targetId);
	}

	/**
	 * Resolves a `GET /blocks` account-id cursor to the stored block's
	 * (blocked_at, actor id) pair.
	 *
	 * @return array{0: \DateTimeImmutable, 1: string}
	 */
	private function blockCursor(string $userId, string $accountId): array
	{
		$block = $this->requireBlocks()->findByActor($userId, $this->blockActorUrl($accountId));
		if ($block === null) {
			throw new MastodonRequestException(404, 'not_found', 'Block cursor not found.');
		}

		return [$block->blockedAt, $block->actorId];
	}

	private function requireBlockService(): BlockService
	{
		if ($this->blockService === null) {
			throw new MastodonRequestException(
				503,
				'blocks_not_configured',
				'Block storage is not configured.',
			);
		}

		return $this->blockService;
	}

	private function requireBlocks(): BlockRepository
	{
		if ($this->blocks === null) {
			throw new MastodonRequestException(
				503,
				'blocks_not_configured',
				'Block storage is not configured.',
			);
		}

		return $this->blocks;
	}

	/**
	 * @param list<string> $targetIds
	 *
	 * @return list<array<string, mixed>>
	 */
	public function relationships(string $userId, array $targetIds): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		return array_map(function (string $targetId) use ($userId): array {
			if ($this->isRemoteActorTarget($targetId)) {
				return $this->remoteRelationship($userId, $targetId);
			}

			$this->requireLocalAccount($targetId);
			return $this->requireRelationships()->relationship($userId, $targetId);
		}, $targetIds);
	}

	/**
	 * The pending inbound Follow inbox in Mastodon's account-array shape.
	 * Mastodon account IDs are cursors; the repository cursor uses the internal
	 * row id as a stable tie-break for requests with the same timestamp.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function followRequests(string $userId, int $limit, ?string $maxId, ?string $sinceId, ?string $minId = null): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$requests = $this->requireFollowRequests();
		$since = $sinceId !== null && $sinceId !== '' ? $sinceId : ($minId !== null && $minId !== '' ? $minId : null);
		try {
			$pending = $requests->pendingBetweenActors(
				$userId,
				$this->clampAccountList($limit),
				$maxId,
				$since,
			);
		} catch (PendingFollowCursorUnavailableException $exception) {
			throw new MastodonRequestException(
				503,
				'follow_request_pagination_unavailable',
				$exception->getMessage(),
			);
		}

		return array_map(
			fn (Follower $follower): array => $this->presenter->actorAccount($follower->actorId),
			$pending,
		);
	}

	/** @return array<string, mixed> */
	public function authorizeFollowRequest(string $userId, string $accountId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		try {
			$follower = $this->requireFollowRequests()->acceptActor($userId, $accountId);
		} catch (FollowRequestNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Follow request not found.');
		}

		return $this->remoteRelationship($userId, $follower->actorId);
	}

	/** @return array<string, mixed> */
	public function rejectFollowRequest(string $userId, string $accountId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		try {
			$follower = $this->requireFollowRequests()->rejectActor($userId, $accountId);
		} catch (FollowRequestNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Follow request not found.');
		}

		return $this->remoteRelationship($userId, $follower->actorId);
	}

	/**
	 * @param list<string> $types
	 * @param list<string> $excludeTypes
	 *
	 * @return list<array<string, mixed>>
	 */
	public function notifications(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		array $types = [],
		array $excludeTypes = [],
		?string $accountId = null,
	): array {
		$notifications = $this->fetchNotifications($userId, $limit, $maxId, $sinceId, $minId, $types, $excludeTypes, $accountId);
		// Local target posts load in one bounded read for the whole page
		// instead of one find per notification; remote targets keep their
		// per-item resolution (visibility + interactions are per-post).
		$postIds = [];
		foreach ($notifications as $notification) {
			if ($notification->postId !== null && $notification->postId !== '') {
				$postIds[$notification->postId] = true;
			}
		}
		$localById = $postIds === [] ? [] : $this->posts->findMany(array_keys($postIds));

		return array_map(
			fn (Notification $notification): array => $this->presentNotification(
				$notification,
				$userId,
				$localById[$notification->postId ?? ''] ?? null,
				true,
			),
			$notifications,
		);
	}

	/**
	 * Mastodon API v2 grouped notifications over a single page.
	 *
	 * Groups are derived from stored rows rather than a persisted group key:
	 * favourite/reblog notifications group by target post and twelve-hour
	 * bucket, follows group together per bucket, everything else stays
	 * ungrouped. Counts and sample accounts cover only the fetched page, so a
	 * group spanning a page boundary reports a lower bound.
	 *
	 * @return array{accounts: array<int, array<string, mixed>>, partial_accounts: array<int, array<string, mixed>>, statuses: array<int, array<string, mixed>>, notification_groups: array<int, array<string, mixed>>}
	 */
	public function groupedNotifications(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		array $types = [],
		array $excludeTypes = [],
		string $expandAccounts = 'all',
		array $groupedTypes = [],
		?string &$oldestNotificationId = null,
		?string $accountId = null,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		$notifications = $this->fetchNotifications(
			$userId,
			$limit,
			$maxId,
			$sinceId,
			$minId,
			$types,
			$excludeTypes,
			$accountId,
		);
		$oldestNotificationId = $notifications === [] ? null : $notifications[array_key_last($notifications)]->id;
		$groupableTypes = $this->notificationTypes($groupedTypes);

		$groups = [];
		foreach ($notifications as $notification) {
			$groups[$this->notificationGroupKey($notification, $groupableTypes)][] = $notification;
		}

		return $this->groupedEnvelope($groups, $userId, $expandAccounts);
	}

	/**
	 * One grouped-notifications envelope for an explicit set of groups.
	 *
	 * @param array<string, list<Notification>> $groups insertion-ordered,
	 *        each value newest first
	 *
	 * @return array{accounts: array<int, array<string, mixed>>, partial_accounts: array<int, array<string, mixed>>, statuses: array<int, array<string, mixed>>, notification_groups: array<int, array<string, mixed>>}
	 */
	private function groupedEnvelope(array $groups, string $userId, string $expandAccounts): array
	{
		$envelope = [
			'accounts' => [],
			'partial_accounts' => [],
			'statuses' => [],
			'notification_groups' => [],
		];
		if ($groups === []) {
			return $envelope;
		}

		$statusEntities = [];
		$sampleActorIds = [];
		foreach ($groups as $key => $members) {
			$newest = $members[0];
			$sampleIds = [];
			foreach ($members as $member) {
				if (in_array($member->actorId, $sampleIds, true)) {
					continue;
				}
				$sampleIds[] = $member->actorId;
				if (count($sampleIds) >= 8) {
					break;
				}
			}
			foreach ($sampleIds as $actorId) {
				$sampleActorIds[$actorId] = true;
			}

			$group = [
				'group_key' => $key,
				'notifications_count' => count($members),
				'type' => $newest->type->value,
				'most_recent_notification_id' => $newest->id,
				'page_min_id' => $members[count($members) - 1]->id,
				'page_max_id' => $newest->id,
				'latest_page_notification_at' => $newest->createdAt->format('Y-m-d\TH:i:s.000\Z'),
				'sample_account_ids' => $sampleIds,
			];
			if ($newest->postId !== null
				&& in_array($newest->type, [NotificationType::Favourite, NotificationType::Reblog, NotificationType::Mention], true)
			) {
				$group['status_id'] = $newest->postId;
				$status = $this->notificationStatusEntity($newest, $userId);
				if ($status !== null) {
					$statusEntities[$status['id'] ?? $newest->postId] = $status;
				}
			}
			$envelope['notification_groups'][] = $group;
		}

		$envelope['statuses'] = array_values($statusEntities);

		if ($expandAccounts === 'partial_avatars') {
			$primary = [];
			$secondary = [];
			foreach ($envelope['notification_groups'] as $group) {
				$first = $group['sample_account_ids'][0] ?? null;
				if ($first !== null) {
					$primary[$first] = true;
				}
				foreach (array_slice($group['sample_account_ids'], 1) as $actorId) {
					$secondary[$actorId] = true;
				}
			}
			foreach (array_keys($primary) as $actorId) {
				$envelope['accounts'][] = $this->partialAccount($this->presenter->actorAccount($actorId));
			}
			foreach (array_keys($secondary) as $actorId) {
				if (!isset($primary[$actorId])) {
					$envelope['partial_accounts'][] = $this->partialAccount($this->presenter->actorAccount($actorId));
				}
			}
		} else {
			foreach (array_keys($sampleActorIds) as $actorId) {
				$envelope['accounts'][] = $this->presenter->actorAccount($actorId);
			}
		}

		return $envelope;
	}

	/**
	 * @return array<int, Notification>
	 */
	private function fetchNotifications(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		array $types,
		array $excludeTypes,
		?string $accountId = null,
	): array {
		$service = $this->requireNotifications();
		try {
			[$before, $beforeId, $after, $afterId] = $this->notificationCursor(
				$service,
				$userId,
				$maxId,
				$sinceId ?? $minId,
			);
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}

		$include = $this->notificationTypes($types);
		if ($types !== [] && $include === []) {
			return [];
		}

		try {
			return $service->listFor(
				$userId,
				$this->clamp($limit),
				$before,
				$beforeId,
				$after,
				$afterId,
				$include,
				$this->notificationTypes($excludeTypes),
				$this->mutes?->notificationActorIds($userId) ?? [],
				$accountId === '' ? null : $accountId,
			);
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}
	}

	private function notificationGroupKey(Notification $notification, array $groupableTypes = []): string
	{
		$type = $notification->type;
		$bucket = intdiv($notification->createdAt->getTimestamp(), 12 * 3600);
		$groupable = $groupableTypes === []
			? [NotificationType::Favourite, NotificationType::Reblog, NotificationType::Follow]
			: $groupableTypes;
		if (($type === NotificationType::Favourite || $type === NotificationType::Reblog)
			&& $notification->postId !== null
			&& in_array($type, $groupable, true)
		) {
			return $type->value . '-' . $notification->postId . '-' . $bucket;
		}
		if ($type === NotificationType::Follow && in_array($type, $groupable, true)) {
			return 'follow-' . $bucket;
		}

		return 'ungrouped-' . $notification->id;
	}

	/**
	 * @param array<string, mixed> $account
	 * @return array<string, mixed>
	 */
	private function partialAccount(array $account): array
	{
		return [
			'id' => $account['id'] ?? '',
			'acct' => $account['acct'] ?? '',
			'locked' => $account['locked'] ?? false,
			'bot' => $account['bot'] ?? false,
			'url' => $account['url'] ?? '',
			'avatar' => $account['avatar'] ?? '',
			'avatar_static' => $account['avatar_static'] ?? ($account['avatar'] ?? ''),
			'avatar_description' => $account['avatar_description'] ?? null,
		];
	}

	/**
	 * The Mastodon marker feeds this instance understands. The names double
	 * as the native feed-marker names: `home` anchors on the last seen
	 * status, `notifications` on the last read notification id, and
	 * `favourites` is accepted for client compatibility even though no
	 * favourites timeline exists here.
	 */
	private const MARKER_FEEDS = ['home', 'notifications', 'favourites'];

	/**
	 * `GET /markers`: every supported feed's read anchor. Unset feeds
	 * report a null `last_read_id`, matching the reference shape.
	 *
	 * @return array<string, array{last_read_id: ?string}>
	 */
	public function markers(string $userId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$service = $this->requireFeedMarkers();

		$result = [];
		foreach (self::MARKER_FEEDS as $feed) {
			$marker = $service->marker($userId, $feed);
			$result[$feed] = ['last_read_id' => $marker?->anchorPostId];
		}

		return $result;
	}

	/**
	 * `PUT /markers`: advance or clear the read anchors named in the body.
	 *
	 * The body is the Mastodon shape — a map of feed name to
	 * `{last_read_id}`. A null id clears the marker; unknown feed keys are
	 * ignored so newer clients stay compatible. Anchors only move forward,
	 * so a client rewinding a feed sees the stored position, not its own.
	 *
	 * @param array<string, mixed> $body
	 *
	 * @return array<string, array{last_read_id: ?string}>
	 */
	public function updateMarkers(string $userId, array $body): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$service = $this->requireFeedMarkers();
		$now = Time::toSecondPrecision(($this->clock ?? new SystemClock())->now());

		foreach (self::MARKER_FEEDS as $feed) {
			if (!array_key_exists($feed, $body)) {
				continue;
			}

			$value = $body[$feed];
			if (!is_array($value)) {
				throw new MastodonRequestException(422, 'validation_failed', 'Each marker feed needs an object with last_read_id.');
			}

			$lastReadId = $value['last_read_id'] ?? null;
			if ($lastReadId === null) {
				$service->reset($userId, $feed);
				continue;
			}

			if (!is_string($lastReadId) || $lastReadId === ''
				|| strlen($lastReadId) > FeedMarker::MAX_POST_ID_LENGTH
			) {
				throw new MastodonRequestException(422, 'validation_failed', 'last_read_id must be a non-empty string.');
			}

			$service->advance($userId, $feed, $lastReadId, $now);
		}

		return $this->markers($userId);
	}

	/**
	 * Projects one recipient-owned notification without paging through the
	 * newest notification list. Streaming hosts use this for durable event
	 * replay, where the notification may be older than a normal page.
	 *
	 * @return array<string, mixed>|null
	 */
	public function notificationById(string $userId, string $id): ?array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		try {
			$notification = $service->find($id);
			$mutedActors = $this->mutes?->notificationActorIds($userId) ?? [];
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}

		if ($notification === null
			|| $notification->recipientId !== $userId
			|| !$notification->isVisible()
			|| $notification->isRead()
			|| in_array($notification->actorId, $mutedActors, true)
		) {
			return null;
		}

		return $this->presentNotification($notification, $userId);
	}

	/** @return array<string, mixed> */
	private function presentNotification(Notification $notification, string $userId, ?Post $localStatus = null, bool $localResolved = false): array
	{
		return $this->presenter->notification(
			$notification,
			$this->notificationStatus($notification, $userId, $localStatus, $localResolved),
		);
	}

	/**
	 * The status projection attached to a notification, or null when the
	 * target is gone or not visible to the recipient.
	 *
	 * @return Post|array<string, mixed>|null
	 */
	private function notificationStatus(Notification $notification, string $userId, ?Post $localStatus = null, bool $localResolved = false): Post|array|null
	{
		$status = $localResolved
			? $localStatus
			: ($notification->postId === null ? null : $this->posts->find($notification->postId));
		if ($status?->isDeleted() === true) {
			$status = null;
		}
		if ($status === null && $notification->postId !== null && $this->remotePosts !== null) {
			$remote = $this->remotePosts->findPostByObjectId($notification->postId);
			if ($remote !== null && $remote->deletedAt === null) {
				try {
					$remote = $this->remotePost($userId, $remote->objectId);
					$interactions = $this->reactions?->remoteInteractionsFor($userId, $remote);
					$status = $this->remoteStatus(
						$remote,
						($interactions['viewer']['favourited'] ?? false) === true,
						($interactions['viewer']['reblogged'] ?? false) === true,
						$userId,
					);
				} catch (MastodonRequestException) {
					// A notification never grants access to a private or unfollowed
					// remote status; keep the event but omit its status projection.
				}
			}
		}

		return $status;
	}

	/**
	 * The presented status entity for the grouped-notifications envelope.
	 *
	 * @return array<string, mixed>|null
	 */
	private function notificationStatusEntity(Notification $notification, string $userId): ?array
	{
		$status = $this->notificationStatus($notification, $userId);
		if (is_array($status)) {
			return $status;
		}
		if ($status === null) {
			return null;
		}

		return $this->presenter->status($status, $userId);
	}

	/**
	 * Dismisses one notification by setting its durable read marker.
	 *
	 * The id is scoped to the caller. A missing or foreign id is a 404; a
	 * repeat dismiss of the caller's already-read row is a successful no-op.
	 */
	public function dismissNotification(string $userId, string $id): void
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		try {
			if (!$service->markRead($userId, $id, $this->now())) {
				throw new MastodonRequestException(404, 'not_found', 'Notification not found.');
			}
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}
	}

	/**
	 * Marks every unread notification of the caller as read.
	 *
	 * Repeating clear is a successful no-op. New notifications recorded after
	 * the clear are unread again because they are new rows.
	 */
	public function clearNotifications(string $userId): void
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		try {
			$service->markAllRead($userId, $this->now());
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}
	}

	/**
	 * Returns the capped unread count with the same local filters as the list.
	 *
	 * @param list<string> $types
	 * @param list<string> $excludeTypes
	 */
	public function notificationUnreadCount(
		string $userId,
		int $limit,
		array $types = [],
		array $excludeTypes = [],
		?string $accountId = null,
	): int {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		$include = $this->notificationTypes($types);
		if ($types !== [] && $include === []) {
			return 0;
		}

		try {
			$count = $service->unreadCount(
				$userId,
				$accountId === '' ? null : $accountId,
				$include,
				$this->notificationTypes($excludeTypes),
				$this->mutes?->notificationActorIds($userId) ?? [],
			);
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}

		return min(max(1, $limit), $count);
	}

	/**
	 * Mastodon API v2 grouped unread count.
	 *
	 * Counts distinct derived group keys over the newest unread notifications,
	 * bounded by `limit` like the reference API (default 100, max 1000). The
	 * count is a lower bound when more unread notifications exist than the
	 * bound, matching how the reference paginates groups by id range.
	 *
	 * @param list<string> $groupedTypes
	 * @param list<string> $types
	 * @param list<string> $excludeTypes
	 */
	public function groupedNotificationUnreadCount(
		string $userId,
		int $limit,
		array $groupedTypes = [],
		array $types = [],
		array $excludeTypes = [],
		?string $accountId = null,
	): int {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		$include = $this->notificationTypes($types);
		if ($types !== [] && $include === []) {
			return 0;
		}

		try {
			$notifications = $service->listFor(
				$userId,
				max(1, min(1000, $limit)),
				null,
				null,
				null,
				null,
				$include,
				$this->notificationTypes($excludeTypes),
				$this->mutes?->notificationActorIds($userId) ?? [],
				$accountId === '' ? null : $accountId,
			);
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}

		$groupableTypes = $this->notificationTypes($groupedTypes);
		$keys = [];
		foreach ($notifications as $notification) {
			$keys[$this->notificationGroupKey($notification, $groupableTypes)] = true;
		}

		return count($keys);
	}

	/**
	 * One group of the Mastodon v2 notifications API by its derived key.
	 *
	 * Group keys are not persisted, so resolving one walks the newest unread
	 * pages (bounded by GROUPED_KEY_SCAN_PAGES) and recomputes the derived
	 * key for every row. Aggregates cover the scanned rows only.
	 *
	 * @return array{accounts: array<int, array<string, mixed>>, partial_accounts: array<int, array<string, mixed>>, statuses: array<int, array<string, mixed>>, notification_groups: array<int, array<string, mixed>>}|null
	 */
	public function groupedNotification(
		string $userId,
		string $groupKey,
		string $expandAccounts = 'all',
	): ?array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		$members = $this->groupedKeyMembers($userId, $groupKey, $service);
		if ($members === null) {
			return null;
		}

		$envelope = $this->groupedEnvelope([$groupKey => $members], $userId, $expandAccounts);

		return $envelope['notification_groups'] === [] ? null : $envelope;
	}

	/**
	 * Dismisses every unread notification belonging to one derived group key.
	 *
	 * Like the reference `destroy_all`, an unknown or empty group is a
	 * successful no-op rather than a 404.
	 */
	public function dismissGroupedNotification(string $userId, string $groupKey): void
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$service = $this->requireNotifications();

		$members = $this->groupedKeyMembers($userId, $groupKey, $service);
		if ($members === null) {
			return;
		}

		try {
			foreach ($members as $member) {
				$service->markRead($userId, $member->id, $this->now());
			}
		} catch (DatabaseException) {
			throw new MastodonRequestException(
				503,
				'notifications_unavailable',
				'Notification storage is not available.',
			);
		}
	}

	/**
	 * @return list<Notification>|null null when the key resolves to no
	 *         notification of this recipient
	 */
	private function groupedKeyMembers(
		string $userId,
		string $groupKey,
		NotificationService $service,
	): ?array {
		$muted = $this->mutes?->notificationActorIds($userId) ?? [];

		if (str_starts_with($groupKey, 'ungrouped-')) {
			$notification = $service->find(substr($groupKey, strlen('ungrouped-')));
			if ($notification === null
				|| $notification->recipientId !== $userId
				|| $notification->isRead()
				|| !$notification->isVisible()
				|| in_array($notification->actorId, $muted, true)
			) {
				return null;
			}

			return [$notification];
		}

		$members = [];
		$before = null;
		$beforeId = null;
		for ($page = 0; $page < self::GROUPED_KEY_SCAN_PAGES; $page++) {
			try {
				$rows = $service->listFor(
					$userId,
					self::GROUPED_KEY_SCAN_PAGE,
					$before,
					$beforeId,
					null,
					null,
					[],
					[],
					$muted,
				);
			} catch (DatabaseException) {
				throw new MastodonRequestException(
					503,
					'notifications_unavailable',
					'Notification storage is not available.',
				);
			}
			if ($rows === []) {
				break;
			}
			foreach ($rows as $notification) {
				if ($this->notificationGroupKey($notification) === $groupKey) {
					$members[] = $notification;
				}
			}
			if (count($rows) < self::GROUPED_KEY_SCAN_PAGE) {
				break;
			}
			$last = $rows[array_key_last($rows)];
			$before = $last->createdAt;
			$beforeId = $last->id;
		}

		return $members === [] ? null : $members;
	}

	/**
	 * Mastodon v2 search shape.
	 *
	 * Status and account matches come from the host's local search ports;
	 * `account_id` narrows the status collection to one author, `following`
	 * narrows both collections to followed local accounts, and `resolve` on a
	 * first page may fetch one exact remote account handle or import one
	 * remote status URL through the bounded host ports. The neutral
	 * {@see SearchService} reads a different index for the core `/search`
	 * route; this method deliberately stays on the Mastodon ports so a host
	 * without a search index keeps working.
	 *
	 * @return array{accounts: list<array<string, mixed>>, statuses: list<array<string, mixed>>, hashtags: list<never>}
	 */
	public function search(
		string $userId,
		string $query,
		?string $type,
		int $limit,
		int $offset,
		bool $following,
		bool $resolve = false,
		?string $accountId = null,
	): array {
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		$query = trim($query);
		if ($query === '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'The search query is required.',
			);
		}

		$type = $type === null ? null : strtolower(trim($type));
		if ($type === '') {
			$type = null;
		}
		if ($type !== null && !in_array($type, self::SEARCH_TYPES, true)) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'Invalid search type.',
			);
		}

		$limit = $this->clamp($limit);
		$offset = max(0, min(self::MAX_SEARCH_OFFSET, $offset));
		$accountId = $accountId === null ? null : trim($accountId);
		if ($accountId === '') {
			$accountId = null;
		}

		$hidden = $this->searchHiddenAuthors($userId);
		$hiddenDomains = $this->hiddenDomains?->domainsFor($userId) ?? [];

		$remoteHandle = $resolve && $offset === 0 && ($type === null || $type === 'accounts')
			? RemoteHandle::tryFrom($query)
			: null;
		$resolvedRemoteAccount = null;
		if ($remoteHandle !== null) {
			if ($this->remoteAccountSearch === null) {
				throw new MastodonRequestException(
					503,
					'search_not_configured',
					'Remote account search is not configured.',
				);
			}

			try {
				$profile = $this->remoteAccountSearch->lookup($remoteHandle);
			} catch (RemoteSearchException) {
				throw new MastodonRequestException(
					503,
					'remote_search_failed',
					'Remote account lookup failed.',
				);
			}

			if ($profile !== null
				&& (!$following || $this->followingRepository?->find($userId, $profile->actorId)?->state === FollowState::Accepted)
				&& $this->blocks?->findByActor($userId, $profile->actorId) === null
				&& $this->inboundBlocks?->isBlocked($userId, $profile->actorId) !== true
				&& !DomainHides::actorIsHidden($hiddenDomains, $profile->actorId)
			) {
				$resolvedRemoteAccount = $this->presenter->remoteAccount($profile);
			}
		}

		$resolvedStatus = null;
		if ($resolve && $offset === 0 && ($type === null || $type === 'statuses')) {
			$resolvedStatus = $this->resolveStatusUrl($query, $userId);
			// account_id scopes every returned status, resolved ones included,
			// and a personally hidden domain never surfaces through resolve.
			if ($resolvedStatus !== null) {
				$resolvedAuthor = (string) ($resolvedStatus['account']['id'] ?? '');
				if (($accountId !== null && $resolvedAuthor !== $accountId)
					|| DomainHides::actorIsHidden($hiddenDomains, $resolvedAuthor)
				) {
					$resolvedStatus = null;
				}
			}
		}

		$allowedAuthors = null;
		if ($following) {
			if ($this->relationships === null) {
				throw new MastodonRequestException(
					503,
					'search_not_configured',
					'Local following search is not configured.',
				);
			}

			$allowedAuthors = $this->relationships->localFollowingUserIds($userId);
		}

		$accounts = [];
		$statuses = [];
		$hashtags = [];

		if (($type === null || $type === 'hashtags') && $this->trends !== null) {
			$since = $this->now()->modify('-7 days');
			foreach ($this->trends->top($since, $limit, $query) as $trend) {
				$hashtags[] = [
					'name' => $trend->hashtag,
					'url' => $this->baseUrl() . '/tags/' . rawurlencode($trend->hashtag),
					'history' => [],
				];
			}
		}

		if ($type === null || $type === 'accounts') {
			if ($this->searchActors === null && $resolvedRemoteAccount === null) {
				throw new MastodonRequestException(
					503,
					'search_not_configured',
					'Local account search is not configured.',
				);
			}

			$localAccounts = $this->searchActors === null
				? []
				: array_map(
					fn (string $accountId): array => $this->presenter->account($accountId),
					array_values(array_filter(
						$this->searchActors->search($query, $limit, $offset, $allowedAuthors),
						static fn (string $id): bool => !isset($hidden['blocked'][$id]),
					)),
				);
			$accounts = $resolvedRemoteAccount !== null && $offset === 0
				? array_slice([$resolvedRemoteAccount, ...$localAccounts], 0, $limit)
				: array_slice($localAccounts, 0, $limit);
		}

		if ($type === null || $type === 'statuses') {
			if ($this->searchPosts === null) {
				throw new MastodonRequestException(
					503,
					'search_not_configured',
					'Local status search is not configured.',
				);
			}

			// account_id narrows the status collection to one author; combined
			// with following=true the author must also be followed.
			$statusAuthors = $allowedAuthors;
			if ($accountId !== null) {
				$statusAuthors = $allowedAuthors === null
					? [$accountId]
					: (in_array($accountId, $allowedAuthors, true) ? [$accountId] : []);
			}

			$posts = $statusAuthors === []
				? []
				: $this->searchPosts->search($query, $limit, $offset, $statusAuthors);
			$posts = array_values(array_filter(
				$posts,
				static fn (Post $post): bool => !isset($hidden['blocked'][$post->authorId])
					&& !isset($hidden['muted'][$post->authorId]),
			));
			$statuses = $this->presenter->statuses(
				$this->withoutHiddenDomains($posts, $userId),
				$userId,
			);
		}

		if ($resolvedStatus !== null) {
			$statuses = array_slice([$resolvedStatus, ...$statuses], 0, $limit);
		}

		return [
			'accounts' => $accounts,
			'statuses' => $statuses,
			'hashtags' => $hashtags,
		];
	}

	/**
	 * `GET /trends/tags` — top hashtags over the last seven days with their
	 * per-day uses and distinct-author counts.
	 *
	 * @return list<array{name: string, url: string, history: list<array{day: string, accounts: int, uses: int}>}>
	 */
	public function trendsTags(int $limit): array
	{
		if ($this->trends === null) {
			return [];
		}

		$tags = [];
		foreach ($this->trends->daily($this->now()->modify('-7 days'), $limit) as $trend) {
			$tags[] = [
				'name' => $trend['hashtag'],
				'url' => $this->baseUrl() . '/tags/' . rawurlencode($trend['hashtag']),
				'history' => $trend['days'],
			];
		}

		return $tags;
	}

	/**
	 * `GET /featured_tags` — the signed-in account's pinned hashtags, in
	 * profile order, with read-time post counts over its public and unlisted
	 * posts.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function featuredTags(string $userId): array
	{
		$this->requireEnabled();
		$featuredTags = $this->requireFeaturedTags();
		$this->requireLocalAccount($userId);

		return $this->featuredTagEntities($userId, $featuredTags->tagNames($userId), $userId);
	}

	/**
	 * `POST /featured_tags` — pin a hashtag to the signed-in account's
	 * profile. Featuring an already featured tag answers the existing
	 * entity; one past the limit is a validation error.
	 *
	 * @return array<string, mixed>
	 */
	public function featureTag(string $userId, string $name): array
	{
		$this->requireEnabled();
		$featuredTags = $this->requireFeaturedTags();
		$this->requireLocalAccount($userId);

		try {
			[$tag] = $featuredTags->feature($userId, $name);
		} catch (\AlohaSocial\Core\Service\InvalidHashtagException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		} catch (FeaturedTagLimitException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->featuredTagEntities($userId, [$tag->tag], $userId)[0];
	}

	/**
	 * `DELETE /featured_tags/{id}` — unpin a hashtag. `{id}` is the tag name,
	 * with or without its `#`; a tag that is absent and a tag that belongs
	 * to somebody else are the same 404 because every write is owner-scoped.
	 */
	public function unfeatureTag(string $userId, string $id): void
	{
		$this->requireEnabled();
		$featuredTags = $this->requireFeaturedTags();
		$this->requireLocalAccount($userId);

		try {
			$removed = $featuredTags->unfeature($userId, $id);
		} catch (\AlohaSocial\Core\Service\InvalidHashtagException) {
			$removed = false;
		}

		if (!$removed) {
			throw new MastodonRequestException(404, 'not_found', 'Featured tag not found.');
		}
	}

	/**
	 * `GET /featured_tags/suggestions` — hashtags the signed-in account
	 * posts with most that it has not featured.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function featuredTagSuggestions(string $userId): array
	{
		$this->requireEnabled();
		$featuredTags = $this->requireFeaturedTags();
		$this->requireLocalAccount($userId);

		return $this->featuredTagEntities(
			$userId,
			$featuredTags->suggestions($userId),
			$userId,
		);
	}

	/**
	 * `GET /accounts/{id}/featured_tags` — somebody's featured tags. Public,
	 * as the profile they are drawn on is; the counts come from public and
	 * unlisted posts only.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function accountFeaturedTags(string $accountId, ?string $viewerId): array
	{
		$this->requireEnabled();
		$featuredTags = $this->requireFeaturedTags();
		$this->requireLocalAccount($accountId);

		return $this->featuredTagEntities($accountId, $featuredTags->tagNames($accountId), $viewerId);
	}

	/**
	 * Mastodon `Tag` entities for featured hashtags, with the read-time
	 * `statuses_count`/`last_status_at` the profile surface reports.
	 *
	 * @param list<string> $tags normalized tags
	 *
	 * @return list<array<string, mixed>>
	 */
	private function featuredTagEntities(string $accountId, array $tags, ?string $viewerId): array
	{
		if ($tags === []) {
			return [];
		}

		$stats = $this->featuredTags?->stats($accountId, $tags) ?? [];
		$following = $viewerId === null || $this->followedHashtags === null
			? []
			: array_fill_keys($this->followedHashtags->tags($viewerId), true);

		$entities = [];
		foreach ($tags as $tag) {
			$stat = $stats[$tag] ?? null;
			$entities[] = [
				'name' => $tag,
				'url' => $this->baseUrl() . '/tags/' . rawurlencode($tag),
				'history' => [],
				'following' => isset($following[$tag]),
				'statuses_count' => $stat['uses'] ?? 0,
				'last_status_at' => ($stat['last'] ?? null)?->format('Y-m-d\\TH:i:s.000\\Z'),
			];
		}

		return $entities;
	}

	private function requireFeaturedTags(): FeaturedTagService
	{
		if ($this->featuredTags === null) {
			throw new MastodonRequestException(
				503,
				'featured_tags_not_configured',
				'Featured tag storage is not configured.',
			);
		}

		return $this->featuredTags;
	}

	/**
	 * `POST /accounts/{id}/note` — set or clear the signed-in account's
	 * private note about another account. The note is owner-scoped: it is
	 * readable only through the viewer's own relationship projections and
	 * is never federated. An empty comment clears the note.
	 *
	 * @return array<string, mixed> the updated relationship
	 */
	public function setAccountNote(string $userId, string $targetId, mixed $comment): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$notes = $this->requireAccountNotes();
		$targetId = $this->requireAccountTarget($targetId);

		try {
			$notes->set($userId, $targetId, $comment);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->accountRelationship($userId, $targetId);
	}

	/**
	 * `POST /accounts/{id}/pin` — feature another account on the signed-in
	 * account's profile. The target must be an account the viewer already
	 * follows with an accepted edge; featuring twice keeps the first
	 * endorsement.
	 *
	 * @return array<string, mixed> the updated relationship
	 */
	public function pinAccount(string $userId, string $targetId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$endorsements = $this->requireEndorsements();
		$targetId = $this->requireAccountTarget($targetId);

		try {
			$endorsements->endorse($userId, $targetId);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->accountRelationship($userId, $targetId);
	}

	/**
	 * `POST /accounts/{id}/unpin` — stop featuring an account. Unfeaturing
	 * one that was not featured is a successful no-op.
	 *
	 * @return array<string, mixed> the updated relationship
	 */
	public function unpinAccount(string $userId, string $targetId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$endorsements = $this->requireEndorsements();
		$targetId = $this->requireAccountTarget($targetId);

		try {
			$endorsements->unendorse($userId, $targetId);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->accountRelationship($userId, $targetId);
	}

	/**
	 * `GET /endorsements` — the accounts the signed-in account features,
	 * newest first. Only the viewer's own endorsements are listed.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function endorsements(string $userId, int $limit, int $offset = 0): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$endorsements = $this->requireEndorsements();

		$limit = max(1, min($limit, 80));

		$entities = [];
		foreach ($endorsements->list($userId, $limit, $offset) as $endorsement) {
			$targetId = $endorsement->targetId;
			if ($this->localActors?->has($targetId) !== true && !$this->isRemoteActorId($targetId)) {
				continue;
			}

			$entities[] = $this->presenter->actorAccount($targetId);
		}

		return $entities;
	}

	/**
	 * `GET /accounts/familiar_followers` — for each requested account, the
	 * accounts the viewer follows that also follow it, capped per target.
	 *
	 * @param list<string> $targetIds
	 *
	 * @return list<array{id: string, accounts: list<array<string, mixed>>}>
	 */
	public function familiarFollowers(string $userId, array $targetIds): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);
		$familiar = $this->requireFamiliarFollowers();

		$results = [];
		foreach (array_slice($targetIds, 0, FamiliarFollowersService::MAX_TARGETS_PER_CALL) as $targetId) {
			$targetId = trim($targetId);
			if ($targetId === '') {
				continue;
			}

			$accounts = [];
			foreach ($familiar->familiarFor($userId, $targetId) as $accountId) {
				$accounts[] = $this->presenter->actorAccount($accountId);
			}

			$results[] = ['id' => $targetId, 'accounts' => $accounts];
		}

		return $results;
	}

	/**
	 * The relationship projection for one target, local or remote.
	 *
	 * @return array<string, mixed>
	 */
	private function accountRelationship(string $userId, string $targetId): array
	{
		if ($this->isRemoteActorTarget($targetId)) {
			return $this->remoteRelationship($userId, $targetId);
		}

		$this->requireLocalAccount($targetId);

		return $this->requireRelationships()->relationship($userId, $targetId);
	}

	/**
	 * Accepts a local account id or an absolute remote actor URL for the
	 * account-note and endorsement targets.
	 */
	private function requireAccountTarget(string $targetId): string
	{
		$targetId = trim($targetId);
		if ($targetId === '' || mb_strlen($targetId) > Mute::MAX_ACTOR_LENGTH) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		if ($this->localActors?->has($targetId) === true || $this->isRemoteActorId($targetId)) {
			return $targetId;
		}

		if ($this->localActors !== null) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		return $targetId;
	}

	private function requireAccountNotes(): AccountNoteService
	{
		if ($this->accountNotes === null) {
			throw new MastodonRequestException(
				503,
				'account_notes_not_configured',
				'Account note storage is not configured.',
			);
		}

		return $this->accountNotes;
	}

	private function requireEndorsements(): EndorsementService
	{
		if ($this->endorsements === null) {
			throw new MastodonRequestException(
				503,
				'endorsements_not_configured',
				'Account endorsement storage is not configured.',
			);
		}

		return $this->endorsements;
	}

	private function requireFamiliarFollowers(): FamiliarFollowersService
	{
		if ($this->familiarFollowers === null) {
			throw new MastodonRequestException(
				503,
				'familiar_followers_not_configured',
				'Familiar follower storage is not configured.',
			);
		}

		return $this->familiarFollowers;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function verifyCredentials(string $userId): array
	{
		$this->requireEnabled();
		$this->requireLocalAccount($userId);

		return $this->presenter->account($userId);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function instance(): array
	{
		$this->requireEnabled();

		return $this->presenter->instance();
	}

	public function clamp(int $limit): int
	{
		return max(1, min(self::MAX_LIMIT, $limit));
	}

	public function clampAccountList(int $limit): int
	{
		return max(1, min(self::MAX_ACCOUNT_LIST_LIMIT, $limit));
	}

	public function baseUrl(): string
	{
		return $this->presenter->baseUrl();
	}

	/**
	 * The account's direct-message threads as Mastodon `Conversation` entities.
	 *
	 * Paging is by message: `max_id` continues after the newest message of the
	 * last returned thread, which is also the `Link` cursor the handler sends.
	 * `since_id` and `min_id` are the same forward cursor here (exclusively
	 * newer messages, newest first); they cannot be combined with `max_id`.
	 *
	 * @return array{conversations: list<array<string, mixed>>, next_max_id: ?string}
	 */
	public function conversations(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->requireEnabled();
		$since = $sinceId !== null && $sinceId !== '' ? $sinceId : ($minId !== null && $minId !== '' ? $minId : null);
		if ($maxId !== null && $maxId !== '' && $since !== null) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforeId = null;
		if ($maxId !== null && $maxId !== '') {
			$post = $this->posts->find($maxId);
			if ($post === null || $post->isDeleted()) {
				throw new MastodonRequestException(404, 'not_found', 'Conversation cursor not found.');
			}
			$before = $post->publishedAt;
			$beforeId = $post->id;
		}

		$after = null;
		$afterId = null;
		if ($since !== null) {
			$post = $this->posts->find($since);
			if ($post === null || $post->isDeleted()) {
				throw new MastodonRequestException(404, 'not_found', 'Conversation cursor not found.');
			}
			$after = $post->publishedAt;
			$afterId = $post->id;
		}

		$page = $this->requireConversations()->page(
			$userId,
			$this->clamp($limit),
			$before?->format('Y-m-d\\TH:i:s\\Z'),
			$beforeId,
			$after?->format('Y-m-d\\TH:i:s\\Z'),
			$afterId,
		);

		$conversations = [];
		foreach ($page->conversations as $conversation) {
			$conversations[] = $this->conversationEntity($conversation, $userId);
		}

		return [
			'conversations' => $conversations,
			'next_max_id' => $page->hasMore ? $page->cursorPost?->id : null,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function conversation(string $userId, string $conversationId): array
	{
		$this->requireEnabled();

		try {
			$conversation = $this->requireConversations()->markReadLatest($userId, $conversationId);
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Conversation not found.');
		} catch (DatabaseException) {
			throw new MastodonRequestException(503, 'conversations_unavailable', 'Conversation storage is not available.');
		}

		return $this->conversationEntity($conversation, $userId);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function conversationEntity(Conversation $conversation, string $userId): array
	{
		return [
			'id' => $conversation->id,
			'unread' => $conversation->unread,
			'accounts' => array_map(
				fn (string $participantId): array => $this->presenter->account($participantId),
				$conversation->participants,
			),
			'last_status' => $this->presenter->status($conversation->lastMessage, $userId),
		];
	}

	/**
	 * `{count}` — conversations holding an unread message, capped at 99.
	 */
	public function conversationUnreadCount(string $userId): int
	{
		$this->requireEnabled();
		try {
			return $this->requireConversations()->unreadCount($userId);
		} catch (DatabaseException) {
			throw new MastodonRequestException(503, 'conversations_unavailable', 'Conversation storage is not available.');
		}
	}

	/**
	 * Marks every unread conversation read; answers `{count}`.
	 */
	public function readAllConversations(string $userId): int
	{
		$this->requireEnabled();
		try {
			return $this->requireConversations()->markAllRead($userId);
		} catch (DatabaseException) {
			throw new MastodonRequestException(503, 'conversations_unavailable', 'Conversation storage is not available.');
		}
	}

	/**
	 * Removes the thread from the account's list; no message is deleted.
	 */
	public function deleteConversation(string $userId, string $conversationId): void
	{
		$this->requireEnabled();
		try {
			$this->requireConversations()->delete($userId, $conversationId);
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Conversation not found.');
		} catch (DatabaseException) {
			throw new MastodonRequestException(503, 'conversations_unavailable', 'Conversation storage is not available.');
		}
	}

	private function requireConversations(): ConversationService
	{
		if ($this->conversations === null) {
			throw new MastodonRequestException(
				503,
				'conversations_unavailable',
				'Conversation storage is not configured.',
			);
		}

		return $this->conversations;
	}

	private function visiblePost(string $postId, ?string $viewerId): Post
	{
		try {
			return $this->postService->getVisible($postId, $viewerId);
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		}
	}

	/**
	 * The single-status counterpart of the list filter: a viewer who asked
	 * AI-tagged content hidden gets the same 404 a missing status answers,
	 * so the read cannot confirm the post exists. Without the preference
	 * service or tagger wired the status stays visible and labelled.
	 */
	private function requireAiVisible(Post|RemotePost $post, ?string $viewerId): void
	{
		if ($viewerId === null
			|| $this->userPreferences === null
			|| $this->aiContent === null
			|| $this->userPreferences->preference($viewerId)->hideAi !== true
		) {
			return;
		}

		if ($this->aiContent->isAiGenerated($post->content)) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		}
	}

	/**
	 * Resolves the stable `poll-<postId>` projection back to its visible post.
	 *
	 * A poll has no separate id table. A malformed, missing or invisible id is
	 * the same 404 as a missing status, so the response cannot reveal whether
	 * the post exists.
	 */
	private function pollPost(string $pollId, ?string $viewerId): Post
	{
		if (!str_starts_with($pollId, 'poll-') || strlen($pollId) <= 5) {
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}

		$post = $this->visiblePost(substr($pollId, 5), $viewerId);
		if ($post->poll === null) {
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}

		return $post;
	}

	private function isRemotePollId(string $pollId): bool
	{
		return filter_var($pollId, FILTER_VALIDATE_URL) !== false
			&& in_array(strtolower((string) parse_url($pollId, PHP_URL_SCHEME)), ['http', 'https'], true);
	}

	private function requireRemotePolls(): RemotePollService
	{
		if ($this->remotePolls === null) {
			throw new MastodonRequestException(503, 'polls_not_configured', 'Remote poll storage is not configured.');
		}

		return $this->remotePolls;
	}

	private function requireRemotePollAccess(string $pollId, ?string $viewerId): void
	{
		$polls = $this->requireRemotePolls();
		$poll = $polls->find($pollId);
		$follow = $viewerId === null ? null : $this->followingRepository?->find($viewerId, $poll->actorId);
		if ($follow?->state !== FollowState::Accepted) {
			// Remote Question rows do not retain their original audience. Only
			// expose them through this compatibility endpoint to accepted followers.
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}
	}

	/**
	 * The remote status projection plus the poll a Question object carries.
	 *
	 * The presenter stays storage-free; the poll lookup lives here because
	 * `RemotePollService::present` already resolves viewer votes and pending
	 * local counts. A poll the viewer may not read stays null rather than
	 * failing the whole status.
	 *
	 * @return array<string, mixed>
	 */
	private function remoteStatus(RemotePost $post, bool $favourited, bool $reblogged, ?string $viewerId): array
	{
		return $this->withRemotePoll(
			$this->presenter->remoteStatus($post, $favourited, $reblogged, $viewerId),
			$post,
			$viewerId,
		);
	}

	/**
	 * Attaches the Question poll a remote status carries, when one is stored
	 * and readable for the viewer. Shared by the single-status path and the
	 * batched home-timeline projection.
	 *
	 * @param array<string, mixed> $status
	 *
	 * @return array<string, mixed>
	 */
	private function withRemotePoll(array $status, RemotePost $post, ?string $viewerId): array
	{
		if ($post->objectType === RemoteObjectType::Question && $this->remotePolls !== null) {
			try {
				$status['poll'] = $this->remoteMastodonPoll(
					$this->remotePolls->present($post->objectId, $viewerId),
				);
			} catch (RemotePollException) {
				// The status itself was already authorized; an unreadable poll
				// projection stays null instead of leaking or failing the read.
			}
		}

		return $status;
	}

	/** @param array<string, mixed> $poll */
	private function remoteMastodonPoll(array $poll): array
	{
		return [
			'id' => $poll['object_id'],
			'expires_at' => $poll['ends_at'],
			'expired' => $poll['closed'],
			'multiple' => $poll['multiple'],
			'votes_count' => $poll['votes_count'],
			'voters_count' => $poll['voters_count'],
			'voted' => $poll['voted'],
			'own_votes' => $poll['own_votes'],
			'options' => $poll['options'],
			'emojis' => [],
		];
	}

	/**
	 * Validates the Mastodon `choices[]` payload against the stored poll.
	 *
	 * Positions are zero-based and must be unique. A single-choice poll accepts
	 * exactly one; a multiple-choice poll accepts one or more up to the option
	 * count. Unknown, duplicate and non-numeric choices are validation errors.
	 *
	 * @param array<mixed> $choices
	 *
	 * @return list<int>
	 */
	private function pollChoices(array $choices, Poll $poll): array
	{
		if (!array_is_list($choices) || $choices === []) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'choices must be a non-empty list of poll option positions.',
			);
		}

		$positions = [];
		foreach ($choices as $choice) {
			if (is_int($choice)) {
				$position = $choice;
			} elseif (is_string($choice) && preg_match('/^\d+$/', trim($choice)) === 1) {
				$position = (int) $choice;
			} else {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'choices must contain poll option positions.',
				);
			}

			if (!isset($poll->options[$position])) {
				throw new MastodonRequestException(422, 'validation_failed', 'A poll option does not exist.');
			}

			if (in_array($position, $positions, true)) {
				throw new MastodonRequestException(422, 'validation_failed', 'A poll option cannot be selected twice.');
			}

			$positions[] = $position;
		}

		if (!$poll->multiple && count($positions) !== 1) {
			throw new MastodonRequestException(422, 'validation_failed', 'This poll accepts exactly one choice.');
		}

		sort($positions);

		return $positions;
	}

	private function findPollVote(PollVoteRepository $votes, string $postId, string $userId): ?PollVote
	{
		try {
			return $votes->find($postId, $userId);
		} catch (DatabaseException $exception) {
			throw new MastodonRequestException(
				503,
				'polls_not_configured',
				'Poll voting storage is not configured.',
			);
		}
	}

	private function requirePollVotes(): PollVoteRepository
	{
		if ($this->pollVotes === null) {
			throw new MastodonRequestException(
				503,
				'polls_not_configured',
				'Poll voting storage is not configured.',
			);
		}

		return $this->pollVotes;
	}

	private function ownedUnattachedMedia(
		MediaService $media,
		string $userId,
		string $mediaId,
	): Attachment {
		$attachment = $media->find($mediaId);
		if ($attachment === null
			|| $attachment->ownerId !== $userId
			|| $media->isAttachedToPost($attachment)
		) {
			throw new MastodonRequestException(404, 'not_found', 'Media attachment not found.');
		}

		return $attachment;
	}

	/**
	 * @param list<string> $values
	 *
	 * @return list<NotificationType>
	 */
	private function notificationTypes(array $values): array
	{
		$types = [];
		foreach ($values as $value) {
			$type = NotificationType::tryFrom(trim($value));
			if ($type !== null) {
				$types[$type->value] = $type;
			}
		}

		return array_values($types);
	}

	/**
	 * @return array{0: ?\DateTimeImmutable, 1: ?string, 2: ?\DateTimeImmutable, 3: ?string}
	 */
	private function notificationCursor(
		NotificationService $service,
		string $userId,
		?string $maxId,
		?string $sinceId,
	): array {
		if ($maxId !== null && $maxId !== '' && $sinceId !== null && $sinceId !== '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforeId = null;
		if ($maxId !== null && $maxId !== '') {
			$notification = $this->notificationCursorNotification($service, $userId, $maxId);
			$before = $notification->createdAt;
			$beforeId = $notification->id;
		}

		$after = null;
		$afterId = null;
		if ($sinceId !== null && $sinceId !== '') {
			$notification = $this->notificationCursorNotification($service, $userId, $sinceId);
			$after = $notification->createdAt;
			$afterId = $notification->id;
		}

		return [$before, $beforeId, $after, $afterId];
	}

	private function notificationCursorNotification(
		NotificationService $service,
		string $userId,
		string $id,
	): Notification {
		$notification = $service->find($id);
		if ($notification === null || $notification->recipientId !== $userId) {
			throw new MastodonRequestException(404, 'not_found', 'Notification cursor not found.');
		}

		return $notification;
	}

	private function requireLists(): AccountListService
	{
		if ($this->lists === null) {
			throw new MastodonRequestException(
				503,
				'lists_not_configured',
				'List storage is not configured.',
			);
		}

		return $this->lists;
	}

	private function ownedList(string $userId, string $listId): AccountList
	{
		try {
			return $this->requireLists()->find($userId, $listId);
		} catch (AccountListNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'List not found.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function listEntity(AccountList $list): array
	{
		return $list->toArray();
	}

	/**
	 * @return list<TimelineEntry>
	 */
	private function listEntries(
		AccountList $list,
		string $viewerId,
		int $limit,
		?DateTimeImmutable $before,
		?DateTimeImmutable $after,
	): array {
		$members = $this->requireLists()->memberIds($viewerId, $list->id);
		if ($members === []) {
			return [];
		}

		$memberSet = array_fill_keys($members, true);
		$muted = array_fill_keys($this->mutes?->actorIds($viewerId) ?? [], true);
		$blocked = array_fill_keys($this->relationships?->blockedAccountIds($viewerId) ?? [], true);
		$following = $this->relationships === null
			? []
			: array_fill_keys($this->relationships->localFollowingUserIds($viewerId), true);
		$scan = max(100, $limit * 4);
		$entries = [];
		$parents = [];
		$remoteParents = [];

		foreach ($this->posts->timelineForAuthors($members, $scan, $before) as $post) {
			if ($post->visibility === Visibility::Direct
				|| ($post->visibility === Visibility::Followers && !isset($following[$post->authorId]))
			) {
				continue;
			}

			if (isset($muted[$post->authorId]) || isset($blocked[$post->authorId])) {
				continue;
			}

			if (!$this->includeListReply($post, $list, $viewerId, $memberSet, $following, $parents)) {
				continue;
			}

			if ($after !== null && $post->publishedAt <= $after) {
				continue;
			}

			$entries[] = TimelineEntry::fromPost($post);
		}

		foreach ($this->boosts?->timelineForUsers($members, $scan, $before) ?? [] as $boost) {
			$post = $this->posts->find($boost->postId);
			if ($post === null || $post->isDeleted() || !$post->visibility->isPubliclyVisible()) {
				continue;
			}

			if (isset($muted[$boost->userId]) || isset($blocked[$boost->userId])) {
				continue;
			}

			if (isset($muted[$post->authorId]) || isset($blocked[$post->authorId])) {
				continue;
			}

			if (!$this->includeListReply($post, $list, $viewerId, $memberSet, $following, $parents)) {
				continue;
			}

			if ($after !== null && $boost->createdAt <= $after) {
				continue;
			}

			$entries[] = new TimelineEntry(
				id: $boost->id,
				authorId: $boost->userId,
				objectId: $post->id,
				objectAuthorId: $post->authorId,
				content: $post->content,
				contentWarning: $post->contentWarning,
				publishedAt: $boost->createdAt,
				visibility: $post->visibility,
				boostedBy: $boost->userId,
				language: $post->language,
			);
		}

		// Remote members contribute only while the owner still follows them:
		// the follow edge is the same gate the home timeline applies, so an
		// unfollow removes the actor's content here without deleting the
		// membership row.
		$remoteMembers = $this->followedRemoteMembers($members, $viewerId);
		if ($remoteMembers !== [] && $this->remotePosts !== null) {
			foreach ($this->remotePosts->timelineForActors($remoteMembers, $scan, $before) as $remote) {
				if (!$this->includeRemoteListEntry($remote, $viewerId, $muted)) {
					continue;
				}

				if (!$this->includeRemoteListReply(
					$remote,
					$list,
					$viewerId,
					$memberSet,
					$following,
					$remoteParents,
				)) {
					continue;
				}

				if ($after !== null && $remote->publishedAt <= $after) {
					continue;
				}

				$entries[] = new TimelineEntry(
					id: $remote->activityId,
					authorId: $remote->actorId,
					objectId: $remote->objectId,
					objectAuthorId: $remote->objectAuthorId,
					content: $remote->content,
					contentWarning: $remote->contentWarning,
					publishedAt: $remote->publishedAt,
					boostedBy: $remote->isBoost() ? $remote->actorId : null,
					inReplyToId: $remote->inReplyToId,
					source: 'remote',
					language: $remote->metadata?->language,
				);
			}
		}

		usort($entries, static function (TimelineEntry $a, TimelineEntry $b): int {
			$byTime = $b->publishedAt <=> $a->publishedAt;

			return $byTime !== 0 ? $byTime : strcmp($b->id, $a->id);
		});

		return array_slice($entries, 0, max(1, $limit));
	}

	/**
	 * @param array<string, bool>       $members
	 * @param array<string, bool>       $following
	 * @param array<string, Post|null>  $parents
	 */
	private function includeListReply(
		Post $post,
		AccountList $list,
		string $viewerId,
		array $members,
		array $following,
		array &$parents,
	): bool {
		if ($post->inReplyToId === null) {
			return true;
		}

		if ($list->repliesPolicy === ListRepliesPolicy::None) {
			return false;
		}

		if (!array_key_exists($post->inReplyToId, $parents)) {
			$parents[$post->inReplyToId] = $this->posts->find($post->inReplyToId);
		}

		$parent = $parents[$post->inReplyToId];
		if ($parent === null || $parent->isDeleted()) {
			return false;
		}

		return match ($list->repliesPolicy) {
			ListRepliesPolicy::Members => isset($members[$parent->authorId]),
			ListRepliesPolicy::Followed => $parent->authorId === $viewerId
				|| isset($following[$parent->authorId]),
			ListRepliesPolicy::None => false,
		};
	}

	/**
	 * The members whose remote content may appear: remote-shaped ids the
	 * viewer still follows. Local ids and unknown strings never qualify.
	 *
	 * @param list<string> $members
	 *
	 * @return list<string>
	 */
	private function followedRemoteMembers(array $members, string $viewerId): array
	{
		$remote = [];
		foreach ($members as $member) {
			if ($this->localActors?->has($member) === true) {
				continue;
			}

			if (!$this->isRemoteActorId($member) && !AtprotoIdentifiers::isDid($member)) {
				continue;
			}

			if ($this->viewerFollowsRemoteActor($viewerId, $member)) {
				$remote[] = $member;
			}
		}

		return $remote;
	}

	/**
	 * Whether the viewer has an accepted ActivityPub follow or an active
	 * AT Protocol follow of the actor. Pending and rejected edges do not
	 * expose content, matching the home timeline's remote gate.
	 */
	private function viewerFollowsRemoteActor(string $viewerId, string $actorId): bool
	{
		$follow = $this->followingRepository?->find($viewerId, $actorId);
		if ($follow !== null && $follow->state === FollowState::Accepted) {
			return true;
		}

		if (AtprotoIdentifiers::isDid($actorId)) {
			$follow = $this->atprotoFollows?->findForSubject($viewerId, $actorId);

			return $follow !== null && $follow->state === AtprotoFollow::ACTIVE;
		}

		return false;
	}

	/**
	 * The remote half of the list timeline applies the same per-viewer read
	 * rule as {@see RemotePostAccess}: direct content is refused, public and
	 * unlisted content is open, and followers-only or unknown audiences need
	 * a follow of the content author. Mutes and blocks in either direction
	 * hide the entry, including a boost of a blocked author's object. The
	 * block check reads the raw actor repositories because the relationship
	 * projection only names local accounts.
	 *
	 * @param array<string, bool> $muted
	 */
	private function includeRemoteListEntry(
		RemotePost $post,
		string $viewerId,
		array $muted,
	): bool {
		if ($post->deletedAt !== null || $post->audience === Visibility::Direct) {
			return false;
		}

		$authorId = $post->objectAuthorId ?? $post->actorId;
		if (isset($muted[$post->actorId]) || isset($muted[$authorId])) {
			return false;
		}

		foreach ([$post->actorId, $authorId] as $actorId) {
			if ($this->blocks?->findByActor($viewerId, $actorId) !== null
				|| $this->inboundBlocks?->isBlocked($viewerId, $actorId) === true
			) {
				return false;
			}
		}

		if ($post->audience === Visibility::Public || $post->audience === Visibility::Unlisted) {
			return true;
		}

		return $this->viewerFollowsRemoteActor($viewerId, $authorId);
	}

	/**
	 * The replies policy for a remote entry. The parent is resolved from the
	 * stored remote posts; an unresolvable parent fails closed, exactly like
	 * a deleted local parent.
	 *
	 * @param array<string, bool>            $members
	 * @param array<string, bool>            $following
	 * @param array<string, RemotePost|null> $remoteParents
	 */
	private function includeRemoteListReply(
		RemotePost $post,
		AccountList $list,
		string $viewerId,
		array $members,
		array $following,
		array &$remoteParents,
	): bool {
		if ($post->inReplyToId === null) {
			return true;
		}

		if ($list->repliesPolicy === ListRepliesPolicy::None) {
			return false;
		}

		if (!array_key_exists($post->inReplyToId, $remoteParents)) {
			$remoteParents[$post->inReplyToId] = $this->remotePosts?->findPostByObjectId($post->inReplyToId);
		}

		$parent = $remoteParents[$post->inReplyToId];
		if ($parent === null || $parent->deletedAt !== null) {
			return false;
		}

		$parentAuthor = $parent->objectAuthorId ?? $parent->actorId;

		return match ($list->repliesPolicy) {
			ListRepliesPolicy::Members => isset($members[$parentAuthor]),
			ListRepliesPolicy::Followed => $parentAuthor === $viewerId
				|| isset($following[$parentAuthor])
				|| $this->viewerFollowsRemoteActor($viewerId, $parentAuthor),
			ListRepliesPolicy::None => false,
		};
	}

	/**
	 * @param list<TimelineEntry> $entries
	 *
	 * @return list<array<string, mixed>>
	 */
	private function listStatuses(array $entries, string $viewerId): array
	{
		// Classify the page first so every cached remote object is projected
		// in one batched hydration pass. Local and remote rows are pre-loaded
		// in bounded batches too (see homeTimeline() for the rationale).
		$jobs = [];
		$remoteToProject = [];
		$entryIds = array_map(static fn (TimelineEntry $entry): string => $entry->id, $entries);
		$remotePosts = $this->remotePosts;
		$remoteById = $remotePosts?->findByActivityIds($entryIds) ?? [];
		$localIds = $entryIds;
		foreach ($entries as $boostEntry) {
			if ($boostEntry->isBoost()) {
				$localIds[] = $boostEntry->objectId;
			}
		}
		$localById = $this->posts->findMany($localIds);
		$remoteBoostObjectIds = [];
		foreach ($remoteById as $remoteRow) {
			if ($remoteRow->isBoost()) {
				$remoteBoostObjectIds[] = $remoteRow->objectId;
			}
		}
		// Non-empty ids can only come from $remoteById rows, which exist only
		// when $remotePosts was set above.
		$remoteBoostObjects = $remoteBoostObjectIds === []
			? []
			: $remotePosts->findPostsByObjectIds($remoteBoostObjectIds);

		foreach ($entries as $entry) {
			if ($entry->isBoost()) {
				$boost = $this->boosts?->find($entry->id);
				if ($boost !== null) {
					$post = $localById[$entry->objectId] ?? null;
					if ($post !== null && !$post->isDeleted()) {
						$jobs[] = ['boost' => [$boost, $post]];
					}
					continue;
				}
			} else {
				$localPost = $localById[$entry->id] ?? null;
				if ($localPost !== null && !$localPost->isDeleted()) {
					$jobs[] = ['local' => $localPost];
					continue;
				}
			}

			$remote = $remoteById[$entry->id] ?? null;
			if ($remote === null || $remote->deletedAt !== null) {
				continue;
			}

			if ($remote->isBoost()) {
				$object = $remoteBoostObjects[$remote->objectId] ?? null;
				if ($object === null || $object->deletedAt !== null) {
					continue;
				}

				$jobs[] = ['remote_boost' => [$remote, $object]];
				$remoteToProject[$object->activityId] = $object;
				continue;
			}

			$jobs[] = ['remote' => $remote];
			$remoteToProject[$remote->activityId] = $remote;
		}

		$remoteStatuses = $remoteToProject === []
			? []
			: $this->presenter->remoteStatuses(array_values($remoteToProject), $viewerId);

		$statuses = [];
		foreach ($jobs as $job) {
			if (isset($job['boost'])) {
				[$boost, $post] = $job['boost'];
				$statuses[] = $this->presenter->boostStatus($boost, $post, $viewerId);
				continue;
			}

			if (isset($job['local'])) {
				$statuses[] = $this->presenter->status($job['local'], $viewerId);
				continue;
			}

			if (isset($job['remote_boost'])) {
				[$remote, $object] = $job['remote_boost'];
				$original = $remoteStatuses[$object->activityId] ?? null;
				if ($original !== null) {
					$statuses[] = $this->presenter->remoteBoostStatus(
						$remote,
						$this->withRemotePoll($original, $object, $viewerId),
					);
				}
				continue;
			}

			$remote = $job['remote'];
			$status = $remoteStatuses[$remote->activityId] ?? null;
			if ($status !== null) {
				$statuses[] = $this->withRemotePoll($status, $remote, $viewerId);
			}
		}

		return $statuses;
	}

	/**
	 * @return array{0: ?DateTimeImmutable, 1: ?DateTimeImmutable}
	 */
	private function listCursor(string $userId, ?string $maxId, ?string $sinceId): array
	{
		if ($maxId !== null && $maxId !== '' && $sinceId !== null && $sinceId !== '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		return [
			$maxId === null || $maxId === '' ? null : $this->listCursorPoint($userId, $maxId),
			$sinceId === null || $sinceId === '' ? null : $this->listCursorPoint($userId, $sinceId),
		];
	}

	private function listCursorPoint(string $userId, string $id): DateTimeImmutable
	{
		$post = $this->posts->find($id);
		if ($post !== null && !$post->isDeleted()) {
			return $post->publishedAt;
		}

		$boost = $this->boosts?->find($id);
		if ($boost !== null) {
			return $boost->createdAt;
		}

		// A remote cursor must name content the viewer can still see: an
		// unfollowed actor's stored rows are not valid pagination points.
		$remote = $this->remotePosts?->findByActivityId($id)
			?? $this->remotePosts?->findPostByObjectId($id);
		if ($remote !== null && $remote->deletedAt === null
			&& $this->viewerFollowsRemoteActor($userId, $remote->actorId)
		) {
			return $remote->publishedAt;
		}

		throw new MastodonRequestException(404, 'not_found', 'Status cursor not found.');
	}

	private function isRemoteActorTarget(string $targetId): bool
	{
		if ($this->localActors?->has($targetId) === true) {
			return false;
		}

		$parts = parse_url($targetId);
		return is_array($parts)
			&& in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
			&& isset($parts['host']);
	}

	/**
	 * Mastodon `resolve` on a status URL: the query names an object, so the
	 * answer is that object under the same visibility rule as a direct
	 * status read — never a search hit and never a private object.
	 *
	 * Two URL shapes resolve: a remote object IRI/activity id verbatim, and
	 * this instance's own post/status URLs, whose last path segment is the
	 * local id (or a percent-encoded remote object id on the compat route).
	 * Anything that does not resolve is simply absent from the results.
	 *
	 * @return array<string, mixed>|null
	 */
	private function resolveStatusUrl(string $query, string $userId): ?array
	{
		if (!str_contains($query, '://')) {
			return null;
		}

		$candidates = [$query];
		$path = parse_url($query, PHP_URL_PATH);
		if (is_string($path)
			&& preg_match('#/(?:api/v1/posts|api/mastodon/v1/statuses)/([^/]+)/?$#', $path, $matches) === 1
		) {
			$candidates[] = rawurldecode($matches[1]);
		}

		foreach ($candidates as $candidate) {
			$this->importRemoteStatusCandidate($candidate);
			try {
				return $this->status($candidate, $userId);
			} catch (MastodonRequestException) {
				// Try the next candidate; an unresolvable URL is no result.
			}
		}

		return null;
	}

	/**
	 * Best-effort bounded import of a remote status URL before the read rule
	 * decides. The port is the host's fetch boundary: it may answer from its
	 * cache or fetch once from the origin, and it alone decides which objects
	 * are safe to store. A cached object skips the port entirely, and a local
	 * instance URL is never offered to it. Any failure keeps the object
	 * unknown, so the read below answers exactly as before.
	 */
	private function importRemoteStatusCandidate(string $candidate): void
	{
		if ($this->remotePostImporter === null
			|| !$this->isRemoteObjectTarget($candidate)
			|| $this->remotePosts?->findPostByObjectId($candidate) !== null
			|| $this->isLocalInstanceUrl($candidate)
		) {
			return;
		}

		try {
			$this->remotePostImporter->ensure($candidate);
		} catch (\Throwable) {
			// A failed import is an unknown object, not an error page.
		}
	}

	private function isLocalInstanceUrl(string $url): bool
	{
		$host = parse_url($url, PHP_URL_HOST);
		$base = parse_url($this->baseUrl(), PHP_URL_HOST);

		return is_string($host)
			&& is_string($base)
			&& strtolower($host) === strtolower($base);
	}

	/**
	 * @return array{blocked: array<string, true>, muted: array<string, true>}
	 */
	private function searchHiddenAuthors(string $userId): array
	{
		return [
			'blocked' => array_fill_keys($this->relationships?->blockedAccountIds($userId) ?? [], true),
			'muted' => array_fill_keys($this->mutes?->actorIds($userId) ?? [], true),
		];
	}

	private function isRemoteObjectTarget(string $targetId): bool
	{
		$parts = parse_url($targetId);

		return is_array($parts)
			&& in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
			&& isset($parts['host']);
	}

	private function requireReactionService(): ReactionService
	{
		if ($this->reactions === null) {
			throw new MastodonRequestException(503, 'reactions_not_configured', 'Remote reactions are not configured.');
		}

		return $this->reactions;
	}

	private function requireFeedMarkers(): FeedMarkerService
	{
		if ($this->feedMarkers === null) {
			throw new MastodonRequestException(503, 'markers_not_configured', 'Feed markers are not configured.');
		}

		return $this->feedMarkers;
	}

	private function remotePost(string $userId, string $objectId): RemotePost
	{
		try {
			return $this->requireReactionService()->remotePostFor($userId, $objectId);
		} catch (ReactionException $exception) {
			throw $this->mapRemoteReactionException($exception);
		}
	}

	private function mapRemoteReactionException(ReactionException $exception): MastodonRequestException
	{
		return match ($exception->reason) {
			'remote_post_not_found', 'remote_post_not_followed' => new MastodonRequestException(404, 'not_found', 'Status not found.'),
			'blocked_actor' => new MastodonRequestException(403, 'blocked_actor', $exception->getMessage()),
			default => new MastodonRequestException(422, $exception->reason, $exception->getMessage()),
		};
	}

	private function fetchRemoteActor(string $actorId): RemoteActor
	{
		if ($this->remoteActors === null) {
			throw new MastodonRequestException(503, 'remote_accounts_not_configured', 'Remote account resolution is not configured.');
		}

		try {
			$actor = $this->remoteActors->fetch($actorId);
		} catch (UnknownActorException) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		if ($actor->actorId !== $actorId) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		return $actor;
	}

	/** @return array<string, mixed> */
	private function remoteRelationship(string $userId, string $actorId): array
	{
		$followed = $this->followingRepository?->find($userId, $actorId);
		$state = $followed?->state;
		$blocking = $this->blocks?->findByActor($userId, $actorId) !== null;
		$blockedBy = $this->inboundBlocks?->isBlocked($userId, $actorId) ?? false;

		return [
			'id' => $actorId,
			'following' => $state === FollowState::Accepted,
			'showing_reblogs' => true,
			'notifying' => false,
			'languages' => [],
			'followed_by' => $this->followRequests?->isAcceptedFollower($userId, $actorId) ?? false,
			'blocking' => $blocking,
			'blocked_by' => $blockedBy,
			'muting' => false,
			'muting_notifications' => false,
			'requested' => $state === FollowState::Pending,
			'domain_blocking' => false,
			'endorsed' => $this->endorsements?->isEndorsed($userId, $actorId) ?? false,
			'note' => $this->accountNotes?->note($userId, $actorId)?->comment ?? '',
		];
	}

	private function requireRelationships(): LocalRelationshipService
	{
		if ($this->relationships === null) {
			throw new MastodonRequestException(
				503,
				'follows_not_configured',
				'Local relationship storage is not configured.',
			);
		}

		return $this->relationships;
	}

	private function requireFollowRequests(): FollowRequestService
	{
		if ($this->followRequests === null) {
			throw new MastodonRequestException(
				503,
				'follows_not_configured',
				'Follow request storage is not configured.',
			);
		}

		return $this->followRequests;
	}

	private function requireNotifications(): NotificationService
	{
		if ($this->notifications === null) {
			throw new MastodonRequestException(
				503,
				'notifications_not_configured',
				'Notification storage is not configured.',
			);
		}

		return $this->notifications;
	}

	private function requireMedia(): MediaService
	{
		if ($this->media === null) {
			throw new MastodonRequestException(
				503,
				'media_not_configured',
				'Media storage is not configured.',
			);
		}

		return $this->media;
	}

	private function requireFavourites(): FavouriteRepository
	{
		if ($this->favourites === null) {
			throw new MastodonRequestException(
				503,
				'favourites_not_configured',
				'Favourite storage is not configured.',
			);
		}

		return $this->favourites;
	}

	private function requireBoostService(): BoostService
	{
		if ($this->boostService === null) {
			throw new MastodonRequestException(
				503,
				'boosts_not_configured',
				'Boost storage is not configured.',
			);
		}

		return $this->boostService;
	}

	private function requireMutes(): MuteService
	{
		if ($this->mutes === null) {
			throw new MastodonRequestException(
				503,
				'mutes_not_configured',
				'Mute storage is not configured.',
			);
		}

		return $this->mutes;
	}

	/**
	 * Accepts a local account id or an absolute remote actor URL.
	 *
	 * With no local directory the host has opted out of distinguishing local
	 * from remote ids, so any non-empty id is accepted, matching the account
	 * endpoints. Otherwise an unknown bare id is a 404 and a malformed URL is
	 * rejected instead of being stored as an unusable target.
	 */
	private function requireMuteTarget(string $targetId): void
	{
		if ($targetId === '' || mb_strlen($targetId) > Mute::MAX_ACTOR_LENGTH) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		if ($this->localActors?->has($targetId) === true || $this->isRemoteActorId($targetId)) {
			return;
		}

		if ($this->localActors !== null) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}
	}

	private function isRemoteActorId(string $targetId): bool
	{
		$parts = parse_url($targetId);

		return is_array($parts)
			&& isset($parts['scheme'], $parts['host'])
			&& in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
			&& (string) $parts['host'] !== '';
	}

	/**
	 * A local target uses the full relationship projection; a remote target is
	 * not in the local follow graph, so its relationship is the documented
	 * defaults with the mute flags filled in.
	 *
	 * @return array<string, mixed>
	 */
	private function muteRelationship(string $userId, string $targetId): array
	{
		if ($this->localActors?->has($targetId) === true) {
			return $this->requireRelationships()->relationship($userId, $targetId);
		}

		$mute = $this->requireMutes()->find($userId, $targetId);

		return [
			'id' => $targetId,
			'following' => false,
			'showing_reblogs' => true,
			'notifying' => false,
			'languages' => [],
			'followed_by' => false,
			'blocking' => false,
			'blocked_by' => false,
			'muting' => $mute !== null,
			'muting_notifications' => $mute?->notifications ?? false,
			'requested' => false,
			'domain_blocking' => false,
			'endorsed' => false,
			'note' => '',
		];
	}

	/**
	 * Resolves one account-id cursor to the caller's mute timestamp.
	 *
	 * @return array{0: ?\DateTimeImmutable, 1: ?string, 2: ?\DateTimeImmutable, 3: ?string}
	 */
	private function muteCursor(
		MuteService $mutes,
		string $userId,
		?string $maxId,
		?string $sinceId,
	): array {
		if ($maxId !== null && $maxId !== '' && $sinceId !== null && $sinceId !== '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforeActorId = null;
		if ($maxId !== null && $maxId !== '') {
			$mute = $this->muteCursorMute($mutes, $userId, $maxId);
			$before = $mute->createdAt;
			$beforeActorId = $mute->actorId;
		}

		$after = null;
		$afterActorId = null;
		if ($sinceId !== null && $sinceId !== '') {
			$mute = $this->muteCursorMute($mutes, $userId, $sinceId);
			$after = $mute->createdAt;
			$afterActorId = $mute->actorId;
		}

		return [$before, $beforeActorId, $after, $afterActorId];
	}

	private function muteCursorMute(MuteService $mutes, string $userId, string $actorId): Mute
	{
		$mute = $mutes->find($userId, $actorId);
		if ($mute === null) {
			throw new MastodonRequestException(404, 'not_found', 'Mute cursor not found.');
		}

		return $mute;
	}

	private function requireBookmarks(): BookmarkRepository
	{
		if ($this->bookmarks === null) {
			throw new MastodonRequestException(
				503,
				'bookmarks_not_configured',
				'Bookmark storage is not configured.',
			);
		}

		return $this->bookmarks;
	}

	/**
	 * Resolves one status-id cursor to the caller's bookmark timestamp.
	 *
	 * @return array{0: ?\DateTimeImmutable, 1: ?string, 2: ?\DateTimeImmutable, 3: ?string}
	 */
	private function bookmarkCursor(
		BookmarkRepository $bookmarks,
		string $userId,
		?string $maxId,
		?string $sinceId,
	): array {
		if ($maxId !== null && $maxId !== '' && $sinceId !== null && $sinceId !== '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforePostId = null;
		if ($maxId !== null && $maxId !== '') {
			$bookmark = $this->bookmarkCursorBookmark($bookmarks, $userId, $maxId);
			$before = $bookmark->createdAt;
			$beforePostId = $bookmark->postId;
		}

		$after = null;
		$afterPostId = null;
		if ($sinceId !== null && $sinceId !== '') {
			$bookmark = $this->bookmarkCursorBookmark($bookmarks, $userId, $sinceId);
			$after = $bookmark->createdAt;
			$afterPostId = $bookmark->postId;
		}

		return [$before, $beforePostId, $after, $afterPostId];
	}

	private function bookmarkCursorBookmark(
		BookmarkRepository $bookmarks,
		string $userId,
		string $postId,
	): Bookmark {
		$bookmark = $bookmarks->find($userId, $postId);
		if ($bookmark === null) {
			throw new MastodonRequestException(404, 'not_found', 'Status cursor not found.');
		}

		return $bookmark;
	}

	/**
	 * Maps the Mastodon `poll` parameter into the core value object.
	 *
	 * `expires_in` wins when both expiration forms are present. The bounds are
	 * the same values the instance endpoint advertises, so a client cannot
	 * create a poll the server would describe as unsupported.
	 *
	 * @param array<string, mixed> $input
	 */
	private function pollFromInput(array $input): Poll
	{
		return $this->pollSpecFromInput($input)->resolve($this->now());
	}

	/**
	 * The raw Mastodon `poll` parameter as an unresolved spec.
	 *
	 * A scheduled status keeps `expires_in` relative: the poll's lifetime
	 * starts when the post is published, not when it is queued.
	 *
	 * @param array<string, mixed> $input
	 */
	public function scheduledPollSpec(array $input): ScheduledPoll
	{
		return $this->pollSpecFromInput($input);
	}

	/**
	 * @param array<string, mixed> $input
	 */
	private function pollSpecFromInput(array $input): ScheduledPoll
	{
		$rawOptions = $input['options'] ?? null;
		if (!is_array($rawOptions) || !array_is_list($rawOptions)) {
			throw new MastodonRequestException(422, 'validation_failed', 'poll options must be a list.');
		}

		$options = [];
		foreach ($rawOptions as $rawOption) {
			if (!is_string($rawOption)) {
				throw new MastodonRequestException(422, 'validation_failed', 'poll options must be strings.');
			}

			$title = trim($rawOption);
			if ($title === '') {
				throw new MastodonRequestException(422, 'validation_failed', 'A poll option must not be empty.');
			}

			if (mb_strlen($title) > PollOption::MAX_TITLE_LENGTH) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'A poll option may be at most ' . PollOption::MAX_TITLE_LENGTH . ' characters long.',
				);
			}

			try {
				$options[] = new PollOption($title);
			} catch (InvalidArgumentException $exception) {
				throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
			}
		}

		if (count($options) < Poll::MIN_OPTIONS || count($options) > Poll::MAX_OPTIONS) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'A poll needs between ' . Poll::MIN_OPTIONS . ' and ' . Poll::MAX_OPTIONS . ' options.',
			);
		}

		[$expiresIn, $expiresAt] = $this->pollExpirySpec($input);

		return new ScheduledPoll(
			options: $options,
			multiple: $this->pollBoolean($input['multiple'] ?? false, 'multiple'),
			hideTotals: $this->pollBoolean($input['hide_totals'] ?? false, 'hide_totals'),
			expiresInSeconds: $expiresIn,
			expiresAt: $expiresAt,
		);
	}

	/**
	 * Exactly one expiry form, validated but not yet resolved against a
	 * publication time.
	 *
	 * @param array<string, mixed> $input
	 * @return array{?int, ?DateTimeImmutable}
	 */
	private function pollExpirySpec(array $input): array
	{
		$now = $this->now();
		$expiresIn = $input['expires_in'] ?? null;
		if ($expiresIn !== null) {
			if (!is_int($expiresIn) && !(is_string($expiresIn) && preg_match('/^\d+$/', trim($expiresIn)) === 1)) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'poll expires_in must be an integer number of seconds.',
				);
			}

			$seconds = (int) $expiresIn;
			if ($seconds < Poll::MIN_EXPIRY_SECONDS || $seconds > Poll::MAX_EXPIRY_SECONDS) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'poll expires_in must be between ' . Poll::MIN_EXPIRY_SECONDS
						. ' and ' . Poll::MAX_EXPIRY_SECONDS . ' seconds.',
				);
			}

			return [$seconds, null];
		}

		$expiresAt = $input['expires_at'] ?? null;
		if (is_string($expiresAt) && trim($expiresAt) !== '') {
			try {
				$parsed = Time::toSecondPrecision(new DateTimeImmutable(trim($expiresAt)));
			} catch (\Exception) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'poll expires_at must be a valid date and time.',
				);
			}

			$seconds = $parsed->getTimestamp() - $now->getTimestamp();
			if ($seconds < Poll::MIN_EXPIRY_SECONDS || $seconds > Poll::MAX_EXPIRY_SECONDS) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'poll expiry must be between ' . Poll::MIN_EXPIRY_SECONDS
						. ' and ' . Poll::MAX_EXPIRY_SECONDS . ' seconds from now.',
				);
			}

			return [null, $parsed];
		}

		throw new MastodonRequestException(
			422,
			'validation_failed',
			'poll expires_in or expires_at is required.',
		);
	}

	private function pollBoolean(mixed $value, string $field): bool
	{
		if (is_bool($value)) {
			return $value;
		}

		if (is_int($value) && ($value === 0 || $value === 1)) {
			return $value === 1;
		}

		if (is_string($value)) {
			$normalized = strtolower(trim($value));
			if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
				return true;
			}

			if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
				return false;
			}
		}

		throw new MastodonRequestException(422, 'validation_failed', 'poll ' . $field . ' must be a boolean.');
	}

	private function now(): DateTimeImmutable
	{
		return Time::toSecondPrecision(($this->clock ?? new SystemClock())->now());
	}

	/**
	 * Drops posts whose author — or a remote parent author — sits on a domain
	 * the signed-in reader personally hid. Anonymous reads skip the lookup;
	 * the hide is a display rule, never an authorization change.
	 *
	 * @param list<Post> $posts
	 *
	 * @return list<Post>
	 */
	private function withoutHiddenDomains(array $posts, ?string $userId): array
	{
		if ($userId === null || $this->hiddenDomains === null) {
			return $posts;
		}

		$hidden = $this->hiddenDomains->domainsFor($userId);
		if ($hidden === []) {
			return $posts;
		}

		return array_values(array_filter(
			$posts,
			static fn (Post $post): bool => !DomainHides::actorIsHidden($hidden, $post->authorId)
				&& ($post->remoteParentAuthorId === null
					|| !DomainHides::actorIsHidden($hidden, $post->remoteParentAuthorId)),
		));
	}

	/**
	 * Pages a stable account-id list with the Mongo-style id cursors Mastodon
	 * clients take from the Link header. The cursor must be part of this exact
	 * collection: a stale id from another account or page is a 404, not an
	 * accidental offset.
	 *
	 * @param list<string> $accountIds newest first
	 *
	 * @return list<array<string, mixed>>
	 */
	private function accountPage(
		array $accountIds,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$max = $maxId !== null && $maxId !== '' ? $maxId : null;
		$since = $sinceId !== null && $sinceId !== ''
			? $sinceId
			: ($minId !== null && $minId !== '' ? $minId : null);

		if ($max !== null && $since !== null) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$cursor = $max ?? $since;
		if ($cursor !== null) {
			$index = array_search($cursor, $accountIds, true);
			if ($index === false) {
				throw new MastodonRequestException(404, 'not_found', 'Account cursor not found.');
			}

			$accountIds = $max !== null
				? array_slice($accountIds, $index + 1)
				: array_slice($accountIds, 0, $index);
		}

		$page = array_slice($accountIds, 0, $this->clampAccountList($limit));

		return array_map(
			fn (string $accountId): array => $this->presenter->actorAccount($accountId),
			$page,
		);
	}

	/**
	 * One cursor page of an already-projected engagement list
	 * (`reblogged_by`/`favourited_by`). The cursor is the account id, in
	 * the same newest-first order the list presents; `since_id` and
	 * `min_id` are the same forward cursor. Unknown cursors fail closed
	 * with 404 instead of silently restarting the list.
	 *
	 * @param list<array<string, mixed>> $accounts
	 *
	 * @return list<array<string, mixed>>
	 */
	private function engagementPage(
		array $accounts,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$max = $maxId !== null && $maxId !== '' ? $maxId : null;
		$since = $sinceId !== null && $sinceId !== ''
			? $sinceId
			: ($minId !== null && $minId !== '' ? $minId : null);

		if ($max !== null && $since !== null) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$cursor = $max ?? $since;
		if ($cursor !== null) {
			$index = null;
			foreach ($accounts as $position => $account) {
				if ((string) $account['id'] === $cursor) {
					$index = $position;
					break;
				}
			}
			if ($index === null) {
				throw new MastodonRequestException(404, 'not_found', 'Account cursor not found.');
			}

			$accounts = $max !== null
				? array_slice($accounts, $index + 1)
				: array_slice($accounts, 0, $index);
		}

		return array_slice($accounts, 0, $this->clamp($limit));
	}

	/**
	 * @return array{0: ?\DateTimeImmutable, 1: ?string, 2: ?\DateTimeImmutable, 3: ?string}
	 */
	private function cursor(?string $maxId, ?string $sinceId): array
	{
		if ($maxId !== null && $maxId !== '' && $sinceId !== null && $sinceId !== '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforeId = null;
		if ($maxId !== null && $maxId !== '') {
			$post = $this->cursorPost($maxId);
			$before = $post->publishedAt;
			$beforeId = $post->id;
		}

		$after = null;
		$afterId = null;
		if ($sinceId !== null && $sinceId !== '') {
			$post = $this->cursorPost($sinceId);
			$after = $post->publishedAt;
			$afterId = $post->id;
		}

		return [$before, $beforeId, $after, $afterId];
	}

	private function cursorPost(string $id): Post
	{
		$post = $this->posts->find($id);
		if ($post === null || $post->isDeleted() || !$post->visibility->mayListPublicly()) {
			throw new MastodonRequestException(404, 'not_found', 'Status cursor not found.');
		}

		return $post;
	}

	private function requireLocalAccount(string $accountId): void
	{
		if ($this->localActors !== null && !$this->localActors->has($accountId)) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}
	}
}
