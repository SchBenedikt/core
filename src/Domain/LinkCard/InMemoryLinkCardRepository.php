<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\LinkCard;

use function array_keys;
use function array_values;
use function is_string;
use function sort;
use function str_starts_with;

final class InMemoryLinkCardRepository implements LinkCardRepository
{
	/**
	 * @var array<string, LinkCard> keyed by post id, revision and url
	 */
	private array $cards = [];

	public function put(LinkCard $card): void
	{
		$this->cards[$this->key($card->postId, $card->revision, $card->url)] = $card;
	}

	public function forPosts(array $postIds): array
	{
		$wanted = [];
		foreach ($postIds as $postId) {
			if (is_string($postId) && $postId !== '') {
				$wanted[$postId] = true;
			}
		}

		$latest = [];
		foreach ($this->cards as $card) {
			if (!isset($wanted[$card->postId])) {
				continue;
			}

			$current = $latest[$card->postId] ?? null;
			if ($current === null || $card->revision > $current->revision) {
				$latest[$card->postId] = $card;
			}
		}

		return $latest;
	}

	public function removeForPost(string $postId): void
	{
		foreach (array_keys($this->cards) as $key) {
			if (str_starts_with($key, $postId . "\0")) {
				unset($this->cards[$key]);
			}
		}
	}

	public function referencedImageIds(array $attachmentIds): array
	{
		$wanted = [];
		foreach ($attachmentIds as $attachmentId) {
			if (is_string($attachmentId) && $attachmentId !== '') {
				$wanted[$attachmentId] = true;
			}
		}

		$referenced = [];
		foreach ($this->cards as $card) {
			if ($card->imageAttachmentId !== null && isset($wanted[$card->imageAttachmentId])) {
				$referenced[$card->imageAttachmentId] = true;
			}
		}

		$ids = array_values(array_keys($referenced));
		sort($ids);

		return $ids;
	}

	private function key(string $postId, int $revision, string $url): string
	{
		return $postId . "\0" . $revision . "\0" . $url;
	}
}
