<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Account\FeaturedTag;
use AlohaSocial\Core\Domain\Account\FeaturedTagRepository;
use AlohaSocial\Core\Domain\Post\Hashtags;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Support\Time;

use function array_fill_keys;
use function count;
use function is_string;
use function trim;

/**
 * Featuring, unfeaturing, listing and suggesting public profile hashtags.
 *
 * Tags use the same normalization as post content, so `#DevOps`, `devops`
 * and `#devops` resolve to one row. Featuring is idempotent and the list is
 * capped at {@see FeaturedTag::MAX_PER_ACCOUNT}; the cap keeps the profile
 * projection a single bounded read. Suggestions are derived from the
 * account's own public and unlisted posts through the post repository, so a
 * suggestion can never name a tag the account has not actually used.
 */
final class FeaturedTagService
{
	public const DEFAULT_SUGGESTION_LIMIT = 10;

	/**
	 * The suggestion scan reads at most this many hashtag rows. The featured
	 * filter can hide at most {@see FeaturedTag::MAX_PER_ACCOUNT} of them,
	 * so the scan always leaves room for a full suggestion page.
	 */
	private const SUGGESTION_SCAN_LIMIT = 100;

	public function __construct(
		private readonly FeaturedTagRepository $tags,
		private readonly PostRepository $posts,
		private readonly Clock $clock,
	) {
	}

	/**
	 * @return array{0: FeaturedTag, 1: bool} the tag and whether it is new
	 *
	 * @throws FeaturedTagLimitException
	 * @throws InvalidHashtagException
	 */
	public function feature(string $userId, mixed $name): array
	{
		$userId = $this->account($userId);
		$tag = $this->tag($name);

		$existing = $this->tags->find($userId, $tag);
		if ($existing !== null) {
			return [$existing, false];
		}

		if ($this->tags->count($userId) >= FeaturedTag::MAX_PER_ACCOUNT) {
			throw new FeaturedTagLimitException(FeaturedTag::MAX_PER_ACCOUNT);
		}

		$featuredAt = Time::toSecondPrecision($this->clock->now());
		$this->tags->feature($userId, $tag, $featuredAt);

		return [
			$this->tags->find($userId, $tag) ?? new FeaturedTag($userId, $tag, $featuredAt),
			true,
		];
	}

	/**
	 * @return bool whether a featured row was removed
	 *
	 * @throws InvalidHashtagException
	 */
	public function unfeature(string $userId, mixed $name): bool
	{
		$userId = $this->account($userId);
		$tag = $this->tag($name);

		return $this->tags->unfeature($userId, $tag);
	}

	/**
	 * The account's featured tags in profile order.
	 *
	 * @return list<FeaturedTag>
	 */
	public function tags(string $userId): array
	{
		return $this->tags->list($this->account($userId));
	}

	/**
	 * The account's featured tags as normalized tag names, in profile
	 * order.
	 *
	 * @return list<string>
	 */
	public function tagNames(string $userId): array
	{
		return $this->tags->tags($this->account($userId));
	}

	/**
	 * Hashtags the account posts with most that it has not featured, most
	 * used first.
	 *
	 * @return list<string> normalized tags
	 */
	public function suggestions(string $userId, int $limit = self::DEFAULT_SUGGESTION_LIMIT): array
	{
		$userId = $this->account($userId);
		$featured = array_fill_keys($this->tags->tags($userId), true);

		$suggestions = [];
		foreach ($this->posts->authorHashtagCounts($userId, self::SUGGESTION_SCAN_LIMIT) as $tag => $uses) {
			if (isset($featured[$tag])) {
				continue;
			}

			$suggestions[] = $tag;
			if (count($suggestions) >= $limit) {
				break;
			}
		}

		return $suggestions;
	}

	/**
	 * Post counts and newest-post times for the account's featured tags,
	 * keyed by normalized tag. Only tags with at least one counted post
	 * appear, matching the read-time count contract.
	 *
	 * @param list<string> $hashtags normalized tags
	 *
	 * @return array<string, array{uses: int, last: ?\DateTimeImmutable}>
	 */
	public function stats(string $userId, array $hashtags): array
	{
		if ($hashtags === []) {
			return [];
		}

		return $this->posts->authorHashtagStats($this->account($userId), $hashtags);
	}

	private function account(string $userId): string
	{
		return trim($userId);
	}

	/**
	 * @return string the normalized tag
	 *
	 * @throws InvalidHashtagException
	 */
	private function tag(mixed $name): string
	{
		$tag = is_string($name) ? Hashtags::normalize($name) : null;
		if ($tag === null) {
			throw new InvalidHashtagException(is_string($name) ? $name : '');
		}

		return $tag;
	}
}
