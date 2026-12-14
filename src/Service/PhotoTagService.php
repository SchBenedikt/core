<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\MentionResolver;
use AlohaSocial\Core\Domain\Federation\MentionTarget;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Tagging\PhotoTag;
use AlohaSocial\Core\Domain\Tagging\PhotoTagRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Support\Time;
use Closure;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_pop;
use function count;
use function is_string;
use function mb_strtolower;
use function mb_strlen;
use function parse_url;
use function preg_match;
use function rtrim;
use function str_contains;
use function strtolower;
use function trim;

use const PHP_URL_HOST;
use const PHP_URL_PORT;

/**
 * Naming people in a post's photo.
 *
 * The rules mirror the photo networks this replaces: only the post's author
 * writes the list, the list is whole (re-sending it is a no-op, dropping a
 * name untags them), a post without a picture cannot name anybody, and a
 * list is capped so tagging cannot become a mailing list. A tag never
 * changes who may see the post — the "tagged" read goes through the same
 * per-reader visibility check as any other post — and notifications still
 * pass through the recipient's sender policy, so a tag cannot bypass a
 * block or a mute.
 */
final class PhotoTagService
{
	public const MAX_TAGS = 20;

	public const MAX_TAGGED_PAGE = 40;

	private const HANDLE_PATTERN = '/^@?([A-Za-z0-9_][A-Za-z0-9_.-]{0,63})(?:@([A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::\d+)?))?$/u';

	public function __construct(
		private readonly PhotoTagRepository $tags,
		private readonly PostRepository $posts,
		private readonly AttachmentRepository $attachments,
		private readonly PostService $postService,
		private readonly ActivityFactory $activities,
		private readonly Clock $clock,
		private readonly ?MentionResolver $mentions = null,
		private readonly ?LocalActorDirectory $localActors = null,
		private readonly ?NotificationService $notifications = null,
		private readonly ?TransactionRunner $transactions = null,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * Replaces the post's tag list with the resolved `$handles`.
	 *
	 * Handles that resolve to nobody are dropped rather than failing the
	 * rest, matching how a mention to an unknown actor is ignored. Names
	 * newly added for a local account are notified as mentions; the
	 * notification service's sender policy still decides whether the
	 * recipient sees it.
	 *
	 * @param list<string> $handles
	 *
	 * @return list<PhotoTag> the stored tags
	 *
	 * @throws PostNotFoundException    when the post is missing, deleted, or not the author's
	 * @throws ValidationException     when the post has no picture or too many names
	 */
	public function setTags(string $postId, string $authorId, array $handles): array
	{
		$post = $this->authorisedPost($postId, $authorId);
		$this->assertHasPicture($post);

		$submitted = 0;
		foreach ($handles as $handle) {
			if (is_string($handle) && trim($handle) !== '') {
				$submitted++;
			}
		}
		if ($submitted > self::MAX_TAGS) {
			throw new ValidationException([
				'accounts' => 'A post can name at most ' . self::MAX_TAGS . ' people.',
			]);
		}

		$resolved = $this->resolveHandles($handles);

		$now = Time::toSecondPrecision($this->clock->now());
		$photoTags = [];
		foreach ($resolved as $subject => $target) {
			$photoTags[] = new PhotoTag(
				postId: $postId,
				subject: $subject,
				actorId: $target['actor_id'],
				handle: $target['handle'],
				localId: $target['local_id'],
				createdAt: $now,
				taggedBy: $authorId,
			);
		}

		$previous = [];
		foreach ($this->tags->tagsForPost($postId) as $existing) {
			$previous[$existing->subject] = true;
		}

		$this->runWrite(function () use ($postId, $photoTags): void {
			$this->tags->replaceForPost($postId, $photoTags);
		});

		$added = [];
		$current = [];
		foreach ($photoTags as $tag) {
			$current[$tag->subject] = true;
			if (!isset($previous[$tag->subject])) {
				$added[] = $tag;
			}
		}

		foreach ($added as $tag) {
			if ($tag->localId !== null && $tag->localId !== $post->authorId) {
				$this->notifications?->recordMention($tag->localId, $post->authorId, $postId);
			}
		}

		// Peers only learn the tag list by seeing the note again, so any
		// change — names added or dropped, even down to none — goes out as
		// an Update carrying the full new mention set.
		$removed = false;
		foreach ($previous as $subject => $_) {
			if (!isset($current[$subject])) {
				$removed = true;
				break;
			}
		}
		if ($added !== [] || $removed) {
			$this->resendTags($post);
		}

		return $photoTags;
	}

	/**
	 * Takes the viewer's own name off a post.
	 *
	 * Being named in somebody's picture is not something to need their
	 * permission to leave, so this deliberately does not check whether the
	 * viewer may read the post: the tag row is the only thing consulted.
	 *
	 * @return bool whether the viewer was actually named
	 */
	public function untagme(string $postId, string $viewerId): bool
	{
		$removed = $this->tags->remove($postId, $viewerId);
		if ($removed) {
			// The tagged person leaving stays silent on the wire; only the
			// post's own author republishes the smaller tag list.
			$this->resendWhenAuthor($postId, $viewerId);
		}

		return $removed;
	}

	/**
	 * Removes one name from a post's tag list.
	 *
	 * The post's author may remove any name; anybody else may remove only
	 * their own. A requester who is neither gets the same not-found answer
	 * an unknown post gets, so the route is not an existence oracle.
	 *
	 * @return bool whether a tag was actually removed
	 *
	 * @throws PostNotFoundException when the post is missing or deleted
	 */
	public function untag(string $postId, string $targetSubject, string $requesterId): bool
	{
		$post = $this->posts->find($postId);
		if ($post === null || $post->deletedAt !== null) {
			throw new PostNotFoundException($postId);
		}

		if ($requesterId !== $post->authorId && $requesterId !== $targetSubject) {
			throw new PostNotFoundException($postId);
		}

		$removed = $this->tags->remove($postId, $targetSubject);
		if ($removed && $requesterId === $post->authorId) {
			$this->resendTags($post);
		}

		return $removed;
	}

	/**
	 * Every account named in the post.
	 *
	 * @return list<PhotoTag>
	 */
	public function tagsForPost(string $postId): array
	{
		return $this->tags->tagsForPost($postId);
	}

	/**
	 * The tag rows naming `$subject`, newest first — the raw material of the
	 * "photos of you" page. Which posts the reader may see is decided by
	 * {@see self::taggedPosts()}, never by this list.
	 *
	 * @return list<PhotoTag>
	 */
	public function taggedTags(
		string $subject,
		int $limit = 20,
		?DateTimeImmutable $before = null,
		?string $beforePostId = null,
	): array {
		return $this->tags->tagsForSubject(
			$subject,
			min(self::MAX_TAGGED_PAGE, max(1, $limit)),
			$before,
			$beforePostId,
		);
	}

	/**
	 * The posts naming `$subject` that `$viewerId` may read, newest first.
	 *
	 * @return list<Post>
	 */
	public function taggedPosts(
		string $subject,
		?string $viewerId,
		int $limit = 20,
		?DateTimeImmutable $before = null,
		?string $beforePostId = null,
	): array {
		return $this->taggedPage($subject, $viewerId, $limit, $before, $beforePostId)['posts'];
	}

	/**
	 * One page of the "photos of you" read.
	 *
	 * Reads one tag row past the page size to learn whether more exist, then
	 * hands every candidate to {@see PostService::getVisible()}, the same
	 * check every other read uses, so a tag can never widen an audience: a
	 * followers-only post tagged to a stranger stays invisible to them. A
	 * page can be short — the tag cursor, not the post count, says whether
	 * more rows exist — so `last_tag` is the last tag row consumed, visible
	 * post or not, and `has_more` says whether the cursor has a successor.
	 *
	 * @return array{posts: list<Post>, last_tag: ?PhotoTag, has_more: bool}
	 */
	public function taggedPage(
		string $subject,
		?string $viewerId,
		int $limit = 20,
		?DateTimeImmutable $before = null,
		?string $beforePostId = null,
	): array {
		$cap = min(self::MAX_TAGGED_PAGE, max(1, $limit));
		$tags = $this->tags->tagsForSubject($subject, $cap + 1, $before, $beforePostId);
		$hasMore = count($tags) > $cap;
		if ($hasMore) {
			array_pop($tags);
		}

		$lastTag = null;
		$candidatesById = $this->posts->findMany(array_map(
			static fn (PhotoTag $tag): string => $tag->postId,
			$tags,
		));
		$candidates = [];
		foreach ($tags as $tag) {
			$lastTag = $tag;
			$post = $candidatesById[$tag->postId] ?? null;
			if ($post !== null) {
				$candidates[] = $post;
			}
		}
		// Same audience check as every other read, without refetching each
		// hydrated row through getVisible().
		$posts = $this->postService->visiblePosts($candidates, $viewerId);

		return ['posts' => $posts, 'last_tag' => $lastTag, 'has_more' => $hasMore];
	}

	/**
	 * The post, only when it exists, is live and belongs to the author.
	 *
	 * A stranger asking gets the not-found answer, so the write route cannot
	 * be used to probe which post ids exist.
	 *
	 * @throws PostNotFoundException
	 */
	private function authorisedPost(string $postId, string $authorId): Post
	{
		$post = $this->posts->find($postId);
		if ($post === null || $post->deletedAt !== null || $post->authorId !== $authorId) {
			throw new PostNotFoundException($postId);
		}

		return $post;
	}

	/**
	 * @throws ValidationException when the post carries no picture
	 */
	private function assertHasPicture(Post $post): void
	{
		if ($post->attachmentIds === []) {
			throw new ValidationException([
				'accounts' => 'Only a post with a picture can name people.',
			]);
		}

		$attachments = $this->attachments->findMany($post->attachmentIds);
		foreach ($attachments as $attachment) {
			if ($attachment->kind === MediaKind::Image) {
				return;
			}
		}

		throw new ValidationException([
			'accounts' => 'Only a post with a picture can name people.',
		]);
	}

	/**
	 * Normalizes the submitted handles and resolves each to a tag subject.
	 *
	 * The result is keyed by subject so two spellings of the same account
	 * collapse into one tag. Unresolvable handles are skipped.
	 *
	 * @param list<string> $handles
	 *
	 * @return array<string, array{actor_id: string, handle: string, local_id: ?string}>
	 */
	private function resolveHandles(array $handles): array
	{
		$resolved = [];
		$seen = [];

		foreach ($handles as $raw) {
			if (!is_string($raw)) {
				continue;
			}

			$parsed = $this->parseHandle($raw);
			if ($parsed === null) {
				continue;
			}

			[$user, $host] = $parsed;
			if ($host === null || $this->isLocalHost($host)) {
				if ($this->localActors?->has($user) !== true) {
					continue;
				}

				$subject = $user;
				if (isset($seen[$subject])) {
					continue;
				}

				$seen[$subject] = true;
				$resolved[$subject] = [
					'actor_id' => $this->activities->actorId($user),
					'handle' => $user,
					'local_id' => $user,
				];

				continue;
			}

			$handle = $user . '@' . $host;
			try {
				$target = $this->mentions?->resolve($handle);
			} catch (Throwable) {
				$target = null;
			}

			if ($target === null) {
				continue;
			}

			$subject = $target->localId ?? $target->actorId;
			if (isset($seen[$subject])) {
				continue;
			}

			$seen[$subject] = true;
			$resolved[$subject] = [
				'actor_id' => $target->actorId,
				'handle' => $target->handle,
				'local_id' => $target->localId,
			];
		}

		return $resolved;
	}

	/**
	 * @return array{0: string, 1: ?string}|null the user and host parts of a handle
	 */
	private function parseHandle(string $raw): ?array
	{
		$raw = trim($raw);
		if ($raw === '' || mb_strlen($raw) > 320 || preg_match(self::HANDLE_PATTERN, $raw, $matches) !== 1) {
			return null;
		}

		$user = mb_strtolower($matches[1]);
		$host = isset($matches[2]) && $matches[2] !== '' ? strtolower(rtrim($matches[2], '.')) : null;
		if ($host !== null && str_contains($host, '@')) {
			return null;
		}

		return [$user, $host];
	}

	private function isLocalHost(string $host): bool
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
	 * Sends the post again as an Update when `$actorId` turns out to be its
	 * author; a missing or foreign post stays silent.
	 */
	private function resendWhenAuthor(string $postId, string $actorId): void
	{
		$post = $this->posts->find($postId);
		if ($post === null || $post->deletedAt !== null || $post->authorId !== $actorId) {
			return;
		}

		$this->resendTags($post);
	}

	/**
	 * Republishes the post's current tag list to its audience.
	 *
	 * Federation is best-effort like every other outbound write: the tags
	 * are already stored, so a failed resend loses the remote notification,
	 * not the tag.
	 */
	private function resendTags(Post $post): void
	{
		try {
			$this->postService->resendUpdate(
				$post,
				$this->mentionTargetsFor($this->tags->tagsForPost($post->id)),
			);
		} catch (Throwable $e) {
			$this->logger?->warning('Photo tag update resend failed', [
				'post_id' => $post->id,
				'error' => $e->getMessage(),
			]);
		}
	}

	/**
	 * Mention targets for the post's stored tags, for an Update resend.
	 *
	 * Remote inboxes are resolved best-effort: a tag whose actor document
	 * cannot be fetched still federates to the followers through the
	 * audience, just not as a direct delivery. Local tags carry their local
	 * id so they join the mention set without an inbox.
	 *
	 * @param list<PhotoTag> $tags
	 *
	 * @return list<MentionTarget>
	 */
	private function mentionTargetsFor(array $tags): array
	{
		$targets = [];
		foreach ($tags as $tag) {
			$inboxUrl = null;
			if ($tag->localId === null && $this->mentions !== null) {
				try {
					$inboxUrl = $this->mentions->resolve($tag->handle)?->inboxUrl;
				} catch (Throwable) {
					$inboxUrl = null;
				}
			}

			$targets[] = new MentionTarget(
				handle: $tag->handle,
				actorId: $tag->actorId,
				inboxUrl: $inboxUrl,
				localId: $tag->localId,
			);
		}

		return $targets;
	}

	/**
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
}
