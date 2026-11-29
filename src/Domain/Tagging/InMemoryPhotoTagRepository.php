<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Tagging;

use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

use function array_keys;
use function array_slice;
use function str_starts_with;
use function usort;

/**
 * Photo tags in memory, for tests and the demo.
 */
final class InMemoryPhotoTagRepository implements PhotoTagRepository
{
	/**
	 * @var array<string, PhotoTag> keyed by post id and subject
	 */
	private array $tags = [];

	public function replaceForPost(string $postId, array $tags): void
	{
		foreach ($tags as $tag) {
			if ($tag->postId !== $postId) {
				throw new DatabaseException('A photo tag belongs to a different post.');
			}
		}

		foreach (array_keys($this->tags) as $key) {
			if (str_starts_with($key, $postId . "\0")) {
				unset($this->tags[$key]);
			}
		}

		foreach ($tags as $tag) {
			$this->tags[$this->key($tag->postId, $tag->subject)] = $tag;
		}
	}

	public function tagsForPost(string $postId): array
	{
		$tags = [];
		foreach ($this->tags as $tag) {
			if ($tag->postId === $postId) {
				$tags[] = $tag;
			}
		}

		usort(
			$tags,
			static fn (PhotoTag $a, PhotoTag $b): int => Time::format($a->createdAt) <=> Time::format($b->createdAt)
				?: $a->subject <=> $b->subject,
		);

		return $tags;
	}

	public function remove(string $postId, string $subject): bool
	{
		$key = $this->key($postId, $subject);
		if (!isset($this->tags[$key])) {
			return false;
		}

		unset($this->tags[$key]);

		return true;
	}

	public function tagsForSubject(
		string $subject,
		int $limit,
		?DateTimeImmutable $before = null,
		?string $beforePostId = null,
	): array {
		$tags = [];
		foreach ($this->tags as $tag) {
			if ($tag->subject !== $subject) {
				continue;
			}

			if ($before !== null && $beforePostId !== null) {
				$created = Time::format($tag->createdAt);
				$cursor = Time::format($before);
				if ($created > $cursor || ($created === $cursor && $tag->postId >= $beforePostId)) {
					continue;
				}
			}

			$tags[] = $tag;
		}

		usort(
			$tags,
			static fn (PhotoTag $a, PhotoTag $b): int => Time::format($b->createdAt) <=> Time::format($a->createdAt)
				?: $b->postId <=> $a->postId,
		);

		return array_slice($tags, 0, max(1, $limit));
	}

	private function key(string $postId, string $subject): string
	{
		return $postId . "\0" . $subject;
	}
}
