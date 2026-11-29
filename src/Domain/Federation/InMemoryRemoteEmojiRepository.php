<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\DatabaseException;

use function array_values;
use function count;
use function usort;

/**
 * Process-local remote emoji tag store mirroring the SQL adapter.
 */
final class InMemoryRemoteEmojiRepository implements RemoteEmojiRepository
{
	/** @var array<string, array<string, RemoteEmojiTag>> activity id => name => tag */
	private array $tags = [];

	public function replaceForActivity(string $activityId, array $tags): void
	{
		if (count($tags) > self::MAX_TAGS_PER_ACTIVITY) {
			throw new DatabaseException('Too many emoji tags for one remote post.');
		}

		$this->tags[$activityId] = [];
		foreach ($tags as $tag) {
			$this->tags[$activityId][$tag->name] = $tag;
		}
	}

	public function forActivity(string $activityId): array
	{
		return $this->forActivities([$activityId])[$activityId] ?? [];
	}

	public function forActivities(array $activityIds): array
	{
		$result = [];
		foreach ($activityIds as $activityId) {
			$tags = $this->tags[$activityId] ?? [];
			if ($tags === []) {
				continue;
			}

			$ordered = array_values($tags);
			usort($ordered, static fn (RemoteEmojiTag $a, RemoteEmojiTag $b): int => $a->position <=> $b->position);
			$result[$activityId] = $ordered;
		}

		return $result;
	}

	public function referencedAttachmentIds(array $attachmentIds): array
	{
		$wanted = [];
		foreach ($attachmentIds as $attachmentId) {
			$wanted[$attachmentId] = true;
		}

		$referenced = [];
		foreach ($this->tags as $tags) {
			foreach ($tags as $tag) {
				if ($tag->attachmentId !== null && isset($wanted[$tag->attachmentId])) {
					$referenced[$tag->attachmentId] = true;
				}
			}
		}

		return array_values(array_keys($referenced));
	}
}
