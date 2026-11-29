<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Recommendation;

use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidate;
use AlohaSocial\Core\Domain\Recommendation\RecommendationItem;
use AlohaSocial\Core\Domain\Recommendation\RecommendationReason;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function sort;

/**
 * Deterministic multi-dimensional diversification of a ranked page.
 *
 * The ranker orders by score; this pass re-seats items so one author, one
 * remote domain, one candidate kind (local store vs federated cache) or one
 * hashtag cannot fill a window of the feed. Author rules are unchanged from
 * the original pass: at most {@see MAX_PER_AUTHOR} items per author and no
 * run of more than {@see MAX_AUTHOR_RUN} consecutive items by the same
 * author. The other dimensions are sliding-window caps over the last
 * {@see WINDOW} served items.
 *
 * Every item the rules held back at least once carries a `diversity:<dim>`
 * reason, so a client can explain why an item sits where it does; an item
 * served only after every remaining candidate was blocked keeps its rank
 * order position (fail-open within the page, never a dropped item).
 */
final class RecommendationDiversifier
{
	private const WINDOW = 8;

	private const MAX_PER_AUTHOR = 3;

	private const MAX_AUTHOR_RUN = 2;

	private const MAX_PER_DOMAIN = 3;

	private const MAX_PER_PROTOCOL = 5;

	private const MAX_PER_TOPIC = 2;

	/**
	 * @param list<RecommendationItem> $items ranked items in score order
	 *
	 * @return list<RecommendationItem>
	 */
	public function diversify(array $items): array
	{
		$groups = [];
		foreach ($items as $item) {
			$groups[$item->candidate->authorId][] = $item;
		}

		$primary = [];
		$deferred = [];
		$heldBack = [];
		$served = array_fill_keys(array_keys($groups), 0);
		$position = array_fill_keys(array_keys($groups), 0);
		$lastAuthor = null;
		$run = 0;

		while ($groups !== []) {
			$chosen = null;
			foreach (array_keys($groups) as $author) {
				if ($served[$author] >= self::MAX_PER_AUTHOR) {
					while (isset($groups[$author][$position[$author]])) {
						$item = $groups[$author][$position[$author]];
						$heldBack[$item->candidate->id]['author'] = true;
						$deferred[] = $item;
						++$position[$author];
					}
					unset($groups[$author]);
					continue;
				}

				if (!isset($groups[$author][$position[$author]])) {
					unset($groups[$author]);
					continue;
				}

				$item = $groups[$author][$position[$author]];
				if ($author === $lastAuthor && $run >= self::MAX_AUTHOR_RUN) {
					$heldBack[$item->candidate->id]['author'] = true;
					continue;
				}

				$violations = $this->windowViolations($item, $primary);
				foreach ($violations as $dimension) {
					$heldBack[$item->candidate->id][$dimension] = true;
				}
				if ($violations !== []) {
					continue;
				}

				$chosen = $author;
				break;
			}

			if ($chosen === null) {
				// Every remaining item is blocked by at least one diversity
				// rule: the pool is underfilled for the caps, so the highest
				// ranked remainder is served and the violated dimensions are
				// still recorded for the explanation.
				foreach (array_keys($groups) as $author) {
					if ($served[$author] >= self::MAX_PER_AUTHOR || !isset($groups[$author][$position[$author]])) {
						continue;
					}

					$item = $groups[$author][$position[$author]];
					if ($author === $lastAuthor && $run >= self::MAX_AUTHOR_RUN) {
						$heldBack[$item->candidate->id]['author'] = true;
					}
					foreach ($this->windowViolations($item, $primary) as $dimension) {
						$heldBack[$item->candidate->id][$dimension] = true;
					}

					$chosen = $author;
					break;
				}
			}

			if ($chosen === null) {
				break;
			}

			$item = $groups[$chosen][$position[$chosen]];
			$primary[] = $this->annotate($item, $heldBack);
			++$position[$chosen];
			++$served[$chosen];
			if ($chosen === $lastAuthor) {
				++$run;
			} else {
				$lastAuthor = $chosen;
				$run = 1;
			}
		}

		// Rows beyond the per-author cap remain available for a later page or
		// an underfilled page, after every author has had a fair turn.
		foreach ($groups as $author => $remaining) {
			while (isset($remaining[$position[$author]])) {
				$item = $remaining[$position[$author]];
				$heldBack[$item->candidate->id]['author'] = true;
				$deferred[] = $item;
				++$position[$author];
			}
		}

		return array_merge(
			$primary,
			array_map(fn (RecommendationItem $item): RecommendationItem => $this->annotate($item, $heldBack), $deferred),
		);
	}

	/**
	 * @param array<string, array<string, true>> $heldBack candidate id => dimension => true
	 */
	private function annotate(RecommendationItem $item, array $heldBack): RecommendationItem
	{
		$dimensions = $heldBack[$item->candidate->id] ?? [];
		if ($dimensions === []) {
			return $item;
		}

		$dimensions = array_keys($dimensions);
		sort($dimensions);
		$reasons = $item->reasons;
		foreach ($dimensions as $dimension) {
			$reasons[] = RecommendationReason::diversity($dimension);
		}

		return $item->withScore($item->score, array_values(array_unique($reasons)));
	}

	/**
	 * The diversity dimensions an item would violate against the tail of the
	 * already-served page, in a stable check order.
	 *
	 * @param list<RecommendationItem> $served
	 *
	 * @return list<string>
	 */
	private function windowViolations(RecommendationItem $item, array $served): array
	{
		$domains = [];
		$protocols = [];
		$topics = [];
		foreach (array_slice($served, -self::WINDOW) as $servedItem) {
			$keys = $this->keysOf($servedItem->candidate);
			$domains[$keys['domain']] = ($domains[$keys['domain']] ?? 0) + 1;
			$protocols[$keys['protocol']] = ($protocols[$keys['protocol']] ?? 0) + 1;
			foreach ($keys['topics'] as $topic) {
				$topics[$topic] = ($topics[$topic] ?? 0) + 1;
			}
		}

		$keys = $this->keysOf($item->candidate);
		$violations = [];
		if (($domains[$keys['domain']] ?? 0) >= self::MAX_PER_DOMAIN) {
			$violations[] = 'domain';
		}
		if (($protocols[$keys['protocol']] ?? 0) >= self::MAX_PER_PROTOCOL) {
			$violations[] = 'protocol';
		}
		foreach ($keys['topics'] as $topic) {
			if (($topics[$topic] ?? 0) >= self::MAX_PER_TOPIC) {
				$violations[] = 'topic';
				break;
			}
		}

		return $violations;
	}

	/**
	 * @return array{domain: string, protocol: string, topics: list<string>}
	 */
	private function keysOf(RecommendationCandidate $candidate): array
	{
		return [
			// Local actor ids carry no host; each becomes its own domain key so
			// the domain cap only ever binds federated authors sharing a host.
			'domain' => StoredModerationPolicy::domainOf($candidate->authorId) ?? 'author:' . $candidate->authorId,
			'protocol' => $candidate->kind->value,
			'topics' => $candidate->hashtags(),
		];
	}
}
