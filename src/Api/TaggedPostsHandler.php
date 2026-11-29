<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\MentionResolver;
use AlohaSocial\Core\Domain\Federation\MentionTarget;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Tagging\PhotoTag;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\PhotoTagService;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use Throwable;

use function array_map;
use function base64_decode;
use function base64_encode;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function rtrim;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function strtr;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * `GET /api/v1/accounts/{id}/tagged?limit=&before=`
 *
 * "Photos of you": the posts naming one account, newest first. `{id}` may be
 * a local account id, a `user@host` handle, or a percent-encoded remote
 * actor URL; an account this instance cannot place gets the same 404 an
 * unknown account gets anywhere else.
 *
 * Which of the posts the viewer may read is not decided here: the ids come
 * out of the tag table and each post is then read the way any other post is
 * read for this reader, so one they may not see is simply absent rather than
 * filtered by a second rule. A page can therefore be short without being the
 * last; `next_before` is null once a page read fewer tag rows than it asked
 * for, and its cursor marks the last tag row read — not the last post
 * returned.
 */
final class TaggedPostsHandler implements Handler
{
	public function __construct(
		private readonly PhotoTagService $tags,
		private readonly ?MediaService $media = null,
		private readonly ?LocalActorDirectory $localActors = null,
		private readonly ?MentionResolver $mentions = null,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$subject = $this->subject((string) $request->attribute('id', ''));
		if ($subject === null) {
			throw HttpException::notFound('Account not found.');
		}

		$limit = $request->queryInt('limit', 20, 1, PhotoTagService::MAX_TAGGED_PAGE);
		[$before, $beforePostId] = $this->cursor($request->queryParam('before'));

		$page = $this->tags->taggedPage($subject, $userId, $limit, $before, $beforePostId);
		$presented = $this->media === null
			? array_map(static fn (Post $post): array => $post->toArray(), $page['posts'])
			: $this->media->presentPosts($page['posts']);

		$last = $page['last_tag'];

		return Response::json([
			'posts' => $presented,
			'next_before' => $page['has_more'] && $last instanceof PhotoTag
				? $this->encodeCursor($last->createdAt, $last->postId)
				: null,
		]);
	}

	/**
	 * The tag-table key for the account `{id}` names, or null when the
	 * instance cannot place it.
	 *
	 * A local account's subject is its user id, a remote actor's is its
	 * canonical actor URL — the same keys {@see PhotoTagService} writes.
	 */
	private function subject(string $id): ?string
	{
		$id = trim($id);
		if ($id === '') {
			return null;
		}

		$lower = strtolower($id);
		if (str_starts_with($lower, 'https://') || str_starts_with($lower, 'http://')) {
			return $id;
		}

		$handle = ltrim($id, '@');
		if (!str_contains($handle, '@') && $this->localActors?->has($handle) === true) {
			return $handle;
		}

		return $this->resolveHandle($handle);
	}

	private function resolveHandle(string $handle): ?string
	{
		if ($handle === '' || $this->mentions === null) {
			return null;
		}

		try {
			$target = $this->mentions->resolve($handle);
		} catch (Throwable) {
			$target = null;
		}

		return $target instanceof MentionTarget
			? ($target->localId ?? $target->actorId)
			: null;
	}

	/**
	 * @return array{0: ?DateTimeImmutable, 1: ?string}
	 */
	private function cursor(?string $before): array
	{
		if ($before === null || trim($before) === '') {
			return [null, null];
		}

		$before = trim($before);
		if (!str_starts_with($before, 'v1.')) {
			throw HttpException::badRequest('invalid_cursor', 'The before cursor is malformed.');
		}

		$encoded = substr($before, 3);
		$decoded = base64_decode(strtr($encoded, '-_', '+/') . str_repeat('=', (4 - strlen($encoded) % 4) % 4), true);
		if ($decoded === false || strlen($decoded) > 1024) {
			throw HttpException::badRequest('invalid_cursor', 'The before cursor is malformed.');
		}

		try {
			$value = json_decode($decoded, true, 8, JSON_THROW_ON_ERROR);
			if (!is_array($value) || !is_string($value['tagged_at'] ?? null)
				|| !is_string($value['post_id'] ?? null) || $value['post_id'] === '' || strlen($value['post_id']) > 255) {
				throw new InvalidArgumentException('Malformed cursor fields.');
			}

			return [Time::parse($value['tagged_at']), $value['post_id']];
		} catch (JsonException|InvalidArgumentException) {
			throw HttpException::badRequest('invalid_cursor', 'The before cursor is malformed.');
		}
	}

	private function encodeCursor(DateTimeImmutable $taggedAt, string $postId): string
	{
		$json = json_encode(
			['tagged_at' => Time::format($taggedAt), 'post_id' => $postId],
			JSON_THROW_ON_ERROR,
		);

		return 'v1.' . rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
	}
}
