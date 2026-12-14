<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\InboxResolver;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\AccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\MentionResolver;
use AlohaSocial\Core\Domain\Federation\MentionTarget;
use AlohaSocial\Core\Domain\Federation\PostDelivery;
use AlohaSocial\Core\Domain\Federation\PostDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PostDeliveryState;
use AlohaSocial\Core\Domain\Federation\ActorInboxResolver;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemoteAudienceRefresher;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostImporter;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Moderation\HeldPost;
use AlohaSocial\Core\Domain\Moderation\HeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\HeldPostStatus;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Moderation\PostHoldPolicy;
use AlohaSocial\Core\Domain\Post\DirectMessagePolicy;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostAccessDeniedException;
use AlohaSocial\Core\Domain\Post\PostConflictException;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\PostPinRepository;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\ReplyRule;
use AlohaSocial\Core\Domain\Post\PostRevision;
use AlohaSocial\Core\Domain\Post\PostRevisionRepository;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Platform\Events\EventBroker;
use AlohaSocial\Core\Platform\Events\StreamAudience;
use AlohaSocial\Core\Platform\Events\StreamEventDraft;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\Atproto\AtprotoPublishService;
use AlohaSocial\Core\Service\Federation\PeerRepresentation;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\LinkCard\LinkCardService;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\Search\SearchIndexer;
use AlohaSocial\Core\Service\Team\TeamService;
use AlohaSocial\Core\Support\IdGenerator;
use AlohaSocial\Core\Support\TextLength;
use AlohaSocial\Core\Support\Time;
use Closure;
use DateTimeImmutable;
use Throwable;

/**
 * Writing and removing posts.
 *
 * Everything that has to be true about a post — its length, its content
 * warning, its visibility, who may delete it — is decided here, not in a
 * controller. Delivery is a side effect: the post is stored first, then one
 * job per inbox is queued, so a slow peer never blocks the write.
 */
final class PostService
{
	public const MAX_CONTENT_LENGTH = 5000;

	public const MAX_CONTENT_WARNING_LENGTH = 200;

	/**
	 * Configured cap, clamped to what the domain and the API can carry.
	 */
	public const CONFIG_MAX_ATTACHMENTS = 'media.max_attachments';

	/**
	 * `@user` or `@user@host`. The second `@` is optional, so a plain local
	 * mention in prose is recognized without treating an e-mail address as one.
	 */
	private const MENTION_PATTERN = '/(?<![\p{L}\p{N}_@])@([A-Za-z0-9_][A-Za-z0-9_.-]{0,63})(?:@([A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::\d+)?))?/u';

	/**
	 * Total reply rows one request may scan while filling a page; hidden
	 * members do not silently shorten it, and the cursor continues the scan.
	 */
	private const REPLIES_SCAN_LIMIT = 200;

	public function __construct(
		private readonly PostRepository $posts,
		private readonly AttachmentRepository $attachments,
		private readonly JobQueue $queue,
		private readonly InboxResolver $inboxes,
		private readonly ActivityFactory $activities,
		private readonly Clock $clock,
		private readonly IdGenerator $ids,
		private readonly ?AtprotoPublishService $atproto = null,
		private readonly ?LocalRelationshipService $relationships = null,
		private readonly ?NotificationService $notifications = null,
		private readonly ?TransactionRunner $transactions = null,
		private readonly ?PostRevisionRepository $revisions = null,
		private readonly ?QuoteService $quotes = null,
		private readonly ?Config $config = null,
		private readonly ?HeldPostRepository $heldPosts = null,
		private readonly ?PostHoldPolicy $holdPolicy = null,
		private readonly ?SearchIndexer $searchIndexer = null,
		private readonly ?PostPinRepository $pins = null,
		private readonly ?MentionResolver $mentions = null,
		private readonly ?InboundBlockRepository $inboundBlocks = null,
		private readonly ?AccountMoveRepository $accountMoves = null,
		private readonly ?EventBroker $events = null,
		private readonly ?RemotePostRepository $remotePosts = null,
		private readonly ?RemotePostAccess $remoteAccess = null,
		private readonly ?RemoteActorFetcher $remoteActors = null,
		private readonly ?ActorInboxResolver $actorInboxes = null,
		private readonly ?RemotePostImporter $remoteImporter = null,
		private readonly ?PostDeliveryRepository $deliveries = null,
		private readonly ?DirectMessagePolicy $directMessagePolicy = null,
		private readonly ?LinkCardService $linkCards = null,
		private readonly ?ReplyPolicyService $replyPolicies = null,
		private readonly ?PeerRepresentation $peerRepresentation = null,
		private readonly ?TeamService $teams = null,
		private readonly ?ModerationPolicy $moderation = null,
		private readonly ?RemoteAudienceRefresher $remoteAudienceRefresher = null,
	) {
	}

	public function create(CreatePost $command, bool $applyHold = true): Post
	{
		if ($this->accountMoves?->findOutboundByOrigin($this->activities->actorId($command->authorId)) !== null) {
			throw new ValidationException([
				'account' => 'This account has moved and can no longer publish posts.',
			]);
		}

		// A delegated publish names the team account the post is attributed
		// to. The writer stays the command's author for everything that
		// belongs to a person — attachments they uploaded, the hold review,
		// the delegation audit — while the audience-facing checks (reply
		// target visibility, reply rules, mentions of the author) run as the
		// team, because that is the actor the post speaks for.
		$writerId = $command->authorId;
		$authorId = $writerId;
		if ($command->postAs !== null) {
			$teamId = trim($command->postAs);
			if ($teamId === '') {
				throw new ValidationException(['post_as' => 'post_as must name a team account.']);
			}

			if ($this->teams === null) {
				throw new ValidationException([
					'post_as' => 'Posting as a team is not configured on this instance.',
				]);
			}

			// Live membership at write time: a member revoked after the
			// composer loaded its team list is refused here, not at login.
			$this->teams->requirePostAs($writerId, $teamId);
			$authorId = $teamId;
		}

		$content = trim($command->content);
		$warning = $command->contentWarning === null ? null : trim($command->contentWarning);
		if ($warning === '') {
			$warning = null;
		}
		$language = $command->language === null ? null : trim($command->language);
		if ($language === '') {
			$language = null;
		}

		$inReplyToId = $command->inReplyToId === null ? null : trim($command->inReplyToId);
		if ($inReplyToId === '') {
			$inReplyToId = null;
		}

		$remoteParent = null;
		if ($inReplyToId !== null && $this->isRemoteParentRef($inReplyToId)) {
			$remoteParent = $this->remoteParentFor($inReplyToId, $authorId);
			$inReplyToId = null;
		}

		$parent = $this->parentFor($inReplyToId, $authorId);
		$recipientIds = $this->recipientsFor($command, $parent, $authorId);

		$this->validate($command, $content, $warning, $recipientIds, $parent, $remoteParent, $writerId, $authorId);

		if ($applyHold) {
			$this->holdIfNeeded($command, $content, $warning, $inReplyToId);
		}

		$postId = $command->postId ?? $this->ids->generate();
		$quotedPostId = $command->quotedPostId === null ? null : trim($command->quotedPostId);
		if ($quotedPostId === '') {
			$quotedPostId = null;
		}

		$quote = null;
		if ($quotedPostId !== null) {
			if ($this->quotes === null) {
				throw new ValidationException(['quoted_post_id' => 'Quote posts are not configured on this instance.']);
			}

			$quote = $this->quotes->prepare($authorId, $postId, $quotedPostId);
		}

		$mentionTargets = $this->resolveMentions($content, $authorId);
		$mentionActorIds = [];
		foreach ($mentionTargets as $target) {
			$mentionActorIds[] = $target->actorId;
		}

		$replyRule = $this->replyPolicies?->ruleForAuthor($authorId, $command->replyRule)
			?? ReplyRule::forAuthor($command->replyRule);
		$replyGrantees = $this->replyPolicies?->grantees($authorId, $replyRule, $mentionActorIds)
			// No snapshot service: the wire form still names the author through
			// ActivityFactory's own fallback, so an empty list is honest here
			// and avoids needing the instance URL this path may not have.
			?? [];

		$post = new Post(
			id: $postId,
			authorId: $authorId,
			content: $content,
			visibility: $command->visibility,
			publishedAt: Time::toSecondPrecision($this->clock->now()),
			contentWarning: $warning,
			attachmentIds: $command->attachmentIds,
			poll: $command->poll,
			recipientIds: $recipientIds,
			inReplyToId: $inReplyToId,
			remoteParentObjectId: $remoteParent?->objectId,
			remoteParentAuthorId: $remoteParent === null
				? null
				: ($remoteParent->objectAuthorId ?? $remoteParent->actorId),
			quotedObjectId: $quote?->quotedObjectId,
			quoteState: $quote?->state,
			quoteAuthorizationId: $quote?->authorizationId,
			quoteRequestId: $quote?->requestId,
			language: $language,
			replyRule: $replyRule,
			replyGrantees: $replyGrantees,
			mentionActorIds: $mentionActorIds,
		);

		// The post row, its attachments/hashtags/poll, the scheduled AT
		// Protocol publication, successful notification inserts and the
		// delivery jobs all address the same database. One transaction means a
		// failed link, AT Protocol job or queue write cannot leave a visible
		// post without its side rows, or delivery jobs without a post.
		// Notifications remain best-effort by contract: a storage failure is
		// logged by NotificationService and does not roll back the primary
		// write, while a successful insert joins this transaction.
		$this->runWrite(function () use ($post, $parent, $quote, $command, $mentionTargets, $writerId): void {
			$this->posts->insert($post);
			$this->events?->publish($this->streamEventFor($post));
			if ($quote !== null) {
				$this->quotes?->commit($quote, $post->authorId);
			}
			if ($command->postAs !== null) {
				// The delegation row and its audit event commit with the post:
				// a stored team post without its trail would be unattributable.
				// recordDelegation re-checks the membership, so a revocation
				// between the check above and this write still refuses.
				$this->teams?->recordDelegation($post->id, $post->authorId, $writerId);
			}
			$this->atproto?->schedule($post);
			$this->recordMentions($post, $parent, $mentionTargets);
			$this->enqueueDelivery(
				$post,
				fn (bool $asVideo): array => $this->activities->createNote($post, $asVideo),
				'create',
				$mentionTargets,
			);
			$this->linkCards?->schedule($post);
		});

		$this->searchIndexer?->indexPost($post);

		return $post;
	}

	private function streamEventFor(Post $post, string $name = 'status.created', ?string $occurredAt = null): StreamEventDraft
	{
		$audience = match ($post->visibility) {
			Visibility::Public => StreamAudience::Public,
			Visibility::Unlisted, Visibility::Followers => StreamAudience::Followers,
			Visibility::Direct => StreamAudience::Direct,
		};
		$recipients = $audience === StreamAudience::Direct
			? [$post->authorId, ...$post->recipientIds]
			: [$post->authorId, ...($this->relationships?->localFollowerIds($post->authorId) ?? [])];
		$recipients = array_values(array_unique($recipients));

		return new StreamEventDraft(
			name: $name,
			audience: $audience,
			actorId: $post->authorId,
			recipientIds: $recipients,
			payload: ['status_id' => $post->id],
			occurredAt: $occurredAt ?? Time::format($post->publishedAt),
		);
	}

	/**
	 * A hold policy turns a validated post into a durable review item before
	 * any Post row, attachment link, notification or delivery job exists.
	 *
	 * A poll is not held: the draft shape is the text/attachment composer, and
	 * silently dropping a poll on approval would change what the author wrote.
	 */
	private function holdIfNeeded(CreatePost $command, string $content, ?string $warning, ?string $inReplyToId): void
	{
		if ($this->heldPosts === null || $this->holdPolicy === null || $command->poll !== null) {
			return;
		}

		$reason = $this->holdPolicy->holdReason($command->authorId, $content);
		if ($reason === null || trim($reason) === '') {
			return;
		}

		$held = new HeldPost(
			id: $this->ids->generate(),
			authorId: $command->authorId,
			draft: [
				'content' => $content,
				'visibility' => $command->visibility->value,
				'content_warning' => $warning,
				'attachment_ids' => $command->attachmentIds,
				'recipient_ids' => $command->recipientIds,
				'in_reply_to_id' => $inReplyToId,
				'quoted_post_id' => $command->quotedPostId,
				'language' => $command->language,
				'reply_rule' => $command->replyRule,
				'post_as' => $command->postAs,
			],
			reason: trim($reason),
			status: HeldPostStatus::Pending,
			postId: null,
			createdAt: Time::toSecondPrecision($this->clock->now()),
		);

		$this->heldPosts->insert($held);

		throw new PostHeldException($held);
	}

	public function get(string $postId): Post
	{
		$post = $this->posts->find($postId);
		if ($post === null || $post->isDeleted()) {
			throw new PostNotFoundException($postId);
		}

		return $post;
	}

	/**
	 * The stored row regardless of deletion state, or null when absent.
	 *
	 * Idempotent-replay paths need the raw row: a retried key whose post was
	 * deleted must surface as "gone", not as the storage failure that made
	 * the lookup necessary in the first place.
	 */
	public function findStored(string $postId): ?Post
	{
		return $this->posts->find($postId);
	}

	/**
	 * The canonical object id a `quotedPostId` resolves to, for
	 * idempotent-replay comparison in {@see CreatePost::matchesPost()}.
	 *
	 * Identity only: unlike {@see QuoteService::prepare()} this skips the
	 * visibility and block checks, because a retry must fingerprint the same
	 * target the original write used even when the target has since become
	 * unreadable. Null means the command carries no quote or the target no
	 * longer resolves; callers treat an unresolvable quote as a mismatch
	 * unless the stored id equals the raw value.
	 */
	public function quoteObjectIdOf(?string $quotedPostId): ?string
	{
		$quotedPostId = $quotedPostId === null ? null : trim($quotedPostId);
		if ($quotedPostId === null || $quotedPostId === '') {
			return null;
		}

		$local = $this->posts->find($quotedPostId);
		if ($local !== null) {
			return $this->activities->noteIdFor($local->id);
		}

		$remote = $this->remotePosts?->findPostByObjectId($quotedPostId)
			?? $this->remotePosts?->findByActivityId($quotedPostId);

		return $remote?->objectId;
	}

	/**
	 * Reads a post as a particular viewer.
	 *
	 * A post that is not publicly visible must not be readable just because
	 * somebody guessed its id. The answer is `not found` rather than
	 * `forbidden`, so the existence of a non-public post does not leak either.
	 * A followers-only post is also readable by an accepted local follower and
	 * a direct post by one of its local recipients; the home timeline already
	 * exposes both, so the detail route must agree.
	 *
	 * @throws PostNotFoundException when the post is missing, deleted or not visible to the viewer
	 */
	public function getVisible(string $postId, ?string $viewerId): Post
	{
		$post = $this->get($postId);

		if ($this->isVisibleTo($post, $viewerId)) {
			return $post;
		}

		throw new PostNotFoundException($postId);
	}

	/**
	 * The visibility half of {@see getVisible()} for already-hydrated rows.
	 *
	 * List reads (replies, profile statuses, tagged posts) hydrates every
	 * candidate in one repository pass and then used to refetch each row
	 * through getVisible() just to re-check the audience — one extra find
	 * per row. Filtering the hydrated objects keeps one decision in one
	 * place without the refetches; a deleted row is invisible here exactly
	 * as get() would have refused it.
	 *
	 * @param list<Post> $posts
	 *
	 * @return list<Post>
	 */
	public function visiblePosts(array $posts, ?string $viewerId): array
	{
		return array_values(array_filter(
			$posts,
			fn (Post $post): bool => $this->isVisibleTo($post, $viewerId),
		));
	}

	/**
	 * Whether this viewer may read an already-hydrated post. The single-row
	 * form of {@see visiblePosts()}; engagement walks that already hold the
	 * row use it instead of refetching through getVisible().
	 */
	public function isVisibleTo(Post $post, ?string $viewerId): bool
	{
		if ($post->isDeleted()) {
			return false;
		}

		if ($post->visibility->isPubliclyVisible()) {
			return true;
		}

		if ($viewerId !== null && $post->authorId === $viewerId) {
			return true;
		}

		if ($viewerId !== null
			&& $post->visibility === Visibility::Direct
			&& in_array($viewerId, $post->recipientIds, true)
		) {
			return true;
		}

		return $viewerId !== null
			&& $post->visibility === Visibility::Followers
			&& $this->relationships?->isLocalFollower($viewerId, $post->authorId) === true;
	}

	/**
	 * Every version a visible post has been through, oldest first.
	 *
	 * The stored revisions describe the superseded versions; the live row is
	 * appended as the last entry so the list always ends with what is showing
	 * now. A never-edited post answers with that single current version
	 * rather than an empty history. Visibility is checked once against the
	 * current post: an old revision must not become a way to read a version
	 * whose audience has since narrowed.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @throws PostNotFoundException when the post is missing, deleted or not visible to the viewer
	 */
	public function history(string $postId, ?string $viewerId): array
	{
		$post = $this->getVisible($postId, $viewerId);

		$entries = [];
		foreach ($this->revisions?->forPost($postId) ?? [] as $revision) {
			$entries[] = [
				'post_id' => $revision->postId,
				'revision' => $revision->revision,
				'content' => $revision->content,
				'content_warning' => $revision->contentWarning,
				'language' => $revision->language,
				'visibility' => $revision->visibility->value,
				'attachment_ids' => $revision->attachmentIds,
				'edited_at' => Time::format($revision->editedAt),
				'current' => false,
			];
		}

		$entries[] = [
			'post_id' => $post->id,
			'revision' => $post->revision,
			'content' => $post->content,
			'content_warning' => $post->contentWarning,
			'language' => $post->language,
			'visibility' => $post->visibility->value,
			'attachment_ids' => $post->attachmentIds,
			'edited_at' => Time::format($post->editedAt ?? $post->publishedAt),
			'current' => true,
		];

		return $entries;
	}

	/**
	 * Direct replies the viewer may read, in the requested thread order, with
	 * a stable continuation cursor.
	 *
	 * The parent must be visible to the viewer, and every reply passes the
	 * same check, so a restricted member never confirms its existence. The
	 * repository scan is bounded and overfetches so replies the viewer
	 * cannot see do not silently shorten the page; `has_more` and the
	 * `next_before` cursor let the caller continue through hidden runs.
	 *
	 * `$sort` is the reader's thread order (`FeedPreference::THREAD_SORTS`);
	 * `newest` keeps the chronological keyset pagination, while the other
	 * orders collect the bounded reply window first and page the sorted list
	 * by an offset carried in `before_id` (`next_before` stays null there).
	 * `hotness` has no signal to rank by and falls back to `oldest`, and an
	 * unknown order falls back to `newest`. `$likeCounts` maps post ids to
	 * the like count `most-likes` ranks by; without it every reply ties.
	 *
	 * @param (Closure(list<string>): array<string, int>)|null $likeCounts
	 *
	 * @return array{replies: list<Post>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 *
	 * @throws PostNotFoundException when the parent is missing, deleted or not visible
	 * @throws InvalidCursorException   when the cursor is malformed
	 */
	public function replies(
		string $postId,
		int $limit,
		?string $viewerId,
		?string $before = null,
		?string $beforeId = null,
		string $sort = 'newest',
		?Closure $likeCounts = null,
	): array {
		$this->getVisible($postId, $viewerId);
		$sort = self::threadSort($sort);

		if ($sort !== 'newest') {
			return $this->sortedReplies($postId, $limit, $viewerId, $beforeId, $sort, $likeCounts);
		}

		$cursor = $this->repliesCursor($before, $beforeId);

		$visible = [];
		$lastScanned = null;
		$hasMore = false;
		$scanned = 0;
		$batchSize = min(200, max($limit * 4, $limit + 1));

		while (count($visible) < $limit && $scanned < self::REPLIES_SCAN_LIMIT) {
			$batch = $this->posts->repliesTo($postId, $batchSize, $cursor);
			if ($batch === []) {
				$hasMore = false;
				break;
			}

			$consumed = 0;
			foreach ($batch as $reply) {
				$consumed++;
				$lastScanned = $reply;
				$scanned++;
				if ($this->isVisibleTo($reply, $viewerId)) {
					$visible[] = $reply;
				}

				if (count($visible) >= $limit) {
					break;
				}
			}

			$tail = $batch[array_key_last($batch)];
			$cursor = new TimelineCursor($tail->publishedAt, $tail->id);
			// Rows of this batch the loop never inspected, or a full batch that
			// may continue in the repository, mean a next page exists.
			$hasMore = $consumed < count($batch) || count($batch) === $batchSize;
			if (count($visible) >= $limit || count($batch) < $batchSize) {
				break;
			}
		}

		return [
			'replies' => $visible,
			'has_more' => $hasMore,
			'next_before' => $hasMore && $lastScanned !== null ? Time::format($lastScanned->publishedAt) : null,
			'next_before_id' => $hasMore ? $lastScanned?->id : null,
		];
	}

	/**
	 * The order a thread read applies. `hotness` is accepted for
	 * compatibility and currently falls back to `oldest`, matching the
	 * reference clients; anything unknown keeps the historical newest-first.
	 */
	private static function threadSort(string $sort): string
	{
		return match ($sort) {
			'oldest', 'most-likes', 'random' => $sort,
			'hotness' => 'oldest',
			default => 'newest',
		};
	}

	/**
	 * Replies in a non-chronological thread order.
	 *
	 * These orders cannot page by the (published_at, id) keyset, so the same
	 * bounded scan collects every visible reply in the window, the list is
	 * ordered once, and pages continue by offset carried in `before_id`.
	 * The scan bound is the chronological path's REPLIES_SCAN_LIMIT, so on a
	 * thread larger than that the order covers the newest window only.
	 *
	 * @param (Closure(list<string>): array<string, int>)|null $likeCounts
	 *
	 * @return array{replies: list<Post>, has_more: bool, next_before: ?string, next_before_id: ?string}
	 *
	 * @throws InvalidCursorException when the offset cursor is malformed
	 */
	private function sortedReplies(
		string $postId,
		int $limit,
		?string $viewerId,
		?string $beforeId,
		string $sort,
		?Closure $likeCounts,
	): array {
		$offset = $this->sortedCursorOffset($beforeId);
		$visible = [];
		$scanned = 0;
		$cursor = null;
		$batchSize = 200;

		while ($scanned < self::REPLIES_SCAN_LIMIT) {
			$batch = $this->posts->repliesTo($postId, $batchSize, $cursor);
			if ($batch === []) {
				break;
			}

			foreach ($batch as $reply) {
				$scanned++;
				$cursor = new TimelineCursor($reply->publishedAt, $reply->id);
				if ($this->isVisibleTo($reply, $viewerId)) {
					$visible[] = $reply;
				}
			}

			if (count($batch) < $batchSize) {
				break;
			}
		}

		$this->orderReplies($visible, $sort, $viewerId, $likeCounts);

		$total = count($visible);
		$page = array_slice($visible, $offset, $limit);
		$next = $offset + count($page);
		$hasMore = $next < $total;

		return [
			'replies' => $page,
			'has_more' => $hasMore,
			'next_before' => null,
			'next_before_id' => $hasMore ? (string) $next : null,
		];
	}

	/**
	 * Orders the collected replies. Ties always fall back to the
	 * chronological order so a page boundary never depends on the sort.
	 *
	 * @param list<Post> $visible
	 * @param (Closure(list<string>): array<string, int>)|null $likeCounts
	 */
	private function orderReplies(array &$visible, string $sort, ?string $viewerId, ?Closure $likeCounts): void
	{
		if ($sort === 'oldest') {
			usort($visible, static function (Post $a, Post $b): int {
				$byTime = $a->publishedAt <=> $b->publishedAt;

				return $byTime !== 0 ? $byTime : strcmp($a->id, $b->id);
			});

			return;
		}

		if ($sort === 'most-likes') {
			$ids = [];
			foreach ($visible as $post) {
				$ids[] = $post->id;
			}
			$counts = $likeCounts === null ? [] : $likeCounts($ids);
			usort($visible, static function (Post $a, Post $b) use ($counts): int {
				$byLikes = ($counts[$b->id] ?? 0) <=> ($counts[$a->id] ?? 0);
				if ($byLikes !== 0) {
					return $byLikes;
				}

				$byTime = $b->publishedAt <=> $a->publishedAt;

				return $byTime !== 0 ? $byTime : strcmp($b->id, $a->id);
			});

			return;
		}

		if ($sort === 'random') {
			// A per-reader hash keeps the "random" order stable across pages
			// and requests; a fresh shuffle per page would repeat and skip
			// replies.
			$seed = $viewerId ?? '';
			$keys = [];
			foreach ($visible as $post) {
				$keys[$post->id] = md5($seed . '|' . $post->id);
			}
			usort($visible, static function (Post $a, Post $b) use ($keys): int {
				$byHash = strcmp($keys[$a->id], $keys[$b->id]);

				return $byHash !== 0 ? $byHash : strcmp($a->id, $b->id);
			});
		}
	}

	/**
	 * The offset a sorted thread page continues from. `before_id` carries a
	 * decimal offset for non-chronological sorts; the timestamp cursor does
	 * not apply to them.
	 *
	 * @throws InvalidCursorException
	 */
	private function sortedCursorOffset(?string $beforeId): int
	{
		if ($beforeId === null || trim($beforeId) === '') {
			return 0;
		}

		$offset = trim($beforeId);
		if (!ctype_digit($offset)) {
			throw new InvalidCursorException($beforeId);
		}

		return (int) $offset;
	}

	/**
	 * @throws InvalidCursorException
	 */
	private function repliesCursor(?string $before, ?string $beforeId): DateTimeImmutable|TimelineCursor|null
	{
		if ($before === null || trim($before) === '') {
			if ($beforeId !== null && trim($beforeId) !== '') {
				throw new InvalidCursorException($beforeId);
			}

			return null;
		}

		try {
			$timestamp = Time::parse(trim($before));
			if ($beforeId === null || trim($beforeId) === '') {
				return $timestamp;
			}

			return new TimelineCursor($timestamp, trim($beforeId));
		} catch (\InvalidArgumentException) {
			throw new InvalidCursorException($before);
		}
	}

	/**
	 * The editable source of one of the viewer's own posts.
	 *
	 * Mastodon clients refuse to offer their edit button without this route,
	 * even though the write route already exists. Like the detail read, a
	 * post that is not the viewer's answers `not found` rather than
	 * `forbidden`, so existence does not leak.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws PostNotFoundException when the post is missing, deleted or not the viewer's
	 */
	public function source(string $postId, ?string $viewerId): array
	{
		$post = $this->get($postId);

		if ($viewerId === null || $post->authorId !== $viewerId) {
			throw new PostNotFoundException($postId);
		}

		return [
			'id' => $post->id,
			'text' => $post->content,
			'spoiler_text' => $post->contentWarning,
		];
	}

	/**
	 * Where the deliveries of one of the viewer's own posts got to.
	 *
	 * Author-only like the source read: delivery state names remote inboxes
	 * and failure reasons, which are the author's business and nobody else's.
	 * Rows older than the retention window are ignored, so an old post
	 * reports nothing rather than reporting wrongly. The projection carries
	 * hosts and states only — never the activity payload or a response body.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws PostNotFoundException when the post is missing, deleted or not the viewer's
	 */
	public function delivery(string $postId, ?string $viewerId): array
	{
		$post = $this->get($postId);

		if ($viewerId === null || $post->authorId !== $viewerId) {
			throw new PostNotFoundException($postId);
		}

		$cutoff = $this->clock->now()->modify('-' . PostDeliveryRepository::RETENTION_SECONDS . ' seconds');

		$counts = [
			PostDeliveryState::Waiting->value => 0,
			PostDeliveryState::Sending->value => 0,
			PostDeliveryState::Failing->value => 0,
			PostDeliveryState::Delivered->value => 0,
			PostDeliveryState::Abandoned->value => 0,
		];

		// One row per (host, job): the same server can appear once per
		// activity the post sent it, and the per-instance entry reports the
		// most recently touched of them.
		$byHost = [];
		$total = 0;
		foreach ($this->deliveries?->forPost($postId) ?? [] as $delivery) {
			if ($delivery->updatedAt < $cutoff) {
				continue;
			}

			$total++;
			$counts[$delivery->state->value]++;
			$existing = $byHost[$delivery->host] ?? null;
			if ($existing === null || $delivery->updatedAt >= $existing->updatedAt) {
				$byHost[$delivery->host] = $delivery;
			}
		}

		$severity = [
			PostDeliveryState::Abandoned->value => 0,
			PostDeliveryState::Failing->value => 1,
			PostDeliveryState::Sending->value => 2,
			PostDeliveryState::Waiting->value => 3,
			PostDeliveryState::Delivered->value => 4,
		];

		$instances = [];
		foreach ($byHost as $host => $delivery) {
			$instances[] = [
				'host' => $host,
				'state' => $delivery->state->value,
				'tries' => $delivery->attempts,
				'last' => Time::format($delivery->updatedAt),
			];
		}

		usort($instances, static function (array $a, array $b) use ($severity): int {
			$rank = $severity[$a['state']] <=> $severity[$b['state']];

			return $rank !== 0 ? $rank : strcmp($a['host'], $b['host']);
		});

		return [
			'delivered' => $counts[PostDeliveryState::Delivered->value],
			'sending' => $counts[PostDeliveryState::Sending->value],
			'waiting' => $counts[PostDeliveryState::Waiting->value],
			'failing' => $counts[PostDeliveryState::Failing->value],
			'abandoned' => $counts[PostDeliveryState::Abandoned->value],
			'total' => $total,
			'instances' => $instances,
		];
	}

	/**
	 * Deletes a post the actor owns.
	 *
	 * @throws PostNotFoundException      when the post does not exist
	 * @throws PostAccessDeniedException  when somebody else wrote it
	 */
	public function delete(string $actorId, string $postId): void
	{
		$post = $this->get($postId);

		if ($post->authorId !== $actorId) {
			throw new PostAccessDeniedException($postId, $actorId);
		}

		$deletedAt = Time::toSecondPrecision($this->clock->now());

		$this->runWrite(function () use ($post, $postId, $deletedAt): void {
			$this->posts->softDelete($postId, $deletedAt);
			$this->events?->publish($this->streamEventFor(
				$post,
				'status.deleted',
				Time::format($deletedAt),
			));
			$this->pins?->removeForPost($postId);
			$this->linkCards?->removeForPost($postId);
			$this->atproto?->scheduleDelete($post);

			$this->enqueueDelivery($post, fn (bool $asVideo): array => $this->activities->deleteNote($post, $deletedAt), 'delete');
		});

		$this->searchIndexer?->removePost($postId, $post->authorId);
	}

	/**
	 * Edits a post the actor wrote.
	 *
	 * The author check comes first, then the optimistic one: a caller that read
	 * revision N gets a conflict instead of overwriting an edit that happened
	 * in between. Only the live version is readable afterwards; the replaced
	 * version is appended to the revision history.
	 *
	 * @throws PostNotFoundException     when the post is missing or deleted
	 * @throws PostAccessDeniedException when somebody else wrote it
	 * @throws PostConflictException     when the caller's revision is stale
	 * @throws ValidationException       when the new content or audience is refused
	 */
	public function edit(string $actorId, string $postId, UpdatePost $command): Post
	{
		$post = $this->get($postId);

		if ($post->authorId !== $actorId) {
			throw new PostAccessDeniedException($postId, $actorId);
		}

		if ($command->expectedRevision !== null && $command->expectedRevision !== $post->revision) {
			throw new PostConflictException($postId, $post->revision);
		}

		$content = $command->content === null ? $post->content : trim($command->content);

		$warning = $post->contentWarning;
		if ($command->contentWarningProvided) {
			$warning = $command->contentWarning === null ? null : trim($command->contentWarning);
			if ($warning === '') {
				$warning = null;
			}
		}

		$visibility = $command->visibility ?? $post->visibility;
		$attachmentIds = $command->attachmentIds ?? $post->attachmentIds;
		$language = $command->languageProvided
			? ($command->language === null || trim($command->language) === '' ? null : trim($command->language))
			: $post->language;

		$replyRule = $command->replyRule === null
			? $post->replyRule
			: ($this->replyPolicies?->ruleForAuthor($post->authorId, $command->replyRule)
				?? ReplyRule::forAuthor($command->replyRule));

		$this->validateAudienceChange($post, $visibility);

		// The reply target cannot change on an edit, but the parent still
		// decides whether the new visibility is allowed at all.
		$parent = $post->inReplyToId === null ? null : $this->posts->find($post->inReplyToId);
		$remoteParent = $post->remoteParentObjectId === null
			? null
			: $this->remotePosts?->findPostByObjectId($post->remoteParentObjectId);
		$remoteParentMissing = $post->remoteParentObjectId !== null && $remoteParent === null;
		$this->validateEdit(
			$post,
			$content,
			$warning,
			$attachmentIds,
			$visibility,
			$parent,
			$language,
			$remoteParent,
			$remoteParentMissing,
		);

		// An Update is only valid while the object keeps its audience. An
		// audience change stays local: re-addressing the note could widen it
		// or strand the previous delivery, and direct posts never federate.
		$deliver = $visibility === $post->visibility && $visibility !== Visibility::Direct;

		// The mention snapshot feeds both delivery tags and the `mentioned`
		// reply part, so it is refreshed whenever the text or the rule can
		// have changed — not only when the edit federates.
		$needsMentionSnapshot = $deliver || $command->content !== null || $command->replyRule !== null;
		$mentionTargets = $needsMentionSnapshot
			? $this->resolveMentions($content, $post->authorId)
			: [];
		$mentionActorIds = $post->mentionActorIds;
		if ($needsMentionSnapshot) {
			$mentionActorIds = [];
			foreach ($mentionTargets as $target) {
				$mentionActorIds[] = $target->actorId;
			}
		}

		$editedAt = Time::toSecondPrecision($this->clock->now());
		$edited = new Post(
			id: $post->id,
			authorId: $post->authorId,
			content: $content,
			visibility: $visibility,
			publishedAt: $post->publishedAt,
			contentWarning: $warning,
			attachmentIds: $attachmentIds,
			poll: $post->poll,
			recipientIds: $post->recipientIds,
			inReplyToId: $post->inReplyToId,
			remoteParentObjectId: $post->remoteParentObjectId,
			remoteParentAuthorId: $post->remoteParentAuthorId,
			editedAt: $editedAt,
			revision: $post->revision + 1,
			quotedObjectId: $post->quotedObjectId,
			quoteState: $post->quoteState,
			quoteAuthorizationId: $post->quoteAuthorizationId,
			quoteRequestId: $post->quoteRequestId,
			archivedAt: $post->archivedAt,
			language: $language,
			replyRule: $replyRule,
			replyGrantees: $this->replyPolicies?->grantees(
				$post->authorId,
				$replyRule,
				$mentionActorIds,
			) ?? ($command->replyRule === null
				? $post->replyGrantees
				: [$this->activities->actorId($post->authorId)]),
			mentionActorIds: $mentionActorIds,
		);

		$snapshot = new PostRevision(
			postId: $post->id,
			revision: $post->revision,
			content: $post->content,
			contentWarning: $post->contentWarning,
			visibility: $post->visibility,
			attachmentIds: $post->attachmentIds,
			editedAt: $post->editedAt ?? $post->publishedAt,
			language: $post->language,
		);

		$this->runWrite(function () use ($post, $edited, $snapshot, $editedAt, $deliver, $mentionTargets): void {
			$this->posts->update($edited);
			if ($edited->visibility !== $post->visibility) {
				$this->events?->publish($this->streamEventFor(
					$post,
					'status.deleted',
					Time::format($editedAt),
				));
				$this->events?->publish($this->streamEventFor(
					$edited,
					'status.created',
					Time::format($editedAt),
				));
			} else {
				$this->events?->publish($this->streamEventFor(
					$edited,
					'status.updated',
					Time::format($editedAt),
				));
			}
			$this->revisions?->add($snapshot);
			// The card is keyed by revision: the old preview is dropped and a
			// new fetch is queued only when the edited post stays public.
			$this->linkCards?->schedule($edited);
			if (!$edited->visibility->mayListPublicly()) {
				// AT Protocol records are public. If this post was mirrored while
				// public, remove that record in the same durable transaction as
				// the audience change so a stale public copy cannot leak it.
				$this->atproto?->scheduleDelete($post);
			} elseif ($edited->visibility === Visibility::Public) {
				$this->atproto?->scheduleUpdate($edited);
			}

			if ($deliver) {
				$this->enqueueDelivery(
					$edited,
					fn (bool $asVideo): array => $this->activities->updateNote($edited, $editedAt, $asVideo),
					'update',
					$mentionTargets,
				);
			}
		});

		if ($visibility !== Visibility::Public) {
			$this->pins?->removeForPost($post->id);
		}

		$this->searchIndexer?->indexPost($edited);

		return $edited;
	}

	/**
	 * Archives a post the actor owns.
	 *
	 * Archiving changes only local listing state: no Delete is dispatched and
	 * the post's public URL keeps resolving. A pinned post is unpinned because
	 * a featured collection must not advertise a post hidden from the profile.
	 *
	 * @throws PostNotFoundException     when the post does not exist
	 * @throws PostAccessDeniedException when somebody else wrote it
	 */
	public function archive(string $actorId, string $postId): Post
	{
		$post = $this->get($postId);
		if ($post->authorId !== $actorId) {
			throw new PostAccessDeniedException($postId, $actorId);
		}

		if (!$post->isArchived()) {
			$archivedAt = Time::toSecondPrecision($this->clock->now());
			$this->posts->archive($postId, $archivedAt);
			$this->pins?->removeForPost($postId);
			$this->searchIndexer?->removePost($postId, $post->authorId);
		}

		return $this->get($postId);
	}

	/**
	 * Reverses {@see archive()} and restores public discovery indexing when
	 * the post is public. No federation activity is involved either way.
	 *
	 * @throws PostNotFoundException     when the post does not exist
	 * @throws PostAccessDeniedException when somebody else wrote it
	 */
	public function unarchive(string $actorId, string $postId): Post
	{
		$post = $this->get($postId);
		if ($post->authorId !== $actorId) {
			throw new PostAccessDeniedException($postId, $actorId);
		}

		$this->posts->unarchive($postId);
		$restored = $this->get($postId);
		if ($restored->visibility === Visibility::Public) {
			$this->searchIndexer?->indexPost($restored);
		}

		return $restored;
	}

	/**
	 * @return list<Post>
	 */
	public function archived(string $actorId, int $limit = 20, ?DateTimeImmutable $before = null, ?string $beforeId = null): array
	{
		return $this->posts->archivedTimeline($actorId, max(1, min(40, $limit)), $before, $beforeId);
	}

	/**
	 * Whether an `in_reply_to_id` value names a remote object rather than a
	 * local post. Local post URLs on this instance still resolve locally via
	 * {@see ActivityFactory::postIdFromUrl()}; every other absolute http(s)
	 * URL is a federation object id.
	 */
	private function isRemoteParentRef(string $inReplyToId): bool
	{
		if ($this->activities->postIdFromUrl($inReplyToId) !== null) {
			return false;
		}

		$scheme = parse_url($inReplyToId, PHP_URL_SCHEME);

		return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true);
	}

	/**
	 * Resolves a remote reply target from the stored federation posts.
	 *
     * The same visibility rule as a read applies: an unknown, deleted or
     * audience-restricted remote post is the same 422 as a missing local
     * parent, so the write route never becomes an existence oracle.
     *
     * @throws ValidationException
     */
	private function remoteParentFor(string $objectId, string $authorId): RemotePost
	{
		$post = $this->remotePosts?->findPostByObjectId($objectId);
		if ($post === null && $this->remoteImporter !== null) {
			// The target may simply not be cached yet: the host can fetch it
			// from its origin. A failed or refused fetch keeps the same
			// not-visible answer as an unknown object.
			try {
				$post = $this->remoteImporter->ensure($objectId);
			} catch (Throwable) {
				$post = null;
			}
		}
		if ($post === null) {
			throw new ValidationException([
				'in_reply_to_id' => 'The reply target does not exist or is not visible to this account.',
			]);
		}

		$missing = [
			'in_reply_to_id' => 'The reply target does not exist or is not visible to this account.',
		];

		if ($this->remoteAccess !== null) {
			$visible = $this->remoteAccess->viewerMayRead($post, $authorId);
		} else {
			// Without the shared policy only verified public content is safe
			// to reply to; anything else fails closed.
			$visible = $post->audience === Visibility::Public || $post->audience === Visibility::Unlisted;
		}

		if ($post->deletedAt !== null || !$visible) {
			$missing = [
				'in_reply_to_id' => 'The reply target does not exist or is not visible to this account.',
			];
			if (!$visible && $post->deletedAt === null) {
				$refreshed = $this->refreshAudienceOnce($objectId, $post, $authorId);
				if ($refreshed !== null) {
					$post = $refreshed;
					$visible = true;
				}
			}
			if ($post->deletedAt !== null || !$visible) {
				throw new ValidationException($missing);
			}
		}

		return $post;
	}

	/**
	 * One audience re-check for a stored row whose audience was never
	 * recorded. Mirrors the reaction path: only `NULL` rows qualify, the
	 * refreshed row is re-authorized through the same read rule, and any
	 * failure keeps the original refusal.
	 */
	private function refreshAudienceOnce(string $objectId, RemotePost $post, string $authorId): ?RemotePost
	{
		if ($post->audience !== null
			|| $this->remoteAudienceRefresher === null
			|| $this->remotePosts === null
		) {
			return null;
		}

		try {
			$this->remoteAudienceRefresher->refreshAudience($objectId);
		} catch (\Throwable) {
			return null;
		}

		$refreshed = $this->remotePosts->findPostByObjectId($objectId);
		if ($refreshed === null || $refreshed->deletedAt !== null) {
			return null;
		}

		$visible = $this->remoteAccess !== null
			? $this->remoteAccess->viewerMayRead($refreshed, $authorId)
			: ($refreshed->audience === Visibility::Public || $refreshed->audience === Visibility::Unlisted);

		return $visible ? $refreshed : null;
	}

	/**
	 * Resolves a reply target through the same visibility check as a read.
	 *
	 * A missing parent and a parent the author may not see are the same 422:
	 * the write route must not turn an invisible post into an existence
	 * oracle. The parent is needed before recipient validation, because a
	 * direct reply inherits the participants of a direct parent.
	 */
	private function parentFor(?string $inReplyToId, string $authorId): ?Post
	{
		if ($inReplyToId === null) {
			return null;
		}

		try {
			return $this->getVisible($inReplyToId, $authorId);
		} catch (PostNotFoundException) {
			throw new ValidationException([
				'in_reply_to_id' => 'The reply target does not exist or is not visible to this account.',
			]);
		}
	}

	/**
	 * @return list<string>
	 */
	private function recipientsFor(CreatePost $command, ?Post $parent, string $authorId): array
	{
		$raw = $command->recipientIds;
		$errors = [];

		if (!array_is_list($raw)) {
			throw new ValidationException(['recipient_ids' => 'Recipients must be a list of local account ids.']);
		}

		$recipients = [];
		foreach ($raw as $recipientId) {
			if (!is_string($recipientId) || trim($recipientId) === '') {
				$errors['recipient_ids'] = 'Every recipient must be a non-empty local account id.';
				continue;
			}

			$recipientId = trim($recipientId);
			if ($recipientId === $authorId) {
				$errors['recipient_ids'] = 'A direct post cannot address its own author.';
				continue;
			}

			if (isset($recipients[$recipientId])) {
				$errors['recipient_ids'] = 'A recipient cannot be repeated.';
				continue;
			}

			$recipients[$recipientId] = $recipientId;
		}

		if ($command->visibility !== Visibility::Direct && $recipients !== []) {
			$errors['recipient_ids'] = 'Recipients are only used by direct posts.';
		}

		if ($command->visibility === Visibility::Direct && $parent !== null) {
			// A direct reply is part of the parent conversation. Keeping the
			// parent author and participants makes it visible to the people
			// who can already see the message it answers.
			if ($parent->authorId !== $authorId) {
				$recipients[$parent->authorId] = $parent->authorId;
			}

			foreach ($parent->recipientIds as $recipientId) {
				if ($recipientId !== $authorId) {
					$recipients[$recipientId] = $recipientId;
				}
			}
		}

		if ($command->visibility === Visibility::Direct) {
			if ($this->relationships === null) {
				$errors['recipient_ids'] = 'Direct posts require a configured local actor directory.';
			} else {
				foreach ($recipients as $recipientId) {
					if (!$this->relationships->hasLocalActor($recipientId)) {
						$errors['recipient_ids'] = 'Every direct recipient must be a known local account.';
						break;
					}
				}
			}

			if ($this->directMessagePolicy !== null) {
				foreach ($recipients as $recipientId) {
					if (!$this->directMessagePolicy->allows($authorId, $recipientId)) {
						$errors['recipient_ids'] = 'This account does not accept direct messages from the sender.';
						break;
					}
				}
			}
		}

		if ($errors !== []) {
			throw new ValidationException($errors);
		}

		return array_values($recipients);
	}

	/**
	 * The author's reply rule on the parent, checked against the replier.
	 *
	 * A missing policy service leaves every reply allowed: the rule is a new
	 * column, and an assembly without the service must not lock threads that
	 * predate it.
	 *
	 * @return array<string, string>
	 */
	private function replyPolicyErrors(?Post $parent, ?RemotePost $remoteParent, string $authorId): array
	{
		if ($this->replyPolicies === null) {
			return [];
		}

		if ($parent !== null && !$this->replyPolicies->allowsLocalReply($parent, $authorId)) {
			return ['in_reply_to_id' => $this->replyPolicies->describe($parent->replyRule)];
		}

		if ($remoteParent !== null && !$this->replyPolicies->allowsRemoteParentReply($remoteParent, $authorId)) {
			return ['in_reply_to_id' => $this->replyPolicies->describeRemote()];
		}

		return [];
	}

	/**
	 * @param list<string> $recipientIds
	 * @param array<string, string> $errors
	 */
	private function validate(
		CreatePost $command,
		string $content,
		?string $warning,
		array $recipientIds,
		?Post $parent,
		?RemotePost $remoteParent = null,
		?string $writerId = null,
		?string $authorId = null,
	): void {
		$errors = [];

		if (trim($command->authorId) === '') {
			$errors['author'] = 'A post needs an author.';
		}
		$language = $command->language === null ? '' : trim($command->language);
		if ($language !== ''
			&& (strlen($language) > 35
				|| preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/D', $language) !== 1)
		) {
			$errors['language'] = 'language must be a valid BCP 47 language tag.';
		}

		$errors += $this->contentErrors(
			$content,
			$warning,
			$command->attachmentIds !== [] || $command->poll !== null,
		);
		// Attachments belong to the person who uploaded them, which is the
		// writer even when the post is published as a team.
		$errors += $this->attachmentErrors($command->attachmentIds, $writerId ?? $command->authorId);
		$errors += $this->parentErrors($parent, $command->visibility);
		$errors += $this->remoteParentErrors($remoteParent, $command->visibility);
		$errors += $this->replyPolicyErrors($parent, $remoteParent, $authorId ?? $command->authorId);

		if ($command->visibility === Visibility::Direct && $remoteParent !== null) {
			$errors['in_reply_to_id'] = 'A direct reply needs a local parent.';
		}

		if ($command->visibility === Visibility::Direct && $recipientIds === []) {
			$errors['recipient_ids'] = 'A direct post needs at least one local recipient.';
		}

		if ($errors !== []) {
			throw new ValidationException($errors);
		}
	}

	/**
	 * The validation an edit shares with a create, so the two cannot drift.
	 *
	 * @param list<string> $attachmentIds
	 */
	private function validateEdit(
		Post $post,
		string $content,
		?string $warning,
		array $attachmentIds,
		Visibility $visibility,
		?Post $parent,
		?string $language,
		?RemotePost $remoteParent = null,
		bool $remoteParentMissing = false,
	): void {
		$errors = $this->contentErrors(
			$content,
			$warning,
			$attachmentIds !== [] || $post->poll !== null,
		)
			+ $this->attachmentErrors($attachmentIds, $post->authorId)
			+ $this->parentErrors($parent, $visibility)
			+ $this->remoteParentErrors($remoteParent, $visibility, $remoteParentMissing);
		if ($language !== null && (strlen($language) > 35
			|| preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/D', $language) !== 1)
		) {
			$errors['language'] = 'language must be a valid BCP 47 language tag.';
		}

		if ($errors !== []) {
			throw new ValidationException($errors);
		}
	}

	/**
	 * An edit must not widen who can see the post.
	 *
	 * Direct posts are excluded entirely: their audience is an explicit list
	 * of local recipients that an edit cannot change, so moving one into or
	 * out of the direct model would change a different audience than the one
	 * the recipients agreed to.
	 */
	private function validateAudienceChange(Post $post, Visibility $target): void
	{
		if ($target === $post->visibility) {
			return;
		}

		if ($post->visibility === Visibility::Direct || $target === Visibility::Direct) {
			throw new ValidationException([
				'visibility' => 'A direct post keeps its audience; its recipients cannot be edited.',
			]);
		}

		if ($this->audienceRank($target) > $this->audienceRank($post->visibility)) {
			throw new ValidationException(['visibility' => 'An edit cannot widen the audience of a post.']);
		}
	}

	private function audienceRank(Visibility $visibility): int
	{
		return match ($visibility) {
			Visibility::Direct => 0,
			Visibility::Followers => 1,
			Visibility::Unlisted => 2,
			Visibility::Public => 3,
		};
	}

	/**
	 * @return array<string, string>
	 */
	private function contentErrors(string $content, ?string $warning, bool $hasMedia): array
	{
		$errors = [];

		// A media-only post is valid. Only an empty post without an attachment
		// or poll has nothing to publish and is refused.
		if (mb_strlen($content) === 0 && !$hasMedia) {
			$errors['content'] = 'A post needs text or media.';
		} elseif (TextLength::mastodonWeighted($content) > self::MAX_CONTENT_LENGTH) {
			$errors['content'] = 'A post may be at most ' . self::MAX_CONTENT_LENGTH . ' characters long.';
		}

		if ($warning !== null && mb_strlen($warning) > self::MAX_CONTENT_WARNING_LENGTH) {
			$errors['content_warning'] = 'A content warning may be at most '
				. self::MAX_CONTENT_WARNING_LENGTH . ' characters long.';
		}

		return $errors;
	}

	/**
	 * @param array<mixed> $attachmentIds
	 *
	 * @return array<string, string>
	 */
	private function attachmentErrors(array $attachmentIds, string $authorId): array
	{
		if (!array_is_list($attachmentIds)) {
			return ['attachment_ids' => 'Attachments must be a list of ids.'];
		}

		$maxAttachments = $this->maxAttachments();
		if (count($attachmentIds) > $maxAttachments) {
			return ['attachment_ids' => 'A post may have at most ' . $maxAttachments . ' attachments.'];
		}

		$seen = [];
		foreach ($attachmentIds as $attachmentId) {
			if (!is_string($attachmentId) || $attachmentId === '') {
				return ['attachment_ids' => 'An attachment id must be a non-empty string.'];
			}

			if (isset($seen[$attachmentId])) {
				return ['attachment_ids' => 'An attachment cannot be used twice.'];
			}

			$seen[$attachmentId] = true;
			$attachment = $this->attachments->find($attachmentId);
			if ($attachment === null || $attachment->ownerId !== $authorId) {
				return ['attachment_ids' => 'An attachment does not exist for this account.'];
			}
		}

		return [];
	}

	/**
	 * @return array<string, string>
	 */
	private function parentErrors(?Post $parent, Visibility $visibility): array
	{
		if ($parent === null) {
			return [];
		}

		if ($parent->visibility === Visibility::Direct && $visibility !== Visibility::Direct) {
			return ['in_reply_to_id' => 'A reply to a direct post must also be direct.'];
		}

		if ($parent->visibility === Visibility::Followers
			&& ($visibility === Visibility::Public || $visibility === Visibility::Unlisted)
		) {
			return ['in_reply_to_id' => 'A reply to a followers-only post cannot be public or unlisted.'];
		}

		return [];
	}

	/**
	 * The remote counterpart of {@see parentErrors()}: a verified followers
	 * audience — and an unknown legacy audience, which fails closed — keeps
	 * the same no-public-reply rule a local followers post applies.
	 *
	 * @return array<string, string>
	 */
	private function remoteParentErrors(?RemotePost $parent, Visibility $visibility, bool $parentMissing = false): array
	{
		if ($parent === null && !$parentMissing) {
			return [];
		}

		$restricted = $parentMissing
			|| $parent === null
			|| $parent->audience === Visibility::Followers
			|| $parent->audience === Visibility::Direct
			|| $parent->audience === null;

		if ($restricted && ($visibility === Visibility::Public || $visibility === Visibility::Unlisted)) {
			return ['in_reply_to_id' => 'A reply to a followers-only post cannot be public or unlisted.'];
		}

		return [];
	}

	private function maxAttachments(): int
	{
		$configured = $this->config?->getInt('social', self::CONFIG_MAX_ATTACHMENTS, Post::MAX_ATTACHMENTS)
			?? Post::MAX_ATTACHMENTS;

		return max(1, min(Post::MAX_ATTACHMENTS, $configured));
	}

	/**
	 * A reply notifies its parent author; a direct post notifies every other
	 * recipient. The notification service uses a deterministic id, so the
	 * parent author appearing in both sets is still one row.
	 */
	/**
	 * @param list<MentionTarget> $mentionTargets
	 */
	private function recordMentions(Post $post, ?Post $parent, array $mentionTargets = []): void
	{
		if ($this->notifications === null) {
			return;
		}

		$notified = [$post->authorId => true];
		if ($parent !== null && $parent->authorId !== $post->authorId) {
			$this->notifications->recordMention($parent->authorId, $post->authorId, $post->id);
			$notified[$parent->authorId] = true;
		}

		foreach ($post->recipientIds as $recipientId) {
			if ($recipientId !== $post->authorId && !isset($notified[$recipientId])) {
				$this->notifications->recordMention($recipientId, $post->authorId, $post->id);
				$notified[$recipientId] = true;
			}
		}

		foreach ($mentionTargets as $target) {
			$recipientId = $target->localId;
			if ($recipientId !== null && !isset($notified[$recipientId])) {
				$this->notifications->recordMention($recipientId, $post->authorId, $post->id);
				$notified[$recipientId] = true;
			}
		}
	}

	/**
	 * Parses the handles in the text and resolves them to local accounts or
	 * remote actors. Resolution is best effort: an unreachable WebFinger or
	 * actor document must never prevent the post from being stored.
	 *
	 * @return list<MentionTarget>
	 */
	private function resolveMentions(string $content, string $authorId): array
	{
		if (preg_match_all(self::MENTION_PATTERN, $content, $matches, PREG_SET_ORDER) === false) {
			return [];
		}

		$targets = [];
		$seen = [];
		foreach ($matches as $match) {
			$user = rtrim((string) ($match[1] ?? ''), '.');
			$host = isset($match[2]) && $match[2] !== '' ? strtolower((string) $match[2]) : null;
			if ($user === '') {
				continue;
			}

			if ($host === null || $this->isLocalMentionHost($host)) {
				$localId = strtolower($user);
				if ($localId === $authorId || $this->relationships?->hasLocalActor($localId) !== true) {
					continue;
				}

				$target = new MentionTarget(
					handle: $localId,
					actorId: $this->activities->actorId($localId),
					localId: $localId,
				);
			} else {
				$handle = strtolower($user . '@' . $host);
				try {
					$target = $this->mentions?->resolve($handle);
				} catch (Throwable) {
					$target = null;
				}

				if ($target === null || $target->inboxUrl === null) {
					continue;
				}
			}

			if (isset($seen[$target->actorId])) {
				continue;
			}

			$seen[$target->actorId] = true;
			$targets[] = $target;
		}

		return $targets;
	}

	private function isLocalMentionHost(string $host): bool
	{
		$base = $this->activities->baseUrl();
		$configured = strtolower((string) parse_url($base, PHP_URL_HOST));
		$host = strtolower(rtrim($host, '.'));

		if ($host === $configured) {
			return true;
		}

		$port = parse_url($base, PHP_URL_PORT);

		return is_int($port) && $host === $configured . ':' . $port;
	}

	/**
	 * Runs the database writes of one use case in one transaction when the
	 * host supplied a transaction runner. The in-memory assembly runs the same
	 * closure directly; its repositories have no transaction to join.
	 *
	 * @param Closure(): void $write
	 */
	private function runWrite(Closure $write): void
	{
		if ($this->transactions === null) {
			$write();

			return;
		}

		$this->transactions->transaction($write);
	}

	/**
	 * Re-sends a live local post as an ActivityPub Update.
	 *
	 * Used when something peers should know changed without an edit of the
	 * text — today that is the photo tag list, which remote servers can only
	 * learn about by seeing the note again. The post row and its revision
	 * history stay untouched; the activity id carries a fresh discriminator
	 * so each resend is a new version to the peer rather than a retry of the
	 * last Update. Content mentions are resolved again and merged with the
	 * supplied targets, so the resent object keeps every `Mention` tag.
	 *
	 * @param list<MentionTarget> $mentionTargets people to add to the mention set
	 */
	public function resendUpdate(Post $post, array $mentionTargets = []): void
	{
		if ($post->isDeleted() || $post->visibility === Visibility::Direct) {
			return;
		}

		$targets = $this->resolveMentions($post->content, $post->authorId);
		$seen = [];
		foreach ($targets as $target) {
			$seen[$target->actorId] = true;
		}
		foreach ($mentionTargets as $target) {
			if (!isset($seen[$target->actorId])) {
				$seen[$target->actorId] = true;
				$targets[] = $target;
			}
		}

		$at = Time::toSecondPrecision($this->clock->now());
		$discriminator = 'tags-' . $this->ids->generate();

		$this->enqueueDelivery(
			$post,
			fn (bool $asVideo): array => $this->activities->updateNote($post, $at, $asVideo, $discriminator),
			'update',
			$targets,
		);
	}

	/**
	 * @param Closure(bool $asVideo): array<string, mixed> $buildActivity
	 */
	/**
	 * @param list<MentionTarget> $mentionTargets
	 */
	private function enqueueDelivery(
		Post $post,
		Closure $buildActivity,
		string $operation,
		array $mentionTargets = [],
	): void {
		// Direct posts are local-only: their recipients are local ids, not
		// remote inboxes. Delivering them to the author's followers would
		// leak a message the audience did not ask for.
		if ($post->visibility === Visibility::Direct) {
			return;
		}
		if ($this->inboundBlocks !== null) {
			$mentionTargets = array_values(array_filter(
				$mentionTargets,
				fn (MentionTarget $target): bool => !$this->inboundBlocks->isBlocked($post->authorId, $target->actorId),
			));
		}

		// A suspended or domain-blocked mention target is refused delivery;
		// a silenced one still receives the activity.
		if ($this->moderation !== null) {
			$mentionTargets = array_values(array_filter(
				$mentionTargets,
				fn (MentionTarget $target): bool => $this->moderation->allowsFederation($target->actorId),
			));
		}

		$mentionInboxes = [];
		foreach ($mentionTargets as $target) {
			if ($target->inboxUrl !== null && trim($target->inboxUrl) !== '') {
				$mentionInboxes[] = $target->inboxUrl;
			}
		}

		// A reply to a remote post is delivered to the parent's author even
		// when the local author has no followers at all — that inbox is the
		// only way the remote side learns the reply exists. Resolution is
		// best effort like a mention: an unreachable actor document must not
		// block the local write, and a block in either direction skips it.
		$parentInbox = $this->remoteParentInbox($post);

		$inboxes = array_values(array_unique(array_filter(
			array_merge($this->inboxes->inboxesFor($post->authorId), $mentionInboxes, $parentInbox),
			static fn (mixed $inbox): bool => is_string($inbox) && trim($inbox) !== '',
		)));

		if ($inboxes === []) {
			return;
		}

		// The canonical document is built once; a `Video` variant is built at
		// most once more, only when some inbox's cached peer capability asks
		// for it. Each job carries its final signed-over body, so a queue
		// retry or a later cache change never alters what was promised.
		$canonical = $this->withMentionTags($buildActivity(false), $mentionTargets);
		$video = null;
		$keyId = $this->activities->keyId($post->authorId);

		foreach ($inboxes as $inbox) {
			$asVideo = $this->peerRepresentation?->publishesVideoObjects($inbox) ?? false;

			if ($asVideo && $video === null) {
				$candidate = $this->withMentionTags($buildActivity(true), $mentionTargets);
				// A post that cannot make a valid Video still produced the
				// Note; there is nothing to vary, so reuse the canonical body.
				$video = ($candidate['object']['type'] ?? null) === 'Video' ? $candidate : false;
			}

			$activity = $asVideo && is_array($video) ? $video : $canonical;

			$job = $this->queue->push(JobType::FEDERATION_DELIVER, [
				'inbox' => $inbox,
				'activity' => $activity,
				'key_id' => $keyId,
				// The dispatch-time freshness check: a retried Create, Update
				// or Delete must not resurrect or regress the post after a
				// later activity already superseded it.
				'guard' => [
					'type' => 'post',
					'post_id' => $post->id,
					'operation' => $operation,
					'revision' => $post->revision,
				],
			], subject: JobSubject::account($post->authorId));

			$this->recordDelivery($post, $job->id, $inbox);
		}
	}

	/**
	 * Remembers where this delivery got to. The queue deletes a completed
	 * job, so without the record "delivered" and "never queued" look the
	 * same. Recording is best-effort like the enqueue itself: an inbox whose
	 * URL has no parseable host still gets its job, just no diagnostic row.
	 */
	private function recordDelivery(Post $post, string $jobId, string $inbox): void
	{
		if ($this->deliveries === null) {
			return;
		}

		$host = parse_url($inbox, PHP_URL_HOST);
		if (!is_string($host) || trim($host) === '') {
			return;
		}

		$now = Time::toSecondPrecision($this->clock->now());
		$this->deliveries->record(new PostDelivery(
			jobId: $jobId,
			postId: $post->id,
			inbox: $inbox,
			host: $host,
			state: PostDeliveryState::Waiting,
			attempts: 0,
			lastError: null,
			createdAt: $now,
			updatedAt: $now,
		));
	}

	/**
	 * The inbox of a remote reply target's author, or an empty list.
	 *
	 * @return list<string>
	 */
	private function remoteParentInbox(Post $post): array
	{
		$authorId = $post->remoteParentAuthorId;
		if ($authorId === null) {
			return [];
		}

		if ($this->inboundBlocks?->isBlocked($post->authorId, $authorId) === true) {
			return [];
		}

		if ($this->moderation?->allowsFederation($authorId) === false) {
			return [];
		}

		// The dedicated resolver only needs the actor's inbox; the full actor
		// fetch additionally demands a signing key that minimal peers may omit.
		$inbox = $this->actorInboxes?->inboxFor($authorId);
		if (is_string($inbox) && trim($inbox) !== '') {
			return [trim($inbox)];
		}

		if ($this->remoteActors === null) {
			return [];
		}

		try {
			$actor = $this->remoteActors->fetch($authorId);
		} catch (Throwable) {
			return [];
		}

		$inbox = $actor->sharedInboxUrl ?? $actor->inboxUrl;

		return trim($inbox) === '' ? [] : [$inbox];
	}

	/**
	 * Adds the standard `Mention` tags and puts the mentioned actors into the
	 * `cc` audience. Delivery already includes their inboxes, but without the
	 * tag a peer renders the text as plain prose and cannot notify the actor.
	 *
	 * @param array<string, mixed> $activity
	 * @param list<MentionTarget>  $targets
	 *
	 * @return array<string, mixed>
	 */
	private function withMentionTags(array $activity, array $targets): array
	{
		if ($targets === []) {
			return $activity;
		}

		$tags = [];
		$cc = is_array($activity['cc'] ?? null) ? array_values($activity['cc']) : [];
		foreach ($targets as $target) {
			$tags[] = [
				'type' => 'Mention',
				'href' => $target->actorId,
				'name' => '@' . $target->handle,
			];

			if (!in_array($target->actorId, $cc, true)) {
				$cc[] = $target->actorId;
			}
		}

		$activity['tag'] = $tags;
		$activity['cc'] = $cc;

		if (is_array($activity['object'] ?? null)) {
			$activity['object']['tag'] = $tags;
			$activity['object']['cc'] = $cc;
		}

		return $activity;
	}
}
