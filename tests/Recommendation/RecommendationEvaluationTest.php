<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Recommendation;

use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Moderation\AllowsAllModeration;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Recommendation\InMemoryRecommendationCandidateSource;
use AlohaSocial\Core\Domain\Recommendation\InMemoryRecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\InMemoryRecommendationSnapshotCache;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidate;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidateKind;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidateSource;
use AlohaSocial\Core\Domain\Recommendation\RecommendationItem;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\Recommendation\DefaultRecommendationRanker;
use AlohaSocial\Core\Service\Recommendation\RecommendationService;
use AlohaSocial\Core\Service\Recommendation\StoredRecommendationEligibility;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_slice;
use function count;
use function in_array;
use function max;

/**
 * Offline evaluation of the `for-you` ranking pipeline against a fixed
 * public-only corpus (`tests/Fixtures/recommendations/corpus.php`).
 *
 * Metrics asserted here:
 *
 * - relevance@10: the share of the first ten served items that carry at
 *   least one of the viewer's declared interest hashtags;
 * - language coverage: every served item shares a verified language with
 *   the viewer's preference (the hard filter makes this 1.0);
 * - diversity: distinct authors, domains, protocols and topics per served
 *   item, plus the served order pinned as the reference ranking fixture;
 * - resource budget: one bounded candidate read of at most
 *   {@see RecommendationService::MAX_CANDIDATES} rows and at most
 *   {@see RecommendationService::MAX_LIMIT} items per page, with no network
 *   or per-reader model work. The budget is structural, not wall-clock, so
 *   the check is stable on slow CI runners.
 */
final class RecommendationEvaluationTest extends TestCase
{
	public function testFixtureCorpusMeetsRelevanceDiversityCoverageAndBudget(): void
	{
		$fixture = self::corpus();
		$now = Time::parse($fixture['now']);
		$clock = new FrozenClock($now);
		$candidates = self::candidates($fixture, $now);

		$source = new CountingCandidateSource($candidates);
		$service = self::service($clock, $source);

		$service->updatePreferences($fixture['viewer'], [
			'interests' => $fixture['interests'],
			'languages' => $fixture['languages'],
		]);

		$page = $service->feed($fixture['viewer'], 20);
		$items = $page->items;

		self::assertNotSame([], $items, 'An instance with eligible public content must not get an empty feed.');

		// Resource budget: exactly one bounded read, never above the cap.
		self::assertSame(1, $source->calls);
		self::assertLessThanOrEqual(RecommendationService::MAX_CANDIDATES, $source->requestedLimit);
		self::assertLessThanOrEqual(count($candidates), $source->returned);
		self::assertLessThanOrEqual(RecommendationService::MAX_LIMIT, count($items));

		// Relevance@10 against the declared interests.
		$top = array_slice($items, 0, 10);
		$relevant = 0;
		foreach ($top as $item) {
			foreach ($item->candidate->hashtags() as $tag) {
				if (in_array($tag, $fixture['interests'], true)) {
					++$relevant;
					break;
				}
			}
		}
		self::assertGreaterThanOrEqual(0.5, $relevant / count($top), 'relevance@10 below the evaluation floor');

		// Language coverage: the hard filter must hold on every served item.
		foreach ($items as $item) {
			self::assertTrue($item->candidate->sharesLanguage($fixture['languages']), $item->candidate->id . ' escaped the language filter');
		}

		// Diversity metrics over the whole served page.
		$authors = [];
		$domains = [];
		$protocols = [];
		foreach ($items as $item) {
			$authors[$item->candidate->authorId] = true;
			$domains[StoredModerationPolicy::domainOf($item->candidate->authorId) ?? 'local:' . $item->candidate->authorId] = true;
			$protocols[$item->candidate->kind->value] = true;
		}
		$total = count($items);
		self::assertGreaterThanOrEqual(0.6, count($authors) / $total, 'author diversity below the evaluation floor');
		self::assertGreaterThanOrEqual(0.4, count($domains) / $total, 'domain diversity below the evaluation floor');
		self::assertCount(2, $protocols, 'both local and remote candidates must be covered');
		// Topic spread is an ordering property: no hashtag may dominate any
		// window of eight served items.
		$maxTopicWindow = 0;
		for ($i = 0; $i + 8 <= count($items); ++$i) {
			$windowTopics = [];
			foreach (array_slice($items, $i, 8) as $item) {
				foreach ($item->candidate->hashtags() as $tag) {
					$windowTopics[$tag] = ($windowTopics[$tag] ?? 0) + 1;
				}
			}
			$maxTopicWindow = max($maxTopicWindow, $windowTopics === [] ? 0 : max($windowTopics));
		}
		// The corpus is intentionally topic-skewed (half the eligible rows
		// carry #php), so the topic cap is best-effort under relaxation: the
		// floor only requires that no window of eight is dominated by it.
		self::assertLessThanOrEqual(6, $maxTopicWindow, 'a single hashtag dominates a served window');

		// Served order is the reference ranking fixture: any change to the
		// scores, filters or diversity rules must update this list on purpose.
		self::assertSame(self::referenceOrder(), array_map(
			static fn (RecommendationItem $item): string => $item->candidate->id,
			$items,
		));
	}

	public function testUnknownLanguageItemsAreExplainedRatherThanSilent(): void
	{
		$fixture = self::corpus();
		$now = Time::parse($fixture['now']);
		$clock = new FrozenClock($now);

		// Without a language preference every eligible row is served; rows
		// whose language was never proven carry the `language:unknown` reason
		// instead of disappearing silently from a filtered feed.
		$service = self::service($clock, new InMemoryRecommendationCandidateSource(self::candidates($fixture, $now)));
		$service->updatePreferences($fixture['viewer'], ['languages' => []]);
		$page = $service->feed($fixture['viewer'], 40);

		$unknown = 0;
		foreach ($page->items as $item) {
			if ($item->candidate->languages === []) {
				++$unknown;
				self::assertContains('language:unknown', $item->reasons);
			}
		}
		self::assertSame(1, $unknown, 'the corpus holds exactly one unknown-language row');
	}

	private static function service(FrozenClock $clock, RecommendationCandidateSource $source): RecommendationService
	{
		return new RecommendationService(
			new ArrayConfig(['social' => ['recommendations.enabled' => 'true']]),
			$source,
			new InMemoryRecommendationRepository(),
			new StoredRecommendationEligibility(
				new InMemoryBlockRepository(),
				new InMemoryMuteRepository(),
				new AllowsAllModeration(),
				$clock,
			),
			new DefaultRecommendationRanker(),
			$clock,
			new RandomIdGenerator(),
			new InMemoryRecommendationSnapshotCache(),
		);
	}

	/**
	 * @return array{now: string, viewer: string, interests: list<string>, languages: list<string>, candidates: list<array<string, mixed>>}
	 */
	private static function corpus(): array
	{
		/** @var array{now: string, viewer: string, interests: list<string>, languages: list<string>, candidates: list<array<string, mixed>>} $fixture */
		$fixture = require __DIR__ . '/../Fixtures/recommendations/corpus.php';

		return $fixture;
	}

	/**
	 * @param array{candidates: list<array<string, mixed>>} $fixture
	 *
	 * @return list<RecommendationCandidate>
	 */
	private static function candidates(array $fixture, DateTimeImmutable $now): array
	{
		$candidates = [];
		foreach ($fixture['candidates'] as $spec) {
			$candidates[] = new RecommendationCandidate(
				$spec['id'],
				$spec['id'],
				$spec['kind'] === 'remote' ? RecommendationCandidateKind::Remote : RecommendationCandidateKind::Local,
				$spec['author'],
				null,
				$spec['content'],
				null,
				$now->modify('-' . $spec['age'] . ' seconds'),
				Visibility::Public,
				$spec['languages'] ?? [],
			);
		}

		return $candidates;
	}

	/**
	 * The pinned reference order for the corpus above under `for-you-v2`.
	 *
	 * @return list<string>
	 */
	private static function referenceOrder(): array
	{
		return [
			'local:lp1',
			'remote:ra1',
			'remote:rb2',
			'remote:rc2',
			'remote:ra3',
			'remote:rb4',
			'remote:rb1',
			'local:lp2',
			'remote:rc1',
			'remote:ra2',
			'local:lp3',
			'local:lm1',
			'local:lp4',
			'local:lm2',
			'remote:rc4',
			'local:lp5',
			'local:lp6',
			'local:lc2',
		];
	}
}
