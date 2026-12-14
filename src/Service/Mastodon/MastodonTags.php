<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Search\TrendRepository;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagRepository;
use AlohaSocial\Core\Service\FeaturedTagLimitException;
use AlohaSocial\Core\Service\FeaturedTagService;

/**
 * Tag endpoints of the Mastodon compatibility API: trending tags and
 * featured tags. Extracted verbatim from MastodonService; the
 * enablement gate, local-account guard, clock and base URL resolve
 * through MastodonSupport.
 */

final class MastodonTags
{
	public function __construct(
		private readonly MastodonSupport $support,
		private readonly ?FeaturedTagService $featuredTags,
		private readonly ?FollowedHashtagRepository $followedHashtags,
		private readonly ?TrendRepository $trends,
	) {
	}

	/**
	 * `GET /trends/tags` — top hashtags over the last seven days with their
	 * per-day uses and distinct-author counts.
	 *
	 * @return list<array{name: string, url: string, history: list<array{day: string, accounts: int, uses: int}>}>
	 */
	public function trendsTags(int $limit): array
	{
		if ($this->trends === null) {
			return [];
		}

		$tags = [];
		foreach ($this->trends->daily($this->support->now()->modify('-7 days'), $limit) as $trend) {
			$tags[] = [
				'name' => $trend['hashtag'],
				'url' => $this->support->baseUrl() . '/tags/' . rawurlencode($trend['hashtag']),
				'history' => $trend['days'],
			];
		}

		return $tags;
	}

	/**
	 * `GET /featured_tags` — the signed-in account's pinned hashtags, in
	 * profile order, with read-time post counts over its public and unlisted
	 * posts.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function featuredTags(string $userId): array
	{
		$this->support->requireEnabled();
		$featuredTags = $this->requireFeaturedTags();
		$this->support->requireLocalAccount($userId);

		return $this->featuredTagEntities($userId, $featuredTags->tagNames($userId), $userId);
	}

	/**
	 * `POST /featured_tags` — pin a hashtag to the signed-in account's
	 * profile. Featuring an already featured tag answers the existing
	 * entity; one past the limit is a validation error.
	 *
	 * @return array<string, mixed>
	 */
	public function featureTag(string $userId, string $name): array
	{
		$this->support->requireEnabled();
		$featuredTags = $this->requireFeaturedTags();
		$this->support->requireLocalAccount($userId);

		try {
			[$tag] = $featuredTags->feature($userId, $name);
		} catch (\AlohaSocial\Core\Service\InvalidHashtagException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		} catch (FeaturedTagLimitException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->featuredTagEntities($userId, [$tag->tag], $userId)[0];
	}

	/**
	 * `DELETE /featured_tags/{id}` — unpin a hashtag. `{id}` is the tag name,
	 * with or without its `#`; a tag that is absent and a tag that belongs
	 * to somebody else are the same 404 because every write is owner-scoped.
	 */
	public function unfeatureTag(string $userId, string $id): void
	{
		$this->support->requireEnabled();
		$featuredTags = $this->requireFeaturedTags();
		$this->support->requireLocalAccount($userId);

		try {
			$removed = $featuredTags->unfeature($userId, $id);
		} catch (\AlohaSocial\Core\Service\InvalidHashtagException) {
			$removed = false;
		}

		if (!$removed) {
			throw new MastodonRequestException(404, 'not_found', 'Featured tag not found.');
		}
	}

	/**
	 * `GET /featured_tags/suggestions` — hashtags the signed-in account
	 * posts with most that it has not featured.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function featuredTagSuggestions(string $userId): array
	{
		$this->support->requireEnabled();
		$featuredTags = $this->requireFeaturedTags();
		$this->support->requireLocalAccount($userId);

		return $this->featuredTagEntities(
			$userId,
			$featuredTags->suggestions($userId),
			$userId,
		);
	}

	/**
	 * `GET /accounts/{id}/featured_tags` — somebody's featured tags. Public,
	 * as the profile they are drawn on is; the counts come from public and
	 * unlisted posts only.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function accountFeaturedTags(string $accountId, ?string $viewerId): array
	{
		$this->support->requireEnabled();
		$featuredTags = $this->requireFeaturedTags();
		$this->support->requireLocalAccount($accountId);

		return $this->featuredTagEntities($accountId, $featuredTags->tagNames($accountId), $viewerId);
	}

	/**
	 * Mastodon `Tag` entities for featured hashtags, with the read-time
	 * `statuses_count`/`last_status_at` the profile surface reports.
	 *
	 * @param list<string> $tags normalized tags
	 *
	 * @return list<array<string, mixed>>
	 */
	private function featuredTagEntities(string $accountId, array $tags, ?string $viewerId): array
	{
		if ($tags === []) {
			return [];
		}

		$stats = $this->featuredTags?->stats($accountId, $tags) ?? [];
		$following = $viewerId === null || $this->followedHashtags === null
			? []
			: array_fill_keys($this->followedHashtags->tags($viewerId), true);

		$entities = [];
		foreach ($tags as $tag) {
			$stat = $stats[$tag] ?? null;
			$entities[] = [
				'name' => $tag,
				'url' => $this->support->baseUrl() . '/tags/' . rawurlencode($tag),
				'history' => [],
				'following' => isset($following[$tag]),
				'statuses_count' => $stat['uses'] ?? 0,
				'last_status_at' => ($stat['last'] ?? null)?->format('Y-m-d\\TH:i:s.000\\Z'),
			];
		}

		return $entities;
	}

	private function requireFeaturedTags(): FeaturedTagService
	{
		if ($this->featuredTags === null) {
			throw new MastodonRequestException(
				503,
				'featured_tags_not_configured',
				'Featured tag storage is not configured.',
			);
		}

		return $this->featuredTags;
	}

}
