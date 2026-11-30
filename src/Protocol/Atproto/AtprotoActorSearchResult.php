<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelVerdict;

use function is_array;
use function is_int;
use function is_string;

/**
 * One actor from an AppView actor search.
 *
 * The AppView returns a profile view (sometimes the detailed variant with
 * follower/following/post counters). The core keeps those fields and
 * nothing else: rendering and identity mapping stay with the host, which
 * owns the local account and the UI.
 */
final readonly class AtprotoActorSearchResult
{
	/**
	 * @param list<AtprotoLabel> $labels labels the AppView attached to the profile
	 */
	public function __construct(
		public string $did,
		public string $handle,
		public ?string $displayName,
		public ?string $description,
		public ?string $avatar,
		public ?string $indexedAt,
		public ?int $followersCount,
		public ?int $followsCount,
		public ?int $postsCount,
		public array $labels = [],
		public ?AtprotoLabelVerdict $labelVerdict = null,
	) {
	}

	/**
	 * Reads one `actors[]` entry; an unusable entry is skipped, not guessed.
	 *
	 * @param array<string, mixed> $view
	 */
	public static function fromView(array $view): ?self
	{
		$did = $view['did'] ?? null;
		$handle = $view['handle'] ?? null;
		if (!is_string($did) || !is_string($handle) || $did === '' || $handle === '') {
			return null;
		}

		$displayName = $view['displayName'] ?? null;
		$description = $view['description'] ?? null;
		$avatar = $view['avatar'] ?? null;
		$indexedAt = $view['indexedAt'] ?? null;
		$labels = $view['labels'] ?? null;

		return new self(
			$did,
			$handle,
			is_string($displayName) ? $displayName : null,
			is_string($description) ? $description : null,
			is_string($avatar) ? $avatar : null,
			is_string($indexedAt) ? $indexedAt : null,
			self::count($view, 'followersCount'),
			self::count($view, 'followsCount'),
			self::count($view, 'postsCount'),
			self::labels($labels),
		);
	}

	/**
	 * Returns a copy carrying the viewer's resolved label decision. Used by
	 * the search service after the host moderation filter; the AppView
	 * payload itself is never rewritten.
	 */
	public function withLabelVerdict(AtprotoLabelVerdict $verdict): self
	{
		return new self(
			did: $this->did,
			handle: $this->handle,
			displayName: $this->displayName,
			description: $this->description,
			avatar: $this->avatar,
			indexedAt: $this->indexedAt,
			followersCount: $this->followersCount,
			followsCount: $this->followsCount,
			postsCount: $this->postsCount,
			labels: $this->labels,
			labelVerdict: $verdict,
		);
	}

	/**
	 * @return list<AtprotoLabel>
	 */
	private static function labels(mixed $labels): array
	{
		if (!is_array($labels)) {
			return [];
		}

		$result = [];
		foreach ($labels as $label) {
			$parsed = AtprotoLabel::fromArray($label);
			if ($parsed !== null) {
				$result[] = $parsed;
			}
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $view
	 */
	private static function count(array $view, string $key): ?int
	{
		$value = $view[$key] ?? null;

		return is_int($value) && $value >= 0 ? $value : null;
	}
}
