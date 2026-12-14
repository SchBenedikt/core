<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Atproto\AtprotoFollowRepository;
use AlohaSocial\Core\Domain\Conversation\Conversation;
use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileWriter;
use AlohaSocial\Core\Domain\Federation\LocalActorSearch;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostImporter;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\PollVoteRepository;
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
use AlohaSocial\Core\Domain\Timeline\FeedPreferenceRepository;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Storage\StorageException;
use AlohaSocial\Core\Service\AccountListService;
use AlohaSocial\Core\Service\AccountNoteService;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\BlockService;
use AlohaSocial\Core\Service\BoostService;
use AlohaSocial\Core\Service\ConversationService;
use AlohaSocial\Core\Service\EmojiService;
use AlohaSocial\Core\Service\EndorsementService;
use AlohaSocial\Core\Service\FamiliarFollowersService;
use AlohaSocial\Core\Service\FeaturedTagService;
use AlohaSocial\Core\Service\FeedMarkerService;
use AlohaSocial\Core\Service\FollowRequestService;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\NotificationService;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Service\Federation\ActorProfileUpdateService;
use AlohaSocial\Core\Service\Federation\RemotePollService;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\MuteService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Service\TimelineService;
use AlohaSocial\Core\Service\UserPreferenceService;
use AlohaSocial\Core\Service\Translation\TranslationFailedException;
use AlohaSocial\Core\Service\Translation\TranslationService;
use AlohaSocial\Core\Service\Translation\TranslationUnavailableException;
use AlohaSocial\Core\Service\Translation\UnsupportedTranslationLanguageException;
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

	public const DEFAULT_ACCOUNT_LIST_LIMIT = 40;

	public const MAX_ACCOUNT_LIST_LIMIT = 80;

	public const DEFAULT_NOTIFICATION_COUNT_LIMIT = 100;

	public const MAX_NOTIFICATION_COUNT_LIMIT = 1000;

	// Endpoint clusters extracted from this facade (which was 5655
	// lines): each owns one API area with verbatim-moved bodies and the
	// same service instances wired below, so behaviour is unchanged.
	// Shared plumbing lives in MastodonSupport. The public methods that
	// moved keep delegating stubs under their original docblocks.
	private readonly MastodonSupport $support;

	private readonly MastodonNotifications $notificationsEndpoint;

	private readonly MastodonPolls $pollsEndpoint;

	private readonly MastodonLists $listsEndpoint;

	private readonly MastodonConversations $conversationsEndpoint;

	private readonly MastodonSocialGraph $socialGraphEndpoint;

	private readonly MastodonTags $tagsEndpoint;

	private readonly MastodonTimelines $timelinesEndpoint;

	private readonly MastodonStatuses $statusesEndpoint;

	private readonly MastodonSearch $searchEndpoint;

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
		$this->support = new MastodonSupport(
			$this->config,
			$this->posts,
			$this->postService,
			$this->presenter,
			$this->localActors,
			$this->clock,
			$this->reactions,
			$this->remotePolls,
			$this->hiddenDomains,
			$this->remoteActors,
			$this->aiContent,
			$this->userPreferences,
			$this->feedPreferences,
		);
		$this->notificationsEndpoint = new MastodonNotifications(
			$this->support,
			$this->notifications,
			$this->mutes,
			$this->posts,
			$this->remotePosts,
			$this->reactions,
			$this->presenter,
			$this->feedMarkers,
			$this->clock,
		);
		$this->pollsEndpoint = new MastodonPolls(
			$this->support,
			$this->posts,
			$this->presenter,
			$this->pollVotes,
			$this->remotePolls,
			$this->followingRepository,
		);
		$this->listsEndpoint = new MastodonLists(
			$this->support,
			$this->lists,
			$this->posts,
			$this->boosts,
			$this->remotePosts,
			$this->mutes,
			$this->relationships,
			$this->localActors,
			$this->followingRepository,
			$this->atprotoFollows,
			$this->blocks,
			$this->inboundBlocks,
			$this->presenter,
		);
		$this->conversationsEndpoint = new MastodonConversations(
			$this->support,
			$this->conversations,
			$this->posts,
			$this->presenter,
		);
		$this->socialGraphEndpoint = new MastodonSocialGraph(
			$this->support,
			$this->relationships,
			$this->federatedFollowing,
			$this->followingRepository,
			$this->blockService,
			$this->blocks,
			$this->inboundBlocks,
			$this->mutes,
			$this->followRequests,
			$this->accountNotes,
			$this->endorsements,
			$this->localActors,
			$this->presenter,
		);
		$this->tagsEndpoint = new MastodonTags(
			$this->support,
			$this->featuredTags,
			$this->followedHashtags,
			$this->trends,
		);
		$this->statusesEndpoint = new MastodonStatuses(
			$this->support,
			$this->pollsEndpoint,
			$this->posts,
			$this->postService,
			$this->presenter,
			$this->boosts,
			$this->favourites,
			$this->bookmarks,
			$this->boostService,
			$this->remotePosts,
			$this->reactionStore,
			$this->notifications,
		);
		$this->timelinesEndpoint = new MastodonTimelines(
			$this->support,
			$this->config,
			$this->posts,
			$this->presenter,
			$this->homeTimelines,
			$this->boosts,
			$this->remotePosts,
			$this->followingRepository,
			$this->relationships,
			$this->atprotoFollows,
		);
		$this->searchEndpoint = new MastodonSearch(
			$this->support,
			$this->statusesEndpoint,
			$this->presenter,
			$this->searchPosts,
			$this->searchActors,
			$this->trends,
			$this->remoteAccountSearch,
			$this->blocks,
			$this->inboundBlocks,
			$this->followingRepository,
			$this->relationships,
			$this->hiddenDomains,
			$this->remotePosts,
			$this->remotePostImporter,
			$this->mutes,
		);
	}

	public function isEnabled(): bool
	{
		return $this->support->isEnabled();
	}

	public function requireEnabled(): void
	{
		$this->support->requireEnabled();
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function publicTimeline(int $limit, ?string $maxId, ?string $sinceId, ?string $minId, ?string $userId = null): array
	{
		return $this->timelinesEndpoint->publicTimeline($limit, $maxId, $sinceId, $minId, $userId);
	}

	/**
	 * Public local statuses carrying a hashtag, in the Mastodon status shape.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function hashtagTimeline(string $tag, int $limit, ?string $maxId, ?string $userId, ?string $sinceId = null, ?string $minId = null): array
	{
		return $this->timelinesEndpoint->hashtagTimeline($tag, $limit, $maxId, $userId, $sinceId, $minId);
	}

	/**
	 * The authenticated account's combined local and followed-remote timeline.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function homeTimeline(string $userId, int $limit, ?string $maxId, ?string $sinceId, ?string $minId = null): array
	{
		return $this->timelinesEndpoint->homeTimeline($userId, $limit, $maxId, $sinceId, $minId);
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
		$this->support->requireEnabled();
		if ($this->support->isRemoteActorTarget($accountId)) {
			return $this->remoteAccountStatuses(
				$accountId,
				$limit,
				$maxId,
				$sinceId,
				$minId,
				$viewerId,
			);
		}

		$this->support->requireLocalAccount($accountId);
		[$before, $beforeId, $after, $afterId] = $this->support->cursor($maxId, $sinceId ?? $minId);

		$includeFollowers = $viewerId !== null
			&& ($viewerId === $accountId
				|| $this->relationships?->isLocalFollower($viewerId, $accountId) === true);

		$posts = $this->posts->authorTimeline(
			$accountId,
			$this->support->clamp($limit),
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

		$scan = max(100, $this->support->clamp($limit) * 4);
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
						$this->support->withRemotePoll($original, $object, $viewerId),
					);
				}
				continue;
			}

			$remote = $job['post'];
			$status = $statuses[$remote->activityId] ?? null;
			if ($status !== null) {
				$result[] = $this->support->withRemotePoll($status, $remote, $viewerId);
			}
		}

		return array_slice($result, 0, $this->support->clamp($limit));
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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($accountId);

		return $this->presenter->account($accountId);
	}

	/**
	 * Look up a local account or resolve one exact remote Mastodon handle.
	 *
	 * @return array<string, mixed>
	 */
	public function lookupAccount(string $userId, string $acct): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($accountId);
		$relationships = $this->socialGraphEndpoint->requireRelationships();

		if ($this->profiles?->profile($accountId)?->hideCollections === true && $viewerId !== $accountId) {
			return [];
		}

		return $this->support->accountPage(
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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($accountId);
		$relationships = $this->socialGraphEndpoint->requireRelationships();

		if ($this->profiles?->profile($accountId)?->hideCollections === true && $viewerId !== $accountId) {
			return [];
		}

		return $this->support->accountPage(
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
		return $this->statusesEndpoint->status($postId, $viewerId);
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
		$this->support->requireEnabled();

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
		$this->support->requireEnabled();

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
		$this->support->requireEnabled();
		if ($this->support->isRemoteObjectTarget($postId)) {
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
		return $this->statusesEndpoint->context($postId, $viewerId);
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
			return $this->statusesEndpoint->statusRebloggers($postId, $viewerId, $limit, $maxId, $sinceId, $minId);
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
			return $this->statusesEndpoint->statusFavouriters($postId, $viewerId, $limit, $maxId, $sinceId, $minId);
		}

	/**
	 * Reblogs a visible local status; a repeat is idempotent.
	 *
	 * @return array<string, mixed>
	 */
	public function reblogStatus(string $userId, string $postId): array
	{
		return $this->statusesEndpoint->reblogStatus($userId, $postId);
	}

	/**
	 * Removes the caller's reblog; an absent reblog is a successful no-op.
	 *
	 * @return array<string, mixed>
	 */
	public function unreblogStatus(string $userId, string $postId): array
	{
		return $this->statusesEndpoint->unreblogStatus($userId, $postId);
	}

	/**
	 * Reads one local poll, including the viewer's own choices when the host
	 * supplied an authenticated user id.
	 *
	 * @return array<string, mixed>
	 */
	public function showPoll(string $pollId, ?string $viewerId): array
	{
		return $this->pollsEndpoint->showPoll($pollId, $viewerId);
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
		return $this->pollsEndpoint->votePoll($userId, $pollId, $choices);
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
		return $this->statusesEndpoint->createStatus($userId, $content, $visibility, $spoilerText, $mediaIds, $idempotencyKey, $poll, $inReplyToId, $recipientIds, $quotedStatusId, $language);
	}

	public function deleteStatus(string $userId, string $postId): void
	{
		$this->statusesEndpoint->deleteStatus($userId, $postId);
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
		return $this->statusesEndpoint->updateStatus($userId, $postId, $content, $spoilerProvided, $spoilerText, $mediaIds, $language, $languageProvided);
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
		return $this->statusesEndpoint->favouriteStatus($userId, $postId);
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
		return $this->statusesEndpoint->unfavouriteStatus($userId, $postId);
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
		return $this->statusesEndpoint->bookmarkStatus($userId, $postId);
	}

	/**
	 * Removes the caller's bookmark; an absent bookmark is a successful no-op.
	 *
	 * @return array<string, mixed>
	 */
	public function unbookmarkStatus(string $userId, string $postId): array
	{
		return $this->statusesEndpoint->unbookmarkStatus($userId, $postId);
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
		return $this->statusesEndpoint->bookmarks($userId, $limit, $maxId, $sinceId, $minId);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function lists(string $userId): array
	{
		return $this->listsEndpoint->lists($userId);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function list(string $userId, string $listId): array
	{
		return $this->listsEndpoint->list($userId, $listId);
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
		return $this->listsEndpoint->createList($userId, $title, $repliesPolicy, $exclusive);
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
		return $this->listsEndpoint->updateList($userId, $listId, $title, $repliesPolicy, $exclusive);
	}

	public function deleteList(string $userId, string $listId): void
	{
		$this->listsEndpoint->deleteList($userId, $listId);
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
		return $this->listsEndpoint->listAccounts($userId, $listId, $limit, $maxId, $sinceId, $minId);
	}

	/**
	 * @param list<string> $accountIds
	 */
	public function addListAccounts(string $userId, string $listId, array $accountIds): void
	{
		$this->listsEndpoint->addListAccounts($userId, $listId, $accountIds);
	}

	/**
	 * @param list<string> $accountIds
	 */
	public function removeListAccounts(string $userId, string $listId, array $accountIds): void
	{
		$this->listsEndpoint->removeListAccounts($userId, $listId, $accountIds);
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
		return $this->listsEndpoint->listTimeline($userId, $listId, $limit, $maxId, $sinceId, $minId);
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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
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
		return $this->socialGraphEndpoint->followAccount($userId, $targetId);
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
		return $this->socialGraphEndpoint->unfollowAccount($userId, $targetId);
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
		return $this->socialGraphEndpoint->muteAccount($userId, $targetId, $notifications, $duration);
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
		return $this->socialGraphEndpoint->unmuteAccount($userId, $targetId);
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
		return $this->socialGraphEndpoint->mutes($userId, $limit, $maxId, $sinceId, $minId);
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
		return $this->socialGraphEndpoint->blockAccount($userId, $targetId);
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
		return $this->socialGraphEndpoint->unblockAccount($userId, $targetId);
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
		return $this->socialGraphEndpoint->blocks($userId, $limit, $maxId, $sinceId, $minId);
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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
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
				updatedAt: $this->support->now(),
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
	 * @param list<string> $targetIds
	 *
	 * @return list<array<string, mixed>>
	 */
	public function relationships(string $userId, array $targetIds): array
	{
		return $this->socialGraphEndpoint->relationships($userId, $targetIds);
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
		return $this->socialGraphEndpoint->followRequests($userId, $limit, $maxId, $sinceId, $minId);
	}

	/** @return array<string, mixed> */
	public function authorizeFollowRequest(string $userId, string $accountId): array
	{
		return $this->socialGraphEndpoint->authorizeFollowRequest($userId, $accountId);
	}

	/** @return array<string, mixed> */
	public function rejectFollowRequest(string $userId, string $accountId): array
	{
		return $this->socialGraphEndpoint->rejectFollowRequest($userId, $accountId);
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
		return $this->notificationsEndpoint->notifications($userId, $limit, $maxId, $sinceId, $minId, $types, $excludeTypes, $accountId);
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
		return $this->notificationsEndpoint->groupedNotifications($userId, $limit, $maxId, $sinceId, $minId, $types, $excludeTypes, $expandAccounts, $groupedTypes, $oldestNotificationId, $accountId);
	}

	/**
	 * `GET /markers`: every supported feed's read anchor. Unset feeds
	 * report a null `last_read_id`, matching the reference shape.
	 *
	 * @return array<string, array{last_read_id: ?string}>
	 */
	public function markers(string $userId): array
	{
		return $this->notificationsEndpoint->markers($userId);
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
		return $this->notificationsEndpoint->updateMarkers($userId, $body);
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
		return $this->notificationsEndpoint->notificationById($userId, $id);
	}

	/**
	 * Dismisses one notification by setting its durable read marker.
	 *
	 * The id is scoped to the caller. A missing or foreign id is a 404; a
	 * repeat dismiss of the caller's already-read row is a successful no-op.
	 */
	public function dismissNotification(string $userId, string $id): void
	{
		$this->notificationsEndpoint->dismissNotification($userId, $id);
	}

	/**
	 * Marks every unread notification of the caller as read.
	 *
	 * Repeating clear is a successful no-op. New notifications recorded after
	 * the clear are unread again because they are new rows.
	 */
	public function clearNotifications(string $userId): void
	{
		$this->notificationsEndpoint->clearNotifications($userId);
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
		return $this->notificationsEndpoint->notificationUnreadCount($userId, $limit, $types, $excludeTypes, $accountId);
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
		return $this->notificationsEndpoint->groupedNotificationUnreadCount($userId, $limit, $groupedTypes, $types, $excludeTypes, $accountId);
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
		return $this->notificationsEndpoint->groupedNotification($userId, $groupKey, $expandAccounts);
	}

	/**
	 * Dismisses every unread notification belonging to one derived group key.
	 *
	 * Like the reference `destroy_all`, an unknown or empty group is a
	 * successful no-op rather than a 404.
	 */
	public function dismissGroupedNotification(string $userId, string $groupKey): void
	{
		$this->notificationsEndpoint->dismissGroupedNotification($userId, $groupKey);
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
		return $this->searchEndpoint->search($userId, $query, $type, $limit, $offset, $following, $resolve, $accountId);
	}

	/**
	 * `GET /trends/tags` — top hashtags over the last seven days with their
	 * per-day uses and distinct-author counts.
	 *
	 * @return list<array{name: string, url: string, history: list<array{day: string, accounts: int, uses: int}>}>
	 */
	public function trendsTags(int $limit): array
	{
		return $this->tagsEndpoint->trendsTags($limit);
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
		return $this->tagsEndpoint->featuredTags($userId);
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
		return $this->tagsEndpoint->featureTag($userId, $name);
	}

	/**
	 * `DELETE /featured_tags/{id}` — unpin a hashtag. `{id}` is the tag name,
	 * with or without its `#`; a tag that is absent and a tag that belongs
	 * to somebody else are the same 404 because every write is owner-scoped.
	 */
	public function unfeatureTag(string $userId, string $id): void
	{
		$this->tagsEndpoint->unfeatureTag($userId, $id);
	}

	/**
	 * `GET /featured_tags/suggestions` — hashtags the signed-in account
	 * posts with most that it has not featured.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function featuredTagSuggestions(string $userId): array
	{
		return $this->tagsEndpoint->featuredTagSuggestions($userId);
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
		return $this->tagsEndpoint->accountFeaturedTags($accountId, $viewerId);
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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$notes = $this->requireAccountNotes();
		$targetId = $this->socialGraphEndpoint->requireAccountTarget($targetId);

		try {
			$notes->set($userId, $targetId, $comment);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->socialGraphEndpoint->accountRelationship($userId, $targetId);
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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$endorsements = $this->requireEndorsements();
		$targetId = $this->socialGraphEndpoint->requireAccountTarget($targetId);

		try {
			$endorsements->endorse($userId, $targetId);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->socialGraphEndpoint->accountRelationship($userId, $targetId);
	}

	/**
	 * `POST /accounts/{id}/unpin` — stop featuring an account. Unfeaturing
	 * one that was not featured is a successful no-op.
	 *
	 * @return array<string, mixed> the updated relationship
	 */
	public function unpinAccount(string $userId, string $targetId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$endorsements = $this->requireEndorsements();
		$targetId = $this->socialGraphEndpoint->requireAccountTarget($targetId);

		try {
			$endorsements->unendorse($userId, $targetId);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->socialGraphEndpoint->accountRelationship($userId, $targetId);
	}

	/**
	 * `GET /endorsements` — the accounts the signed-in account features,
	 * newest first. Only the viewer's own endorsements are listed.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function endorsements(string $userId, int $limit, int $offset = 0): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$endorsements = $this->requireEndorsements();

		$limit = max(1, min($limit, 80));

		$entities = [];
		foreach ($endorsements->list($userId, $limit, $offset) as $endorsement) {
			$targetId = $endorsement->targetId;
			if ($this->localActors?->has($targetId) !== true && !$this->support->isRemoteActorId($targetId)) {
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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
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
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		return $this->presenter->account($userId);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function instance(): array
	{
		$this->support->requireEnabled();

		return $this->presenter->instance();
	}

	public function clamp(int $limit): int
	{
		return $this->support->clamp($limit);
	}

	public function clampAccountList(int $limit): int
	{
		return $this->support->clampAccountList($limit);
	}

	public function baseUrl(): string
	{
		return $this->support->baseUrl();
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
		return $this->conversationsEndpoint->conversations($userId, $limit, $maxId, $sinceId, $minId);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function conversation(string $userId, string $conversationId): array
	{
		return $this->conversationsEndpoint->conversation($userId, $conversationId);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function conversationEntity(Conversation $conversation, string $userId): array
	{
		return $this->conversationsEndpoint->conversationEntity($conversation, $userId);
	}

	/**
	 * `{count}` — conversations holding an unread message, capped at 99.
	 */
	public function conversationUnreadCount(string $userId): int
	{
		return $this->conversationsEndpoint->conversationUnreadCount($userId);
	}

	/**
	 * Marks every unread conversation read; answers `{count}`.
	 */
	public function readAllConversations(string $userId): int
	{
		return $this->conversationsEndpoint->readAllConversations($userId);
	}

	/**
	 * Removes the thread from the account's list; no message is deleted.
	 */
	public function deleteConversation(string $userId, string $conversationId): void
	{
		$this->conversationsEndpoint->deleteConversation($userId, $conversationId);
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
		return $this->pollsEndpoint->scheduledPollSpec($input);
	}

}
