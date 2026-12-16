<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Account\FeaturedTag;
use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\BatchLocalActorProfiles;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiTag;
use AlohaSocial\Core\Domain\Federation\RemoteEventMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkCard;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Notification\Notification;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\Hashtags;
use AlohaSocial\Core\Domain\Post\Poll;
use AlohaSocial\Core\Domain\Post\PollOption;
use AlohaSocial\Core\Domain\Post\PollVote;
use AlohaSocial\Core\Domain\Post\PollVoteRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostPinRepository;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Search\RemoteActorProfile;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\EmojiService;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\LinkCard\LinkCardService;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\MuteService;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Service\UserPreferenceService;
use DateTimeImmutable;

/**
 * Maps core posts and accounts to Mastodon API shapes.
 *
 * This is a read-side adapter only: it never creates a second post model. The
 * account is intentionally minimal because profile detail fields belong to the
 * host; the local id, handle, URL and counts are the fields a Mastodon client
 * needs to render a status or a local profile.
 */
final class MastodonPresenter
{
	/**
	 * Upper bound on mention anchors projected from one remote object's
	 * stored markup; the origin's own mention list is not persisted.
	 */
	private const MAX_REMOTE_MENTIONS = 20;

	public function __construct(
		private readonly InstanceInfo $instance,
		private readonly ActivityFactory $activities,
		private readonly ?MediaService $media = null,
		private readonly ?FavouriteRepository $favourites = null,
		private readonly ?LocalRelationshipService $relationships = null,
		private readonly ?LocalActorDirectory $localActors = null,
		private readonly ?Clock $clock = null,
		private readonly ?PollVoteRepository $pollVotes = null,
		private readonly ?PostRepository $posts = null,
		private readonly ?BoostRepository $boosts = null,
		private readonly ?BookmarkRepository $bookmarks = null,
		private readonly ?MuteService $mutes = null,
		private readonly ?ReactionService $reactions = null,
		private readonly ?LocalActorProfileProvider $profiles = null,
		private readonly ?PostPinRepository $pins = null,
		private readonly ?RemotePostRepository $remotePosts = null,
		private readonly ?RemotePostAccess $remoteAccess = null,
		private readonly ?LinkCardService $linkCards = null,
		private readonly ?EmojiService $emojis = null,
		private readonly ?RemoteEmojiRepository $remoteEmojiTags = null,
		private readonly ?UserPreferenceService $userPreferences = null,
		private readonly ?AiContentService $aiContent = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function account(string $userId, ?int $followersCount = null, ?int $followingCount = null, ?LocalActorProfile $profile = null, bool $profileLoaded = false): array
	{
		$url = $this->baseUrl() . '/@' . rawurlencode($userId);
		if (!$profileLoaded) {
			$profile = $this->profiles?->profile($userId);
		}

		return $this->accountShape(
			$userId,
			$userId,
			$userId,
			$url,
			$followersCount ?? ($this->relationships?->followersCount($userId) ?? 0),
			$followingCount ?? ($this->relationships?->followingCount($userId) ?? 0),
			$profile,
		);
	}

	/**
	 * Account projections for a page of local user ids, with follower and
	 * following counts loaded in one batch when the relationship service
	 * supports it; identical to calling account() per id.
	 *
	 * @param list<string> $userIds
	 * @return array<string, array<string, mixed>> keyed by user id
	 */
	public function accountsForUsers(array $userIds): array
	{
		return $this->localAccounts($userIds);
	}

	/**
	 * @param list<string> $userIds
	 * @return array<string, array<string, mixed>> keyed by user id
	 */
	private function localAccounts(array $userIds): array
	{
		$userIds = array_values(array_unique($userIds));
		$counts = $userIds === [] ? [] : ($this->relationships?->countsForUsers($userIds) ?? []);
		$profiles = $this->profiles instanceof BatchLocalActorProfiles
			? $this->profiles->profilesForUsers($userIds)
			: null;

		$accounts = [];
		foreach ($userIds as $userId) {
			$accounts[$userId] = $this->account(
				$userId,
				$counts[$userId]['followers'] ?? null,
				$counts[$userId]['following'] ?? null,
				$profiles[$userId] ?? null,
				$profiles !== null,
			);
		}

		return $accounts;
	}

	/**
	 * Account projections keyed by actor id/href for a page: local actors
	 * resolve through account() with batched counts, remote actors keep
	 * the actorAccount() projection — identical to calling actorAccount()
	 * per id.
	 *
	 * @param list<string> $actorIds
	 * @return array<string, array<string, mixed>> keyed by actor id/href
	 */
	public function actorAccountsFor(array $actorIds): array
	{
		return $this->accountsByActorId($actorIds);
	}

	/**
	 * @param list<string> $actorIds
	 * @return array<string, array<string, mixed>> keyed by actor id/href
	 */
	private function accountsByActorId(array $actorIds): array
	{
		$actorIds = array_values(array_unique($actorIds));
		$localIdByActorId = [];
		$localIds = [];
		foreach ($actorIds as $actorId) {
			$localId = $this->localActors?->has($actorId) === true ? $actorId : $this->localActorId($actorId);
			$localIdByActorId[$actorId] = $localId;
			if ($localId !== null) {
				$localIds[$localId] = true;
			}
		}
		$counts = $localIds === [] ? [] : ($this->relationships?->countsForUsers(array_keys($localIds)) ?? []);
		$profiles = $this->profiles instanceof BatchLocalActorProfiles && $localIds !== []
			? $this->profiles->profilesForUsers(array_keys($localIds))
			: null;

		$accounts = [];
		foreach ($actorIds as $actorId) {
			$localId = $localIdByActorId[$actorId];
			$accounts[$actorId] = $localId !== null
				? $this->account($localId, $counts[$localId]['followers'] ?? null, $counts[$localId]['following'] ?? null, $profiles[$localId] ?? null, $profiles !== null)
				: $this->actorAccount($actorId);
		}

		return $accounts;
	}

	/** @return array<string, mixed> */
	public function remoteAccount(RemoteActorProfile $profile): array
	{
		$separator = strrpos($profile->handle, '@');
		$username = $separator === false ? $profile->handle : substr($profile->handle, 0, $separator);
		$createdAt = $profile->createdAt?->format('Y-m-d\\TH:i:s.000\\Z') ?? '1970-01-01T00:00:00.000Z';

		return [
			'id' => $profile->actorId,
			'username' => $username,
			'acct' => $profile->handle,
			'display_name' => $profile->displayName,
			'locked' => $profile->locked,
			'bot' => $profile->bot,
			'discoverable' => $profile->discoverable,
			'group' => $profile->group,
			'created_at' => $createdAt,
			'note' => $this->html($profile->summary),
			'url' => $profile->actorId,
			'avatar' => $profile->avatarUrl ?? '',
			'avatar_static' => $profile->avatarUrl ?? '',
			'header' => $profile->headerUrl ?? '',
			'header_static' => $profile->headerUrl ?? '',
			'followers_count' => 0,
			'following_count' => 0,
			'statuses_count' => 0,
			'last_status_at' => null,
			'noindex' => false,
			'emojis' => [],
			'fields' => [],
		];
	}

	/**
	 * @return array<string, mixed>
	 * @param Post|array<string, mixed>|null $status
	 */
	public function notification(Notification $notification, Post|array|null $status = null): array
	{
		$result = [
			'id' => $notification->id,
			'type' => $notification->type->value,
			'created_at' => $notification->createdAt->format('Y-m-d\TH:i:s.000\Z'),
			'account' => $this->notificationAccount($notification->actorId),
			'unread' => !$notification->isRead(),
		];

		if (is_array($status)) {
			$result['status'] = $status;
		} elseif ($status !== null) {
			$result['status'] = $this->status($status, $notification->recipientId);
		}

		return $result;
	}

	/**
	 * @param list<array<string, mixed>>|null $presentedAttachments precomputed presentPost() attachments for this post
	 * @param array<string, mixed>|null $precomputedAccount precomputed account() projection for the author
	 * @param array<string, Post>|null $quoteTargets preloaded quote-target posts keyed by post id
	 * @param array<string, array<string, mixed>>|null $mentionAccounts precomputed account() projections keyed by user id
	 * @param list<array<string, mixed>>|null $presentedEmojis precomputed forContents() entries for this post
	 * @return array<string, mixed>
	 */
	public function status(
		Post $post,
		?string $viewerId = null,
		?int $favouritesCount = null,
		?bool $favourited = null,
		?PollVote $viewerVote = null,
		bool $viewerVoteLoaded = false,
		?int $repliesCount = null,
		?int $reblogsCount = null,
		?bool $reblogged = null,
		?bool $bookmarked = null,
		?bool $muted = null,
		?LinkCard $linkCard = null,
		bool $linkCardLoaded = false,
		?array $presentedAttachments = null,
		?string $parentAuthorId = null,
		bool $parentAuthorLoaded = false,
		?array $precomputedAccount = null,
		?bool $pinned = null,
		?string $linkCardImageUrl = null,
		bool $linkCardImageLoaded = false,
		int $quoteDepth = 0,
		?array $quoteTargets = null,
		?array $mentionAccounts = null,
		?array $presentedEmojis = null,
	): array {
		$attachments = [];
		$presented = $presentedAttachments ?? ($this->media === null ? [] : ($this->media->presentPost($post)['attachments'] ?? []));
		foreach ($presented as $attachment) {
			if (!is_array($attachment)) {
				continue;
			}

			$attachments[] = $this->mediaAttachment($attachment);
		}

		$url = $this->baseUrl() . '/api/v1/posts/' . rawurlencode($post->id);
		$parent = $post->inReplyToId === null ? null : $this->posts?->find($post->inReplyToId);

		$status = [
			'id' => $post->id,
			'created_at' => $post->publishedAt->format('Y-m-d\TH:i:s.000\Z'),
			// A remote parent keeps its canonical object id so Mastodon
			// clients can resolve the thread context like any remote reply.
			'in_reply_to_id' => $post->replyParentRef(),
			'in_reply_to_account_id' => $parentAuthorLoaded ? ($parentAuthorId ?? $post->remoteParentAuthorId) : ($parent?->authorId ?? $post->remoteParentAuthorId),
			'sensitive' => $post->contentWarning !== null,
			'spoiler_text' => $post->contentWarning ?? '',
			'visibility' => $this->visibility($post->visibility),
			'language' => $post->language,
			'uri' => $url,
			'url' => $url,
			'replies_count' => $repliesCount ?? ($this->posts?->replyCount($post->id) ?? 0),
			'reblogs_count' => $reblogsCount ?? $this->observedReblogsCount($post),
			'favourites_count' => $favouritesCount
				?? ($this->reactions?->favouritesCountFor($post) ?? ($this->favourites?->countForPost($post->id) ?? 0)),
			'edited_at' => $post->editedAt?->format('Y-m-d\TH:i:s.000\Z'),
			'content' => $this->html($post->content),
			'reblog' => null,
			'application' => null,
			'account' => $precomputedAccount ?? $this->account($post->authorId),
			'media_attachments' => $attachments,
			'mentions' => $this->mentions($post, $mentionAccounts),
			'tags' => $this->tags($post->content),
			'emojis' => $presentedEmojis ?? ($this->emojis?->forContent($post->content) ?? []),
			'card' => $this->statusCard($post, $linkCard, $linkCardLoaded, $linkCardImageUrl, $linkCardImageLoaded),
			'poll' => $this->poll($post, $viewerId, $viewerVote, $viewerVoteLoaded),
			'quote' => $this->quote($post, $viewerId, $quoteDepth, $quoteTargets),
			'favourited' => $favourited
				?? ($viewerId !== null && ($this->favourites?->exists($viewerId, $post->id) ?? false)),
			'reblogged' => $reblogged
				?? ($viewerId !== null && ($this->boosts?->exists($viewerId, $post->id) ?? false)),
			'muted' => $muted
				?? ($viewerId !== null && ($this->mutes?->isMuted($viewerId, $post->authorId) ?? false)),
			'bookmarked' => $bookmarked
				?? ($viewerId !== null && ($this->bookmarks?->exists($viewerId, $post->id) ?? false)),
			'pinned' => $pinned ?? ($this->pins?->find($post->authorId, $post->id) !== null),
		];

		return $this->viewerPolicy($status, $post->content, $viewerId);
	}

	/**
	 * Applies the viewing reader's stored preferences to one projected status.
	 *
	 * `hide_counts` zeroes every engagement counter the status carries while
	 * the viewer's own state flags stay truthful; `mediaChoice=hide_all`
	 * drops the attachment list of a sensitive status entirely so nothing can
	 * be drawn (the native payload keeps the rows with withheld URLs, but a
	 * Mastodon client has no way to honour that flag); every status gains an
	 * `ai_generated` label when the AI tagger is wired. Anonymous readers get
	 * the instance media default, the same fallback the native projection
	 * uses, and never the per-reader hide rules.
	 *
	 * @param array<string, mixed> $status
	 *
	 * @return array<string, mixed>
	 */
	private function viewerPolicy(array $status, string $content, ?string $viewerId): array
	{
		$status['ai_generated'] = $this->aiContent?->isAiGenerated($content) ?? false;

		if ($this->countsHidden($viewerId)) {
			$status['replies_count'] = 0;
			$status['reblogs_count'] = 0;
			$status['favourites_count'] = 0;
			if (isset($status['quotes_count'])) {
				$status['quotes_count'] = 0;
			}
		}

		if (($status['sensitive'] ?? false) === true && $this->mediaHidden($viewerId)) {
			$status['media_attachments'] = [];
		}

		return $status;
	}

	/**
	 * Whether the viewer asked engagement counts to be hidden. Anonymous
	 * readers and instances without the preference service keep real counts.
	 */
	private function countsHidden(?string $viewerId): bool
	{
		return $viewerId !== null
			&& $this->userPreferences !== null
			&& $this->userPreferences->preference($viewerId)->hideCounts === true;
	}

	/**
	 * Whether the effective media policy for this viewer is `hide_all`.
	 * Anonymous readers get the instance default; a signed-in reader gets
	 * their stored choice with the same instance fallback.
	 */
	private function mediaHidden(?string $viewerId): bool
	{
		if ($this->userPreferences === null) {
			return false;
		}

		$policy = $viewerId === null
			? $this->userPreferences->instanceMediaPolicy()
			: $this->userPreferences->mediaPolicy(
				$this->userPreferences->preference($viewerId),
			)['policy'];

		return $policy === 'hide_all';
	}

	/**
	 * Whether the viewer asked AI-tagged content out of their lists. Only a
	 * signed-in reader can hold the preference; single-status reads stay
	 * visible and labelled instead of disappearing.
	 */
	private function hidesAi(?string $viewerId): bool
	{
		return $viewerId !== null
			&& $this->userPreferences !== null
			&& $this->userPreferences->preference($viewerId)->hideAi === true
			&& $this->aiContent !== null;
	}

	/**
	 * The Mastodon poll entity, or null for a status without a poll.
	 *
	 * The poll id is derived from the post id, so a page can be rendered
	 * without a second id table and the id stays stable across retries.
	 *
	 * @return array<string, mixed>|null
	 */
	public function poll(
		Post $post,
		?string $viewerId = null,
		?PollVote $viewerVote = null,
		bool $viewerVoteLoaded = false,
	): ?array {
		$poll = $post->poll;
		if ($poll === null) {
			return null;
		}

		if (!$viewerVoteLoaded && $viewerId !== null) {
			try {
				$viewerVote = $this->pollVotes?->find($post->id, $viewerId);
			} catch (DatabaseException) {
				// A host that has not created the vote table can still serve
				// statuses; the write route reports the missing capability.
				$viewerVote = null;
			}
		}

		$now = $this->clock?->now() ?? new DateTimeImmutable('now');

		return [
			'id' => 'poll-' . $post->id,
			'expires_at' => $poll->expiresAt->format('Y-m-d\TH:i:s.000\Z'),
			'expired' => $poll->isExpired($now),
			'multiple' => $poll->multiple,
			'votes_count' => $poll->votesCount,
			'voters_count' => $poll->votersCount,
			'voted' => $viewerVote !== null,
			'own_votes' => $viewerVote?->positions ?? [],
			'options' => array_map(
				static fn (PollOption $option): array => $option->toArray(),
				$poll->options,
			),
			'emojis' => [],
		];
	}

	/**
	 * The Mastodon quote entity.
	 *
	 * Only an accepted quote exposes the nested status, and only while the
	 * quoted post is publicly visible. A private, deleted or revoked target
	 * becomes a null preview, so a quote cannot leak what its author hid.
	 *
	 * @return array<string, mixed>|null
	 */
	/**
	 * @param array<string, Post>|null $quoteTargets
	 * @return array<string, mixed>|null
	 */
	private function quote(Post $post, ?string $viewerId, int $depth, ?array $quoteTargets): ?array
	{
		if ($post->quotedObjectId === null || $post->quoteState === null) {
			return null;
		}

		// Nesting is bounded exactly like the remote quote path: without a
		// cap, two posts quoting each other (or a post quoting itself)
		// recurse forever and exhaust the stack on a plain status read.
		if ($depth >= 2) {
			return null;
		}

		$state = $post->quoteState->value;
		$quotedPostId = $this->activities->postIdFromUrl($post->quotedObjectId);
		// The preload map covers the page's own quote targets; a nested
		// quote beyond the page falls back to a direct find (bounded by
		// the depth cap) instead of reporting a live post as deleted.
		$target = $quotedPostId === null
			? null
			: ($quoteTargets[$quotedPostId] ?? $this->posts?->find($quotedPostId));

		if ($target === null || $target->isDeleted()) {
			return ['state' => 'deleted', 'quoted_status' => null];
		}

		if (!$post->quoteState->isAccepted()) {
			return ['state' => $state, 'quoted_status' => null];
		}

		if (!$target->visibility->isPubliclyVisible()) {
			return ['state' => 'unauthorized', 'quoted_status' => null];
		}

		return ['state' => $state, 'quoted_status' => $this->status($target, $viewerId, quoteDepth: $depth + 1, quoteTargets: $quoteTargets)];
	}

	/**
	 * @param list<Post> $posts
	 *
	 * @return list<array<string, mixed>>
	 */
	public function statuses(array $posts, ?string $viewerId = null, bool $filterAiHidden = true): array
	{
		if ($filterAiHidden && $this->hidesAi($viewerId) && $this->aiContent !== null) {
			$posts = array_values(array_filter(
				$posts,
				fn (Post $post): bool => !$this->aiContent->isAiGenerated($post->content),
			));
		}

		$postIds = array_map(static fn (Post $post): string => $post->id, $posts);
		// The count mirrors status(): local favourites plus inbound remote
		// likes when the reaction service is wired, so list and detail
		// projections cannot disagree.
		$counts = $this->reactions !== null
			? $this->reactions->favouritesCountsForPosts($postIds)
			: ($this->favourites?->countsForPosts($postIds) ?? []);
		$favourited = $viewerId === null
			? []
			: ($this->favourites?->existsForPosts($viewerId, $postIds) ?? []);
		$replies = $this->posts?->replyCountsForPosts($postIds) ?? [];
		$reblogs = $this->boosts?->countsForPosts($postIds) ?? [];
		$remoteReblogs = $this->remoteReblogsForPosts($posts);
		$reblogged = $viewerId === null
			? []
			: ($this->boosts?->existsForPosts($viewerId, $postIds) ?? []);
		$bookmarked = $viewerId === null
			? []
			: ($this->bookmarks?->existsForPosts($viewerId, $postIds) ?? []);
		$muted = $viewerId === null
			? []
			: array_fill_keys($this->mutes?->actorIds($viewerId) ?? [], true);
		$pollVotes = [];
		if ($viewerId !== null) {
			try {
				$pollVotes = $this->pollVotes?->findForPosts($viewerId, $postIds) ?? [];
			} catch (DatabaseException) {
				// Keep status reads usable before the host migration.
				$pollVotes = [];
			}
		}
		$linkCards = $this->linkCards?->cardsForPosts($postIds) ?? [];

		// Attachments, reply parents, author accounts and pins preload once
		// per page: the singular projection otherwise re-resolves each of
		// them per entry (one findMany per post with media, one parent find
		// per reply, one account projection per status, one pin probe per
		// status). presentPosts() applies the same viewer policy the
		// singular presentPost() call did, so projections cannot drift.
		$presentedByPost = [];
		if ($this->media !== null && $posts !== []) {
			foreach ($this->media->presentPosts($posts) as $presentedPost) {
				$presentedByPost[(string) $presentedPost['id']] = $presentedPost['attachments'] ?? [];
			}
		}
		$parentIds = [];
		foreach ($posts as $post) {
			if ($post->inReplyToId !== null) {
				$parentIds[$post->inReplyToId] = true;
			}
		}
		$parents = $parentIds === [] ? [] : ($this->posts?->findMany(array_keys($parentIds)) ?? []);
		$accountUserIds = [];
		foreach ($posts as $post) {
			$accountUserIds[$post->authorId] = true;
			foreach ($post->recipientIds as $recipientId) {
				$accountUserIds[$recipientId] = true;
			}
		}
		$accounts = $this->localAccounts(array_keys($accountUserIds));
		$quoteTargetIds = [];
		foreach ($posts as $post) {
			if ($post->quotedObjectId !== null) {
				$quotedId = $this->activities->postIdFromUrl($post->quotedObjectId);
				if ($quotedId !== null) {
					$quoteTargetIds[$quotedId] = true;
				}
			}
		}
		$quoteTargets = $this->posts === null
			? null
			: $this->posts->findMany(array_keys($quoteTargetIds));
		$emojisByPost = [];
		if ($this->emojis !== null && $posts !== []) {
			$contents = array_map(static fn (Post $post): string => $post->content, $posts);
			foreach ($this->emojis->forContents($contents) as $index => $entries) {
				$emojisByPost[$posts[$index]->id] = $entries;
			}
		}
		$pinnedByAuthor = [];
		foreach (array_keys($accounts) as $authorId) {
			foreach ($this->pins?->forOwner($authorId) ?? [] as $pin) {
				$pinnedByAuthor[$authorId][$pin->postId] = true;
			}
		}
		$cardImageIds = [];
		foreach ($linkCards as $card) {
			if ($card->imageAttachmentId !== null) {
				$cardImageIds[$card->imageAttachmentId] = true;
			}
		}
		$cardImages = $this->media === null || $cardImageIds === []
			? []
			: $this->media->presentAttachments(array_keys($cardImageIds));

		$result = [];
		foreach ($posts as $post) {
			$result[] = $this->status(
				$post,
				$viewerId,
				$counts[$post->id] ?? 0,
				$favourited[$post->id] ?? false,
				$pollVotes[$post->id] ?? null,
				true,
				$replies[$post->id] ?? 0,
				($reblogs[$post->id] ?? 0) + ($remoteReblogs[$post->id] ?? 0),
				$reblogged[$post->id] ?? false,
				$bookmarked[$post->id] ?? false,
				isset($muted[$post->authorId]),
				$linkCards[$post->id] ?? null,
				true,
				$this->media === null ? null : ($presentedByPost[$post->id] ?? []),
				$post->inReplyToId !== null && isset($parents[$post->inReplyToId]) ? $parents[$post->inReplyToId]->authorId : null,
				$this->posts !== null,
				$accounts[$post->authorId] ?? null,
				isset($pinnedByAuthor[$post->authorId][$post->id]),
				isset($linkCards[$post->id]) && $linkCards[$post->id]->imageAttachmentId !== null
					? ($cardImages[$linkCards[$post->id]->imageAttachmentId]['url'] ?? null)
					: null,
				$this->media !== null,
				0,
				$quoteTargets,
				$accounts,
				$this->emojis === null ? null : ($emojisByPost[$post->id] ?? []),
			);
		}

		return $result;
	}

	/**
	 * The boost total a local status reports: local boosts plus the remote
	 * Announce rows the origin's peers stored for the same object.
	 */
	private function observedReblogsCount(Post $post): int
	{
		return ($this->boosts?->countForPost($post->id) ?? 0)
			+ ($this->remoteReblogsForPosts([$post])[$post->id] ?? 0);
	}

	/**
	 * Stored remote Announce counts for a page of local posts, keyed by post id.
	 *
	 * A remote boost of our object is a real reblog the local boost table
	 * never sees; the remote store already keeps those rows keyed by the
	 * post's canonical object id, so one batched read covers the page.
	 *
	 * @param list<Post> $posts
	 *
	 * @return array<string, int>
	 */
	private function remoteReblogsForPosts(array $posts): array
	{
		if ($this->remotePosts === null || $posts === []) {
			return [];
		}

		$objectIds = [];
		foreach ($posts as $post) {
			$objectIds[$post->id] = $this->activities->noteIdFor($post->id);
		}

		$counts = $this->remotePosts->boostCountsForObjects(array_values($objectIds));

		$result = [];
		foreach ($objectIds as $postId => $objectId) {
			$count = $counts[$objectId] ?? 0;
			if ($count > 0) {
				$result[$postId] = $count;
			}
		}

		return $result;
	}

	/**
	 * The Mastodon link card entity for one post, or null.
	 *
	 * The image is the local media URL of the imported preview attachment:
	 * clients load our route, never the origin server that published the
	 * page, so rendering a timeline cannot leak the reader's IP to it.
	 *
	 * @return array<string, mixed>|null
	 */
	private function statusCard(Post $post, ?LinkCard $linkCard, bool $loaded, ?string $linkCardImageUrl = null, bool $linkCardImageLoaded = false): ?array
	{
		$card = $loaded ? $linkCard : $this->linkCards?->cardForPost($post);
		if ($card === null) {
			return null;
		}

		$image = null;
		if ($linkCardImageLoaded) {
			$image = $linkCardImageUrl;
		} elseif ($card->imageAttachmentId !== null && $this->media !== null) {
			$attachment = $this->media->find($card->imageAttachmentId);
			if ($attachment !== null) {
				$image = $this->media->present($attachment)['url'] ?? null;
			}
		}

		return [
			'url' => $card->url,
			'title' => $card->title,
			'description' => $card->description,
			'image' => $image,
		];
	}

	/**
	 * The link-preview card a stored remote object justifies.
	 *
	 * An Event's participation URL is a real outbound link the core stored;
	 * any other typed object may still carry a verified title, which becomes
	 * a card pointing at the object itself. Nothing is fetched for a remote
	 * link — only already-validated signed metadata is projected.
	 *
	 * @return array<string, mixed>|null
	 */
	private function remoteCard(RemotePost $post): ?array
	{
		if ($post->isBoost() || $post->deletedAt !== null) {
			return null;
		}

		if ($post->audience !== null && !$post->audience->isPubliclyVisible()) {
			return null;
		}

		$event = $post->metadata?->event;
		$url = $event?->participationUrl;
		if ($url !== null) {
			return [
				'url' => $url,
				'title' => $event->name,
				// Only the place the peer published; a bare name stays a
				// name, and nothing is geocoded or completed locally.
				'description' => $event->place?->summary() ?? $event->location ?? '',
				'type' => 'link',
			];
		}

		$title = $post->metadata?->title;
		if ($title === null) {
			return null;
		}

		return [
			'url' => $post->objectId,
			'title' => $title,
			'description' => null,
			'image' => null,
			'type' => 'link',
		];
	}

	/**
	 * Projects a cached, followed remote post for Mastodon status reads and
	 * remote favourite actions. Counts are the observed stored-engagement
	 * lower bound; the local viewer's favourite state is passed in exactly.
	 *
	 * @return array<string, mixed>
	 */
	public function remoteStatus(RemotePost $post, bool $favourited, bool $reblogged = false, ?string $viewerId = null, int $quoteDepth = 0): array
	{
		$context = $this->remoteContext([$post], $viewerId, false);

		return $this->projectRemoteStatus($post, $viewerId, $quoteDepth, $context, $favourited, $reblogged);
	}

	/**
	 * Projects several remote posts in one hydration pass.
	 *
	 * Attachments, reply counts, reply/quote parents and the observed
	 * engagement are each loaded once for the whole page instead of once per
	 * status, so a timeline of remote objects does not pay an N+1. The
	 * viewer's own favourite/reblog state comes from the same batched
	 * interaction read; counts stay the observed outbound lower bound.
	 *
	 * @param list<RemotePost> $posts
	 *
	 * @return array<string, array<string, mixed>> keyed by activity id
	 */
	public function remoteStatuses(array $posts, ?string $viewerId = null): array
	{
		if ($this->hidesAi($viewerId) && $this->aiContent !== null) {
			$posts = array_values(array_filter(
				$posts,
				fn (RemotePost $post): bool => !$this->aiContent->isAiGenerated($post->content),
			));
		}

		$context = $this->remoteContext($posts, $viewerId, $viewerId !== null);

		$result = [];
		foreach ($posts as $post) {
			$engagement = $context['engagement'][$post->objectId] ?? [];
			$result[$post->activityId] = $this->projectRemoteStatus(
				$post,
				$viewerId,
				0,
				$context,
				$engagement['viewer_favourited'] ?? false,
				$engagement['viewer_reblogged'] ?? false,
			);
		}

		return $result;
	}

	/**
	 * Everything a remote status projection reads from storage, loaded once
	 * for a page of posts.
	 *
	 * @param list<RemotePost> $posts
	 *
	 * @return array{
	 *     attachments: array<string, list<array<string, mixed>>>,
	 *     reply_counts: array<string, int>,
	 *     local_posts: array<string, Post>,
	 *     remote_posts: array<string, RemotePost>,
	 *     emoji_tags: array<string, list<RemoteEmojiTag>>,
	 *     engagement: array<string, array{likes: int, boosts: int, viewer_favourited: bool, viewer_reblogged: bool}>,
	 *     accounts: array<string, array<string, mixed>>
	 * }
	 */
	private function remoteContext(array $posts, ?string $viewerId, bool $withViewerInteractions): array
	{
		$activityIds = [];
		$objectIds = [];
		$localReferenceIds = [];
		$remoteReferenceIds = [];
		foreach ($posts as $post) {
			$activityIds[$post->activityId] = true;
			$objectIds[$post->objectId] = true;

			foreach ([$post->inReplyToId, $post->quotedObjectId] as $reference) {
				if ($reference === null) {
					continue;
				}

				$localId = $this->activities->postIdFromUrl($reference);
				if ($localId !== null) {
					$localReferenceIds[$localId] = true;
				} else {
					$remoteReferenceIds[$reference] = true;
				}
			}
		}

		$attachments = [];
		$attachmentIdsFor = $this->remotePosts?->attachmentIdsFor(array_keys($activityIds)) ?? [];
		// Alt text is per post link: a remote attachment shared by two posts
		// may carry a different description for each, and a post without one
		// must not inherit the shared row's wording.
		$altTextsFor = $this->remotePosts?->attachmentAltTextsFor(array_keys($activityIds)) ?? [];
		$allAttachmentIds = [];
		foreach ($attachmentIdsFor as $ids) {
			foreach ($ids as $id) {
				$allAttachmentIds[$id] = true;
			}
		}
		$presented = $this->media === null || $allAttachmentIds === []
			? []
			: $this->media->presentAttachments(array_keys($allAttachmentIds));
		foreach ($attachmentIdsFor as $activityId => $ids) {
			$list = [];
			$linkAlts = $altTextsFor[$activityId] ?? null;
			foreach ($ids as $id) {
				$attachment = $presented[$id] ?? null;
				if (is_array($attachment)) {
					$linkAlt = $linkAlts[$id] ?? null;
					if ($linkAlt !== null && $linkAlt !== '') {
						$attachment['alt_text'] = $linkAlt;
					}
					$list[] = $this->mediaAttachment($attachment);
				}
			}
			$attachments[$activityId] = $list;
		}

		$objectIdList = array_keys($objectIds);
		$engagement = [];
		// Peer-reported totals stay off this surface on purpose: the
		// interaction projection carries them as `reported_counts` with
		// `fetched_at`/`stale` provenance, but the Mastodon status contract
		// has only bare `favourites_count`/`reblogs_count` integers. Folding
		// an unverified cached claim into those integers would present it as
		// an observed count, so the integers remain the observed lower bound
		// and the reported answer is served by the native API instead.
		if ($withViewerInteractions && $viewerId !== null && $this->reactions !== null) {
			$interactions = $this->reactions->remoteInteractionsForObjects($viewerId, $objectIdList);
			foreach ($objectIdList as $objectId) {
				$interaction = $interactions[$objectId] ?? [];
				$engagement[$objectId] = [
					'likes' => $interaction['favourites_count'] ?? 0,
					'boosts' => $interaction['reblogs_count'] ?? 0,
					'viewer_favourited' => $interaction['viewer']['favourited'] ?? false,
					'viewer_reblogged' => $interaction['viewer']['reblogged'] ?? false,
				];
			}
		} else {
			$counts = $this->reactions?->remoteCountsForObjects($objectIdList) ?? [];
			foreach ($objectIdList as $objectId) {
				$count = $counts[$objectId] ?? ['likes' => 0, 'boosts' => 0];
				$engagement[$objectId] = [
					'likes' => $count['likes'],
					'boosts' => $count['boosts'],
					'viewer_favourited' => false,
					'viewer_reblogged' => false,
				];
			}
		}

		$localPosts = [];
		foreach ($this->posts?->findMany(array_keys($localReferenceIds)) ?? [] as $localPost) {
			$localPosts[$localPost->id] = $localPost;
		}

		// Author and mention accounts project once per unique actor for the
		// whole page instead of once per status/mention occurrence.
		$accountIds = [];
		foreach ($posts as $post) {
			$accountIds[$post->objectAuthorId ?? $post->actorId] = true;
			foreach ($this->mentionHrefs($post->content) as $href) {
				$accountIds[$href] = true;
			}
		}
		$accounts = $this->accountsByActorId(array_keys($accountIds));

		return [
			'attachments' => $attachments,
			'reply_counts' => $this->remotePosts?->replyCountsForObjects($objectIdList) ?? [],
			'local_posts' => $localPosts,
			'remote_posts' => $this->remotePosts?->findPostsByObjectIds(array_keys($remoteReferenceIds)) ?? [],
			'emoji_tags' => $this->remoteEmojiTags?->forActivities(array_keys($activityIds)) ?? [],
			'engagement' => $engagement,
			'accounts' => $accounts,
		];
	}

	/**
	 * @param array<string, mixed> $context the remoteContext() result
	 *
	 * @return array<string, mixed>
	 */
	private function projectRemoteStatus(
		RemotePost $post,
		?string $viewerId,
		int $quoteDepth,
		array $context,
		bool $favourited,
		bool $reblogged,
	): array {
		$engagement = $context['engagement'][$post->objectId] ?? ['likes' => 0, 'boosts' => 0];

		$status = [
			'id' => $post->objectId,
			'created_at' => $post->publishedAt->format('Y-m-d\\TH:i:s.000\\Z'),
			'in_reply_to_id' => $post->inReplyToId,
			'in_reply_to_account_id' => $this->remoteReplyParentAccountId($post, $viewerId, $context),
			'sensitive' => $post->contentWarning !== null,
			'spoiler_text' => $post->contentWarning ?? '',
			// The stored audience is authoritative; a post whose audience was
			// never recorded is reported unlisted rather than inventing public.
			'visibility' => $post->audience === null
				? 'unlisted'
				: $this->visibility($post->audience),
			// The ingest pipeline only stores a language the origin's own
			// contentMap proves for the stored body; anything else stays null.
			'language' => $post->metadata?->language,
			'uri' => $post->objectId,
			'url' => $post->objectId,
			// replies_count is the observed number of stored remote replies;
			// favourites/reblogs report the observed local reactions plus
			// stored remote Announce rows. The viewer's own state lives in
			// the dedicated flags below.
			'replies_count' => $context['reply_counts'][$post->objectId] ?? 0,
			'reblogs_count' => $engagement['boosts'],
			'favourites_count' => $engagement['likes'],
			'edited_at' => $post->updatedAt?->format('Y-m-d\\TH:i:s.000\\Z'),
			'content' => $this->html($post->content),
			'reblog' => null,
			'application' => null,
			'account' => $context['accounts'][$post->objectAuthorId ?? $post->actorId] ?? $this->actorAccount($post->objectAuthorId ?? $post->actorId),
			'media_attachments' => [
				...($context['attachments'][$post->activityId] ?? []),
				...$this->remoteMediaAttachments($post),
			],
			'mentions' => $this->remoteMentions($post->content, $context['accounts'] ?? null),
			'tags' => $this->tags($post->content),
			'emojis' => $this->remoteStatusEmojis(
				$post,
				$context['emoji_tags'][$post->activityId] ?? [],
			),
			'card' => $this->remoteCard($post),
			'poll' => null,
			'quote' => $this->remoteQuote($post, $viewerId, $quoteDepth, $context),
			'favourited' => $favourited,
			'reblogged' => $reblogged,
			// Bookmarks only exist for local posts; a remote object has no
			// stored bookmark row, so the flag stays false.
			'bookmarked' => false,
			'muted' => $viewerId !== null
				&& ($this->mutes?->isMuted($viewerId, $post->objectAuthorId ?? $post->actorId) ?? false),
		];

		return $this->viewerPolicy($status, $post->content, $viewerId);
	}

	/**
	 * The account id of a remote reply's parent, when the parent is stored
	 * and the viewer may read it.
	 *
	 * A remote reply to one of our posts carries that post's object IRI and
	 * resolves through the local store; a reply to another remote object
	 * resolves through the remote store under the same read rule a status
	 * fetch would apply. Anything unknown or unreadable stays null rather
	 * than guessing at an author the viewer could not see.
	 *
	 * @param array<string, mixed> $context
	 */
	private function remoteReplyParentAccountId(RemotePost $post, ?string $viewerId, array $context): ?string
	{
		if ($post->inReplyToId === null) {
			return null;
		}

		$localId = $this->activities->postIdFromUrl($post->inReplyToId);
		if ($localId !== null) {
			$parent = $context['local_posts'][$localId] ?? null;

			return $parent !== null && !$parent->isDeleted() ? $parent->authorId : null;
		}

		$parent = $context['remote_posts'][$post->inReplyToId] ?? null;
		if ($parent === null || $parent->deletedAt !== null || !$this->remoteParentVisible($parent, $viewerId)) {
			return null;
		}

		return $parent->objectAuthorId ?? $parent->actorId;
	}

	/**
	 * Whether the viewer may know a remote reply parent exists.
	 *
	 * The read rule is the same one status reads apply; without a configured
	 * access policy only openly addressed audiences are safe to name.
	 */
	private function remoteParentVisible(RemotePost $parent, ?string $viewerId): bool
	{
		if ($this->remoteAccess !== null) {
			return $this->remoteAccess->viewerMayRead($parent, $viewerId);
		}

		return $parent->audience === Visibility::Public || $parent->audience === Visibility::Unlisted;
	}

	/**
	 * Mentions the stored ActivityPub markup actually carries.
	 *
	 * Remote objects keep the origin's HTML, and federated software marks a
	 * mention anchor with a `mention` class or rel. Only those anchors are
	 * projected — an ordinary link is never reported as a mention — and each
	 * href resolves through the same account projection the status author
	 * uses, so a local actor id becomes the local account and a remote one
	 * stays a minimal remote account. The origin's structured `tag` array is
	 * not stored, so markup is the only honest source.
	 *
	 * @return list<array<string, mixed>>
	 */
	/**
	 * @return list<string> mention hrefs in first-seen order, capped like the projection
	 */
	private function mentionHrefs(string $content): array
	{
		if (!str_contains($content, '<a')) {
			return [];
		}

		$matched = preg_match_all('/<a\b[^>]*>/i', $content, $tags);
		if ($matched === false || $matched === 0) {
			return [];
		}

		$hrefs = [];
		$seen = [];
		foreach ($tags[0] as $tag) {
			if (count($hrefs) >= self::MAX_REMOTE_MENTIONS) {
				break;
			}

			$href = $this->tagAttribute($tag, 'href');
			if ($href === null
				|| !$this->isMentionTag($tag)
				|| isset($seen[$href])
				|| mb_strlen($href) > RemoteEventMetadata::MAX_URL_LENGTH
			) {
				continue;
			}

			$scheme = parse_url($href, PHP_URL_SCHEME);
			if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
				continue;
			}

			$seen[$href] = true;
			$hrefs[] = $href;
		}

		return $hrefs;
	}

	/**
	 * @param array<string, array<string, mixed>>|null $accounts precomputed actorAccount() projections by actor id/href
	 * @return list<array<string, mixed>>
	 */
	private function remoteMentions(string $content, ?array $accounts = null): array
	{
		$mentions = [];
		foreach ($this->mentionHrefs($content) as $href) {
			$account = $accounts[$href] ?? $this->actorAccount($href);
			$mentions[] = [
				'id' => $account['id'],
				'username' => $account['username'],
				'url' => $account['url'],
				'acct' => $account['acct'],
			];
		}

		return $mentions;
	}

	/**
	 * The custom emoji the ingest pipeline verified and stored on the object.
	 *
	 * Only `Emoji` tag entries and emoji-map declarations with an absolute
	 * https icon are kept at ingest, so every projected entry points at a
	 * real image the origin declared. `visible_in_picker` follows Mastodon's
	 * own convention for status emoji; `category` stays null because
	 * ActivityStreams carries no category.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function remoteEmojis(RemotePost $post): array
	{
		return array_map(
			static fn (array $emoji): array => [
				'category' => null,
				'shortcode' => $emoji['shortcode'],
				'static_url' => $emoji['url'],
				'url' => $emoji['url'],
				'visible_in_picker' => true,
			],
			$post->metadata?->emojis ?? [],
		);
	}

	/**
	 * The emoji one remote status projects.
	 *
	 * Locally imported icons come first — they serve the image from this
	 * instance and never hotlink the origin — then the ingest-verified
	 * declarations the object carried cover shortcodes whose icon never
	 * imported, so a peer's emoji still renders instead of staying text.
	 * Shortcodes already projected are not repeated.
	 *
	 * @param list<RemoteEmojiTag> $tags
	 *
	 * @return list<array<string, mixed>>
	 */
	private function remoteStatusEmojis(RemotePost $post, array $tags): array
	{
		$entries = [];
		$seen = [];
		foreach ($this->emojis?->forRemoteTags($tags, $post->content) ?? [] as $entry) {
			$entries[] = ['category' => null, ...$entry];
			$seen[(string) ($entry['shortcode'] ?? '')] = true;
		}

		foreach ($this->remoteEmojis($post) as $entry) {
			if (!isset($seen[$entry['shortcode']])) {
				$entries[] = $entry;
			}
		}

		return $entries;
	}

	/**
	 * The media attachment a stored Video or Audio object justifies.
	 *
	 * PeerTube-style objects carry no importable image attachment; their
	 * playable files and thumbnail live in the stored media metadata instead.
	 * The projection reports exactly that: the first declared source as the
	 * media URL (the origin's own ordering is its preference), the stored
	 * thumbnail as preview, and the duration when known. Dimensions and alt
	 * text are not part of the stored metadata, so they report zero/none
	 * rather than invented values. `url` is the remote file itself — the core
	 * never proxies it — while `remote_url` keeps the canonical object link.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function remoteMediaAttachments(RemotePost $post): array
	{
		$media = $post->metadata?->media;
		if (!$post->objectType->isMedia() || $media === null || $media->sources === []) {
			return [];
		}

		$source = null;
		foreach ($media->sources as $url) {
			if (is_string($url) && $url !== '') {
				$source = $url;
				break;
			}
		}
		if ($source === null) {
			return [];
		}

		$type = $post->objectType === RemoteObjectType::Audio ? 'audio' : 'video';
		$duration = $media->durationSeconds ?? 0;
		$meta = $this->mediaMeta(0, 0, $duration);
		$thumbnail = $media->thumbnailUrl;

		return [[
			// Stable per stored activity so clients can cache the attachment;
			// the hash keeps the id bounded no matter how long the IRI is.
			'id' => 'remote-media-' . substr(hash('sha256', $post->activityId), 0, 24),
			'type' => $type,
			'url' => $source,
			'preview_url' => $thumbnail,
			'remote_url' => $post->objectId,
			'preview_remote_url' => $thumbnail,
			'text_url' => null,
			'meta' => [
				'original' => $meta,
				'small' => $meta,
			],
			'description' => null,
			'blurhash' => null,
		]];
	}

	/**
	 * One attribute of an HTML tag, or null when absent or unquoted.
	 */
	private function tagAttribute(string $tag, string $name): ?string
	{
		$matched = preg_match(
			'/(?<![\\w-])' . $name . '\\s*=\\s*(?:"([^"]*)"|\'([^\']*)\')/i',
			$tag,
			$matches,
		);

		if ($matched !== 1) {
			return null;
		}

		$value = $matches[1] !== '' ? $matches[1] : ($matches[2] ?? '');

		return $value === '' ? null : html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/**
	 * Whether an anchor tag is marked as a mention by its class or rel.
	 */
	private function isMentionTag(string $tag): bool
	{
		foreach (['class', 'rel'] as $attribute) {
			$value = $this->tagAttribute($tag, $attribute);
			if ($value !== null && preg_match('/\bmention\b/i', $value) === 1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Projects a remote Announce as the outer status in a home timeline.
	 *
	 * @param array<string, mixed> $original
	 * @param array<string, mixed>|null $precomputedAccount precomputed actorAccount() projection for the booster
	 * @return array<string, mixed>
	 */
	public function remoteBoostStatus(RemotePost $boost, array $original, ?array $precomputedAccount = null): array
	{
		return array_merge($original, [
			'id' => $boost->activityId,
			'created_at' => $boost->publishedAt->format('Y-m-d\\TH:i:s.000\\Z'),
			'in_reply_to_id' => null,
			'in_reply_to_account_id' => null,
			'uri' => $boost->activityId,
			'url' => $original['url'],
			'replies_count' => 0,
			'reblogs_count' => 0,
			'favourites_count' => 0,
			'content' => '',
			'reblog' => $original,
			'account' => $precomputedAccount ?? $this->actorAccount($boost->actorId),
			'media_attachments' => [],
			'mentions' => [],
			'tags' => [],
			'emojis' => [],
			'card' => null,
			'poll' => null,
			'favourited' => false,
			'reblogged' => false,
			'bookmarked' => false,
		]);
	}

	/**
	 * The wrapper status Mastodon returns for a reblog.
	 *
	 * The boost is the outer status: its id and timestamp are the Announced
	 * activity, its account is the booster, and the original post is nested
	 * under `reblog`. Counts on the wrapper are zero, exactly as Mastodon's
	 * own projection reports them.
	 *
	 * @param array<string, mixed>|null $originalStatus precomputed status() projection for the boosted post
	 * @param array<string, mixed>|null $precomputedAccount precomputed account() projection for the booster
	 * @return array<string, mixed>
	 */
	public function boostStatus(Boost $boost, Post $post, ?string $viewerId = null, ?array $originalStatus = null, ?array $precomputedAccount = null, ?bool $muted = null): array
	{
		$original = $originalStatus ?? $this->status($post, $viewerId);

		return array_merge($original, [
			'id' => $boost->id,
			'created_at' => $boost->createdAt->format('Y-m-d\TH:i:s.000\Z'),
			'in_reply_to_id' => null,
			'in_reply_to_account_id' => null,
			'sensitive' => $original['sensitive'],
			'spoiler_text' => $original['spoiler_text'],
			'visibility' => $original['visibility'],
			'uri' => $this->activities->boostId($boost),
			'url' => $original['url'],
			'replies_count' => 0,
			'reblogs_count' => 0,
			'favourites_count' => 0,
			'content' => '',
			'reblog' => $original,
			'account' => $precomputedAccount ?? $this->account($boost->userId),
			'media_attachments' => [],
			'mentions' => [],
			'poll' => null,
			'favourited' => false,
			'reblogged' => false,
			'bookmarked' => false,
			'muted' => $muted ?? ($viewerId !== null
				&& ($this->mutes?->isMuted($viewerId, $boost->userId) ?? false)),
		]);
	}

	/**
	 * Batched {@see boostStatus()} for a page of boost entries: boosted
	 * originals present once through statuses(), booster accounts once per
	 * unique booster, and the viewer's mute set loads once instead of per
	 * boost.
	 *
	 * @param list<array{0: Boost, 1: Post}> $pairs
	 * @return array<string, array<string, mixed>> keyed by boost id
	 */
	public function boostStatuses(array $pairs, ?string $viewerId = null): array
	{
		if ($pairs === []) {
			return [];
		}

		$targets = [];
		foreach ($pairs as [$boost, $post]) {
			$targets[$post->id] = $post;
		}
		$presented = [];
		foreach ($this->statuses(array_values($targets), $viewerId, filterAiHidden: false) as $status) {
			$presented[(string) $status['id']] = $status;
		}

		$accounts = [];
		foreach ($pairs as [$boost, $post]) {
			$accounts[$boost->userId] ??= $this->account($boost->userId);
		}
		$muted = $viewerId === null
			? []
			: array_fill_keys($this->mutes?->actorIds($viewerId) ?? [], true);

		$result = [];
		foreach ($pairs as [$boost, $post]) {
			$result[$boost->id] = $this->boostStatus(
				$boost,
				$post,
				$viewerId,
				$presented[$post->id] ?? null,
				$accounts[$boost->userId],
				isset($muted[$boost->userId]),
			);
		}

		return $result;
	}

	/**
	 * Projects one account from a profile relation without exposing its origin.
	 *
	 * The follow graph stores remote targets as actor URLs and local targets as
	 * local ids. Both become the same minimal account shape; a local id is
	 * resolved through the host directory before it is trusted.
	 *
	 * @return array<string, mixed>
	 */
	public function actorAccount(string $actorId): array
	{
		if ($this->localActors?->has($actorId) === true) {
			return $this->account($actorId);
		}

		$localId = $this->localActorId($actorId);

		return $localId === null ? $this->notificationAccount($actorId) : $this->account($localId);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function notificationAccount(string $actorId): array
	{
		if ($this->localActors?->has($actorId) === true) {
			return $this->account($actorId);
		}

		$parts = parse_url($actorId);
		$host = is_array($parts) && isset($parts['host']) ? (string) $parts['host'] : '';
		$path = is_array($parts) && isset($parts['path']) ? (string) $parts['path'] : '';
		$username = $path === '' ? $host : basename($path);
		$username = ltrim(rawurldecode($username), '@');
		if ($username === '') {
			$username = $actorId;
		}

		return $this->accountShape(
			$actorId,
			$username,
			$host === '' ? $username : $username . '@' . $host,
			$actorId,
			0,
			0,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function localActorId(string $actorId): ?string
	{
		$prefix = rtrim($this->baseUrl(), '/') . '/@';
		if (!str_starts_with($actorId, $prefix)) {
			return null;
		}

		$candidate = rawurldecode(substr($actorId, strlen($prefix)));

		return $candidate !== '' && $this->localActors?->has($candidate) === true ? $candidate : null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function accountShape(
		string $id,
		string $username,
		string $acct,
		string $url,
		int $followersCount,
		int $followingCount,
		?LocalActorProfile $profile = null,
	): array {
		$fields = [];
		foreach ($profile?->fields ?? [] as $field) {
			$fields[] = [
				'name' => $field->name,
				'value' => $this->html($field->value),
				'verified_at' => $field->verified
					? $profile?->updatedAt->format('Y-m-d\\TH:i:s.000\\Z')
					: null,
			];
		}

		return [
			'id' => $id,
			'username' => $username,
			'acct' => $acct,
			'display_name' => $profile?->displayName ?? $username,
			'locked' => $profile?->locked ?? false,
			'bot' => false,
			'discoverable' => true,
			'group' => false,
			'created_at' => $profile?->createdAt?->format('Y-m-d\\TH:i:s.000\\Z')
				?? '1970-01-01T00:00:00.000Z',
			'note' => $this->html($profile?->summary ?? ''),
			'url' => $url,
			'avatar' => $profile?->avatarUrl ?? '',
			'avatar_static' => $profile?->avatarUrl ?? '',
			'header' => $profile?->headerUrl ?? '',
			'header_static' => $profile?->headerUrl ?? '',
			'followers_count' => $followersCount,
			'following_count' => $followingCount,
			'statuses_count' => 0,
			'last_status_at' => null,
			'noindex' => false,
			'emojis' => $this->profileEmojis($profile),
			'fields' => $fields,
		];
	}

	/**
	 * The catalog emoji a local profile's public text references.
	 *
	 * Display name, summary and profile fields are scanned with the same
	 * shortcode rules post content uses, so `:wave:` in a bio renders the
	 * instance emoji exactly like it does in a status.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function profileEmojis(?LocalActorProfile $profile): array
	{
		if ($profile === null || $this->emojis === null) {
			return [];
		}

		$seen = [];
		$entries = [];
		$texts = [$profile->displayName, $profile->summary];
		foreach ($profile->fields as $field) {
			$texts[] = $field->name;
			$texts[] = $field->value;
		}

		foreach ($texts as $text) {
			foreach ($this->emojis->forContent($text) as $entry) {
				$shortcode = $entry['shortcode'] ?? null;
				if (!is_string($shortcode) || isset($seen[$shortcode])) {
					continue;
				}

				$seen[$shortcode] = true;
				$entries[] = $entry;
			}
		}

		return $entries;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function instance(): array
	{
		$description = $this->instance->describe();
		$base = $this->baseUrl();
		$host = parse_url($base, PHP_URL_HOST);

		return [
			'uri' => is_string($host) && $host !== '' ? $host : $base,
			'title' => $description['name'],
			'short_description' => $description['description'],
			'description' => $description['description'],
			'email' => (string) ($description['email'] ?? ''),
			'version' => '4.2.0 (compatible; Aloha Social ' . $description['version'] . ')',
			'urls' => ['streaming_api' => ''],
			'stats' => is_array($description['stats'] ?? null) ? $description['stats'] : $this->instance->stats(),
			'thumbnail' => (string) ($description['thumbnail'] ?? ''),
			'languages' => is_array($description['languages'] ?? null) ? $description['languages'] : [],
			'registrations' => (bool) ($description['registrations'] ?? false),
			'approval_required' => (bool) ($description['approval_required'] ?? true),
			'invites_enabled' => (bool) ($description['invites_enabled'] ?? false),
			'configuration' => [
				'statuses' => [
					'max_characters' => 5000,
					'max_media_attachments' => Post::MAX_ATTACHMENTS,
					'characters_reserved_per_url' => 23,
				],
				'media_attachments' => [
					'supported_mime_types' => Attachment::ALLOWED_MIME_TYPES,
					'image_size_limit' => Attachment::MAX_BYTES,
					'image_matrix_limit' => Attachment::MAX_PIXELS,
				],
				'polls' => [
					'max_options' => Poll::MAX_OPTIONS,
					'max_characters_per_option' => PollOption::MAX_TITLE_LENGTH,
					'min_expiration' => Poll::MIN_EXPIRY_SECONDS,
					'max_expiration' => Poll::MAX_EXPIRY_SECONDS,
				],
				'accounts' => [
					'max_featured_tags' => FeaturedTag::MAX_PER_ACCOUNT,
				],
			],
			'contact_account' => $this->contactAccount($description['contact_account'] ?? null),
			'rules' => [],
		];
	}

	/**
	 * Projects the configured contact account only when it is a known local id.
	 *
	 * A stale configuration value must not make the public endpoint advertise
	 * an account that cannot be opened. Without a local directory the host has
	 * deliberately left account validation to itself, so the configured value
	 * is still projected as a minimal account.
	 *
	 * @return array<string, mixed>|null
	 */
	private function contactAccount(mixed $userId): ?array
	{
		if (!is_string($userId) || trim($userId) === '') {
			return null;
		}

		$userId = trim($userId);
		if ($this->localActors !== null && !$this->localActors->has($userId)) {
			return null;
		}

		return $this->account($userId);
	}

	/**
	 * @param array<string, mixed> $attachment a presented attachment from MediaService
	 *
	 * @return array<string, mixed>
	 */
	public function media(array $attachment): array
	{
		return $this->mediaAttachment($attachment);
	}

	/**
	 * @param array<string, mixed> $attachment
	 *
	 * @return array<string, mixed>
	 */
	private function mediaAttachment(array $attachment): array
	{
		$width = (int) ($attachment['width'] ?? 0);
		$height = (int) ($attachment['height'] ?? 0);
		$duration = (int) ($attachment['duration_seconds'] ?? 0);
		$type = match ((string) ($attachment['media_type'] ?? 'image')) {
			'gifv' => 'gifv',
			'video' => 'video',
			'audio' => 'audio',
			default => 'image',
		};
		$preview = $attachment['thumbnail_url'] ?? null;

		return [
			'id' => (string) ($attachment['id'] ?? ''),
			'type' => $type,
			'url' => (string) ($attachment['url'] ?? ''),
			'preview_url' => is_string($preview) && $preview !== '' ? $preview : null,
			'remote_url' => null,
			'preview_remote_url' => null,
			'text_url' => null,
			'meta' => [
				'original' => $this->mediaMeta($width, $height, $duration),
				'small' => $this->mediaMeta($width, $height, $duration),
			],
			'description' => $attachment['alt_text'] ?? null,
			'blurhash' => null,
		];
	}

	/**
	 * @return array<string, int|float|string>
	 */
	private function mediaMeta(int $width, int $height, int $duration = 0): array
	{
		$meta = [
			'width' => $width,
			'height' => $height,
			'size' => $width . 'x' . $height,
			'aspect' => $height > 0 ? $width / $height : 1.0,
		];

		if ($duration > 0) {
			$meta['duration'] = $duration;
		}

		return $meta;
	}

	/**
	 * Direct recipients are the only structured mentions the core stores.
	 * A reply that is not direct has no recipient list, so it reports none
	 * rather than inventing a mention that was never in the text.
	 *
	 * @return list<array<string, mixed>>
	 */
	/**
	 * @param array<string, array<string, mixed>>|null $accounts precomputed account() projections by user id
	 * @return list<array<string, mixed>>
	 */
	private function mentions(Post $post, ?array $accounts = null): array
	{
		return array_map(function (string $userId) use ($accounts): array {
			$account = $accounts[$userId] ?? $this->account($userId);

			return [
				'id' => $userId,
				'username' => $account['username'],
				'url' => $account['url'],
				'acct' => $account['acct'],
			];
		}, $post->recipientIds);
	}

	/**
	 * Hashtags are derived from the stored content — the same source the
	 * local post pipeline indexes — so the projection reports what the text
	 * actually carries. The tag `url` points at this instance's public tag
	 * timeline: the origin tag page is not part of what the core stores.
	 *
	 * @return list<array<string, string>>
	 */
	private function tags(string $content): array
	{
		$base = $this->baseUrl();
		$tags = [];
		foreach (Hashtags::extract($content) as $tag) {
			$tags[] = [
				'name' => $tag,
				'url' => $base . '/api/v1/timelines/tag/' . rawurlencode($tag),
			];
		}

		return $tags;
	}

	/**
	 * The quoted object of a remote quote post (FEP-044f `quote`), when it
	 * resolves to something this instance actually stores.
	 *
	 * A local target goes through the same visibility rule as a local quote;
	 * a remote target must pass the remote read policy, so embedding it can
	 * never widen who sees the quoted content. An object we do not have —
	 * never fetched, or already deleted — reports null rather than a
	 * fabricated state. Nesting is bounded so quote cycles cannot recurse.
	 *
	 * @param array<string, mixed> $context the remoteContext() result
	 *
	 * @return array<string, mixed>|null
	 */
	private function remoteQuote(RemotePost $post, ?string $viewerId, int $depth, array $context): ?array
	{
		if ($post->quotedObjectId === null) {
			return null;
		}

		$localId = $this->activities->postIdFromUrl($post->quotedObjectId);
		$local = $localId === null
			? null
			: ($context['local_posts'][$localId] ?? $this->posts?->find($localId));
		if ($local !== null) {
			if ($local->isDeleted()) {
				return ['state' => 'deleted', 'quoted_status' => null];
			}

			if (!$local->visibility->isPubliclyVisible()) {
				return ['state' => 'unauthorized', 'quoted_status' => null];
			}

			return ['state' => 'accepted', 'quoted_status' => $this->status($local, $viewerId, quoteDepth: $depth)];
		}

		if ($depth >= 2 || $this->remotePosts === null) {
			return null;
		}

		$remote = $context['remote_posts'][$post->quotedObjectId]
			?? $this->remotePosts->findPostByObjectId($post->quotedObjectId);
		if ($remote === null) {
			return null;
		}

		if ($this->remoteAccess?->viewerMayRead($remote, $viewerId) !== true) {
			return ['state' => 'unauthorized', 'quoted_status' => null];
		}

		$interaction = $viewerId === null
			? []
			: ($this->reactions?->remoteInteractionsFor($viewerId, $remote) ?? []);

		return [
			'state' => 'accepted',
			'quoted_status' => $this->remoteStatus(
				$remote,
				$interaction['viewer']['favourited'] ?? false,
				$interaction['viewer']['reblogged'] ?? false,
				$viewerId,
				$depth + 1,
			),
		];
	}

	private function visibility(Visibility $visibility): string
	{
		return match ($visibility) {
			Visibility::Public => 'public',
			Visibility::Unlisted => 'unlisted',
			Visibility::Followers => 'private',
			Visibility::Direct => 'direct',
		};
	}

	public function html(string $content): string
	{
		$escaped = htmlspecialchars(
			str_replace(["\r\n", "\r"], "\n", $content),
			ENT_QUOTES | ENT_SUBSTITUTE,
			'UTF-8',
		);

		return '<p>' . nl2br($escaped, false) . '</p>';
	}

	public function baseUrl(): string
	{
		try {
			return $this->activities->baseUrl();
		} catch (ConfigurationException) {
			return '';
		}
	}
}
