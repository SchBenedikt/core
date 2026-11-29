<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Gif;

use function array_values;
use function usort;

/**
 * Process-local catalog for tests, demos and hosts without SQL storage.
 *
 * `put`/`remove` exist so fixtures and a host's admin adapter can populate
 * it; they are deliberately not part of {@see GifCatalog}, which the core
 * only reads through.
 */
final class InMemoryGifCatalog implements GifCatalog
{
	/** @var array<string, Gif> */
	private array $gifs = [];

	public function put(Gif $gif): void
	{
		$this->gifs[$gif->slug] = $gif;
	}

	public function remove(string $slug): void
	{
		unset($this->gifs[trim($slug)]);
	}

	public function all(): array
	{
		$gifs = array_values($this->gifs);
		usort(
			$gifs,
			static fn (Gif $a, Gif $b): int => $b->createdAt <=> $a->createdAt
				?: ($a->slug <=> $b->slug),
		);

		return $gifs;
	}

	public function find(string $slug): ?Gif
	{
		$slug = trim($slug);
		if (!Gif::isValidSlug($slug)) {
			return null;
		}

		return $this->gifs[$slug] ?? null;
	}
}
