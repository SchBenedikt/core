<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Emoji;

use function array_values;
use function usort;

/**
 * Process-local catalog for tests, demos and hosts without SQL storage.
 *
 * `put`/`remove` exist so fixtures and a host's admin adapter can populate it;
 * they are deliberately not part of {@see EmojiCatalog}, which the core only
 * reads through.
 */
final class InMemoryEmojiCatalog implements EmojiCatalog
{
	/** @var array<string, CustomEmoji> */
	private array $emojis = [];

	public function put(CustomEmoji $emoji): void
	{
		$this->emojis[$emoji->shortcode] = $emoji;
	}

	public function remove(string $shortcode): void
	{
		unset($this->emojis[$shortcode]);
	}

	public function all(): array
	{
		$emojis = array_values($this->emojis);
		usort($emojis, static fn (CustomEmoji $a, CustomEmoji $b): int => $a->shortcode <=> $b->shortcode);

		return $emojis;
	}

	public function find(string $shortcode): ?CustomEmoji
	{
		$shortcode = trim($shortcode);
		if (!CustomEmoji::matchesContentToken($shortcode)) {
			return null;
		}

		return $this->emojis[$shortcode] ?? null;
	}
}
