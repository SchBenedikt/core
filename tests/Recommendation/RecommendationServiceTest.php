<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Recommendation;

use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\HiddenDomain;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryHiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\Mute;
use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Moderation\AllowsAllModeration;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Preference\InMemoryUserPreferenceRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Recommendation\InMemoryRecommendationCandidateSource;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidateRefresher;
use AlohaSocial\Core\Domain\Recommendation\InMemoryRecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\InMemoryRecommendationSnapshotCache;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidate;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidateKind;
use AlohaSocial\Core\Domain\Recommendation\RecommendationPreference;
use AlohaSocial\Core\Domain\Recommendation\RecommendationFeedbackKind;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSignalKind;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\UserPreferenceService;
use AlohaSocial\Core\Service\Recommendation\DefaultRecommendationRanker;
use AlohaSocial\Core\Service\Recommendation\LiveRecommendationCandidates;
use AlohaSocial\Core\Service\Recommendation\InvalidRecommendationCursorException;
use AlohaSocial\Core\Service\Recommendation\RecommendationConsentRequiredException;
use AlohaSocial\Core\Service\Recommendation\RecommendationDisabledException;
use AlohaSocial\Core\Service\Recommendation\RecommendationService;
use AlohaSocial\Core\Service\Recommendation\StoredRecommendationEligibility;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class RecommendationServiceTest extends TestCase
{
	private const ALICE = 'alice';

	private FrozenClock $clock;

	private InMemoryRecommendationRepository $store;

	private InMemoryBlockRepository $blocks;

	private InMemoryMuteRepository $mutes;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-15T12:00:00Z'));
		$this->store = new InMemoryRecommendationRepository();
		$this->blocks = new InMemoryBlockRepository();
		$this->mutes = new InMemoryMuteRepository();
	}

	public function testDefaultPreferencesEnableTheFeedButNeverConsentToSignals(): void
	{
		$service = $this->service();

		$preference = $service->preferences(self::ALICE);

		self::assertTrue($preference->enabled);
		self::assertFalse($preference->behavioralConsent);
		self::assertSame([], $preference->interests);
	}

	public function testRankingPrefersAnInterestedFreshPostAndExplainsWhy(): void
	{
		$service = $this->service([
			$this->candidate('local:php', 'bob', 'A useful #php note', $this->ago(3600)),
			$this->candidate('local:other', 'carol', 'A note about gardening', $this->ago(60)),
		]);
		$service->updatePreferences(self::ALICE, ['interests' => ['#PHP']]);

		$page = $service->feed(self::ALICE, 10);

		self::assertTrue($page->enabled);
		self::assertCount(2, $page->items);
		self::assertSame('local:php', $page->items[0]->candidate->id);
		self::assertContains('interest:php', $page->items[0]->reasons);
		self::assertContains('fresh', $page->items[0]->reasons);
		self::assertSame('for-you-v2', $page->algorithmVersion);
	}

	public function testPrivateOwnSensitiveBlockedAndMutedCandidatesNeverEnterTheFeed(): void
	{
		$service = $this->service([
			$this->candidate('local:public', 'bob', 'public', $this->ago(10)),
			$this->candidate('local:private', 'carol', 'private', $this->ago(10), Visibility::Followers),
			$this->candidate('local:own', self::ALICE, 'mine', $this->ago(10)),
			$this->candidate('local:sensitive', 'dave', 'sensitive', $this->ago(10), Visibility::Public, 'content warning'),
			$this->candidate('local:blocked', 'mallory', 'blocked', $this->ago(10)),
			$this->candidate('local:muted', 'trent', 'muted', $this->ago(10)),
		]);
		$this->blocks->insert(new Block('block-1', self::ALICE, 'mallory', $this->clock->now()));
		$this->mutes->save(new Mute(self::ALICE, 'trent', false, $this->clock->now()));

		$ids = array_map(static fn ($item): string => $item->candidate->id, $service->feed(self::ALICE, 20)->items);

		self::assertSame(['local:public'], $ids);
	}

	public function testHiddenDomainCandidatesNeverEnterTheFeed(): void
	{
		$hiddenDomains = new InMemoryHiddenDomainRepository();
		$hiddenDomains->save(new HiddenDomain(self::ALICE, 'blocked.example', $this->clock->now()));
		$service = $this->service([
			$this->candidate('local:public', 'bob', 'public', $this->ago(10)),
			$this->candidate('remote:hidden', 'https://blocked.example/users/carol', 'hidden', $this->ago(10)),
		], hiddenDomains: $hiddenDomains);

		$ids = array_map(static fn ($item): string => $item->candidate->id, $service->feed(self::ALICE, 20)->items);

		self::assertSame(['local:public'], $ids);
	}

	public function testDiversityCapsConsecutiveAuthorRunsAndPerAuthorCounts(): void
	{
		$service = $this->service([
			$this->candidate('local:a1', 'bob', 'a1', $this->ago(10)),
			$this->candidate('local:a2', 'bob', 'a2', $this->ago(20)),
			$this->candidate('local:a3', 'bob', 'a3', $this->ago(30)),
			$this->candidate('local:a4', 'bob', 'a4', $this->ago(40)),
			$this->candidate('local:b1', 'carol', 'b1', $this->ago(50)),
			$this->candidate('local:c1', 'dave', 'c1', $this->ago(60)),
			$this->candidate('local:d1', 'erin', 'd1', $this->ago(70)),
			$this->candidate('local:e1', 'frank', 'e1', $this->ago(80)),
		]);

		$items = $service->feed(self::ALICE, 6)->items;
		$authors = array_map(static fn ($item): string => $item->candidate->authorId, $items);

		self::assertCount(6, $items);
		self::assertLessThanOrEqual(3, count(array_keys($authors, 'bob', true)));
		$longestRun = 1;
		$run = 1;
		for ($i = 1; $i < count($authors); ++$i) {
			if ($authors[$i] === $authors[$i - 1]) {
				$run++;
				$longestRun = max($longestRun, $run);
			} else {
				$run = 1;
			}
		}
		self::assertLessThanOrEqual(2, $longestRun);
	}

	public function testAnUnderfilledPageRelaxesTheDiversityCapOnlyForTheFallbackTail(): void
	{
		$service = $this->service([
			$this->candidate('local:a1', 'bob', 'a1', $this->ago(10)),
			$this->candidate('local:a2', 'bob', 'a2', $this->ago(20)),
			$this->candidate('local:a3', 'bob', 'a3', $this->ago(30)),
			$this->candidate('local:a4', 'bob', 'a4', $this->ago(40)),
		]);

		$page = $service->feed(self::ALICE, 10);

		self::assertCount(4, $page->items);
		self::assertTrue($page->underfilled);
		self::assertSame('local:a1', $page->items[0]->candidate->id);
	}

	public function testDiversificationSpreadsDomainsProtocolsAndTopics(): void
	{
		// Six remote posts share one domain, one topic and the remote protocol;
		// without domain/topic/protocol caps they would fill the whole page.
		$service = $this->service([
			$this->remoteCandidateOn('remote:https://cluster.example/1', 'https://cluster.example/users/u1', '#php one', $this->ago(10)),
			$this->remoteCandidateOn('remote:https://cluster.example/2', 'https://cluster.example/users/u2', '#php two', $this->ago(20)),
			$this->remoteCandidateOn('remote:https://cluster.example/3', 'https://cluster.example/users/u3', '#php three', $this->ago(30)),
			$this->remoteCandidateOn('remote:https://cluster.example/4', 'https://cluster.example/users/u4', '#php four', $this->ago(40)),
			$this->remoteCandidateOn('remote:https://other.example/1', 'https://other.example/users/v1', 'gardening', $this->ago(50)),
			$this->remoteCandidateOn('remote:https://other.example/2', 'https://other.example/users/v2', 'music', $this->ago(60)),
			$this->candidate('local:a1', 'alice-a', 'local note one', $this->ago(70)),
			$this->candidate('local:a2', 'alice-b', 'local note two', $this->ago(80)),
			$this->candidate('local:a3', 'alice-c', 'local note three', $this->ago(90)),
		]);

		$page = $service->feed(self::ALICE, 20);
		$items = $page->items;

		// The cluster domain cannot occupy a whole window of eight.
		$domains = array_map(
			static fn ($item): string => StoredModerationPolicy::domainOf($item->candidate->authorId) ?? 'local',
			$items,
		);
		$maxCluster = 0;
		for ($i = 0; $i + 8 <= count($domains); ++$i) {
			$maxCluster = max($maxCluster, count(array_keys(array_slice($domains, $i, 8), 'cluster.example', true)));
		}
		self::assertLessThanOrEqual(3, $maxCluster);

		// Both protocols and several topics are represented, and the reorder
		// is explained on the items the diversity rules held back.
		$kinds = array_map(static fn ($item): string => $item->candidate->kind->value, $items);
		self::assertContains('local', $kinds);
		self::assertContains('remote', $kinds);

		$reasons = [];
		foreach ($items as $item) {
			foreach ($item->reasons as $reason) {
				if (str_starts_with($reason, 'diversity:')) {
					$reasons[$reason] = true;
				}
			}
		}
		self::assertNotEmpty($reasons, 'Diversification must explain itself through item reasons.');
		self::assertArrayHasKey('diversity:domain', $reasons);
		self::assertArrayHasKey('diversity:protocol', $reasons);
		self::assertArrayHasKey('diversity:topic', $reasons);
	}

	public function testItemsExplainLanguageMatchAndUnknownLanguage(): void
	{
		$service = $this->service([
			$this->candidate('local:de', 'bob', 'hallo', $this->ago(10), languages: ['de']),
			$this->candidate('local:none', 'carol', 'hello', $this->ago(20)),
		]);

		$unfiltered = $service->feed(self::ALICE, 10);
		$byId = [];
		foreach ($unfiltered->items as $item) {
			$byId[$item->candidate->id] = $item;
		}
		self::assertContains('language:unknown', $byId['local:none']->reasons);
		self::assertNotContains('language:de', $byId['local:de']->reasons);

		$service->updatePreferences(self::ALICE, ['languages' => ['de']]);
		$filtered = $service->feed(self::ALICE, 10);
		self::assertCount(1, $filtered->items);
		self::assertSame('local:de', $filtered->items[0]->candidate->id);
		self::assertContains('language:de', $filtered->items[0]->reasons);
	}

	public function testALiveRemoteCandidateKeepsItsVerifiedLanguageOnRefresh(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'activity-lang',
			objectId: 'https://remote.example/notes/activity-lang',
			actorId: 'https://remote.example/users/carol',
			kind: RemotePostKind::Post,
			content: 'hallo welt',
			contentWarning: null,
			publishedAt: $this->ago(10),
			objectAuthorId: 'https://remote.example/users/carol',
			audience: Visibility::Public,
			metadata: new RemoteObjectMetadata(language: 'EN'),
		));

		$refresher = new LiveRecommendationCandidates(
			new InMemoryPostRepository(),
			$remotePosts,
		);
		$live = $refresher->refresh(self::ALICE, [
			$this->remoteCandidate('remote:activity-lang', 'hallo welt', $this->ago(10)),
		], $this->clock->now());

		self::assertArrayHasKey('remote:activity-lang', $live);
		self::assertSame(['en'], $live['remote:activity-lang']->languages);
	}

	public function testLanguagePreferenceExcludesUnknownLanguages(): void
	{
		$service = $this->service([
			$this->candidate('local:de', 'bob', 'Hallo', $this->ago(10), languages: ['de']),
			$this->candidate('local:unknown', 'carol', 'Hello', $this->ago(10)),
		]);
		$service->updatePreferences(self::ALICE, ['languages' => ['DE']]);

		$page = $service->feed(self::ALICE, 20);

		self::assertSame(['local:de'], array_map(static fn ($item): string => $item->candidate->id, $page->items));
	}

	public function testACursorContinuesTheSameSnapshotWithoutRepeatingItems(): void
	{
		$source = [];
		for ($i = 1; $i <= 5; ++$i) {
			$source[] = $this->candidate('local:' . $i, 'bob', 'post ' . $i, $this->ago($i * 60));
		}
		$service = $this->service($source);

		$first = $service->feed(self::ALICE, 2);
		self::assertCount(2, $first->items);
		self::assertNotNull($first->nextCursor);

		$second = $service->feed(self::ALICE, 2, $first->nextCursor);
		self::assertCount(2, $second->items);
		self::assertSame($first->snapshotId, $second->snapshotId);
		self::assertEmpty(array_intersect(
			array_map(static fn ($item): string => $item->candidate->id, $first->items),
			array_map(static fn ($item): string => $item->candidate->id, $second->items),
		));
	}

	public function testACachedPageRevalidatesCandidatesAgainstLiveObjects(): void
	{
		$posts = new InMemoryPostRepository();
		$posts->insert($this->post('post-1', 'bob', 'first', $this->ago(10)));
		$posts->insert($this->post('post-2', 'carol', 'second', $this->ago(20)));
		$posts->insert($this->post('post-3', 'dave', 'third', $this->ago(30)));

		$service = $this->service(
			[
				$this->candidate('local:post-1', 'bob', 'first', $this->ago(10)),
				$this->candidate('local:post-2', 'carol', 'second', $this->ago(20)),
				$this->candidate('local:post-3', 'dave', 'third', $this->ago(30)),
			],
			refresher: new LiveRecommendationCandidates($posts),
		);

		$first = $service->feed(self::ALICE, 1);
		self::assertNotNull($first->nextCursor);

		// The middle candidate is deleted and another is archived after the
		// snapshot was written; the next cursor page must not serve either.
		$posts->softDelete('post-2', $this->clock->now());
		$posts->archive('post-3', $this->clock->now());

		$second = $service->feed(self::ALICE, 10, $first->nextCursor);
		self::assertSame([], $second->items);
		self::assertNull($second->nextCursor);
	}

	public function testARestrictedRemoteCandidateFailsClosedOnTheNextPage(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert($this->remotePost('activity-1', $this->ago(10)));
		$remotePosts->insert($this->remotePost('activity-2', $this->ago(20)));

		$service = $this->service(
			[
				$this->remoteCandidate('remote:activity-1', 'remote one', $this->ago(10)),
				$this->remoteCandidate('remote:activity-2', 'remote two', $this->ago(20)),
			],
			refresher: new LiveRecommendationCandidates(
				new InMemoryPostRepository(),
				$remotePosts,
				new RemotePostAccess(new InMemoryFollowingRepository()),
			),
		);

		$first = $service->feed(self::ALICE, 1);
		self::assertNotNull($first->nextCursor);

		// The remote row is tombstoned after the snapshot; the cached page
		// must not keep serving it.
		$remotePosts->softDeleteByActivityId(
			'activity-2',
			'https://remote.example/users/activity-2',
			$this->clock->now(),
		);

		$second = $service->feed(self::ALICE, 10, $first->nextCursor);
		self::assertSame([], $second->items);
	}

	public function testARemoteCandidateWithUnknownAudienceFailsClosedOnTheNextPage(): void
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert($this->remotePost('activity-good', $this->ago(5)));
		$remotePosts->insert($this->remotePost('activity-unknown', $this->ago(15), null));
		$remotePosts->insert($this->remotePost('activity-old', $this->ago(25)));

		$service = $this->service(
			[
				$this->remoteCandidate('remote:activity-good', 'good', $this->ago(5)),
				$this->remoteCandidate('remote:activity-unknown', 'unknown', $this->ago(15)),
				$this->remoteCandidate('remote:activity-old', 'old', $this->ago(25)),
			],
			refresher: new LiveRecommendationCandidates(
				new InMemoryPostRepository(),
				$remotePosts,
				new RemotePostAccess(new InMemoryFollowingRepository()),
			),
		);

		$first = $service->feed(self::ALICE, 1);
		self::assertNotNull($first->nextCursor);

		// The middle candidate's stored row has no verified audience; the
		// live candidates around it must still be served.
		$second = $service->feed(self::ALICE, 10, $first->nextCursor);
		self::assertSame(['remote:activity-old'], array_map(
			static fn ($item): string => $item->candidate->id,
			$second->items,
		));
	}

	public function testAnExpiredSnapshotRejectsTheCursorInsteadOfRestartingIt(): void
	{
		$service = $this->service([
			$this->candidate('local:1', 'bob', 'one', $this->ago(10)),
			$this->candidate('local:2', 'carol', 'two', $this->ago(20)),
			$this->candidate('local:3', 'dave', 'three', $this->ago(30)),
		]);
		$first = $service->feed(self::ALICE, 1);
		self::assertNotNull($first->nextCursor);

		$this->clock->advance(RecommendationService::SNAPSHOT_TTL_SECONDS + 1);

		$this->expectException(InvalidRecommendationCursorException::class);
		$service->feed(self::ALICE, 1, $first->nextCursor);
	}

	public function testMalformedCursorIsRejected(): void
	{
		$service = $this->service([$this->candidate('local:1', 'bob', 'one', $this->ago(10))]);

		$this->expectException(InvalidRecommendationCursorException::class);
		$service->feed(self::ALICE, 10, 'not a cursor');
	}

	public function testHideFeedbackRemovesACandidateFromTheNextFeed(): void
	{
		$service = $this->service([
			$this->candidate('local:hide', 'bob', 'hide me', $this->ago(10)),
			$this->candidate('local:keep', 'carol', 'keep me', $this->ago(20)),
		]);

		$service->recordFeedback(self::ALICE, 'local:hide', RecommendationFeedbackKind::Hide);
		$page = $service->feed(self::ALICE, 20);

		self::assertSame(['local:keep'], array_map(static fn ($item): string => $item->candidate->id, $page->items));
	}

	public function testSignalsRequireConsentAndExportAndResetStayOwnerScoped(): void
	{
		$service = $this->service([$this->candidate('local:1', 'bob', 'one', $this->ago(10))]);

		try {
			$service->recordSignal(self::ALICE, RecommendationSignalKind::Like, 'local:1');
			self::fail('A signal without consent must be refused.');
		} catch (RecommendationConsentRequiredException) {
			self::assertSame(0, $this->store->signalCount(self::ALICE));
		}

		$service->updatePreferences(self::ALICE, ['behavioral_consent' => true]);
		$service->recordSignal(self::ALICE, RecommendationSignalKind::Like, 'local:1');
		$service->recordFeedback(self::ALICE, 'local:1', RecommendationFeedbackKind::More);
		$this->store->savePreference($service->preferences('bob'));

		$export = $service->export(self::ALICE);
		self::assertCount(1, $export['signals']);
		self::assertCount(1, $export['feedback']);
		self::assertTrue($export['preferences']['behavioral_consent']);
		self::assertCount(0, $service->export('bob')['signals']);

		$service->reset(self::ALICE);
		self::assertSame(0, $this->store->signalCount(self::ALICE));
		self::assertSame([], $this->store->feedbackFor(self::ALICE));
		self::assertFalse($service->preferences(self::ALICE)->behavioralConsent);
	}

	public function testMultipleSignalKindsRankWithoutErrorAndStayDeterministic(): void
	{
		$service = $this->service([
			$this->candidate('local:signaled', 'bob', 'signaled post', $this->ago(5000)),
			$this->candidate('local:plain', 'carol', 'plain post', $this->ago(10)),
		]);
		$service->updatePreferences(self::ALICE, ['behavioral_consent' => true]);
		foreach ([
			RecommendationSignalKind::Like,
			RecommendationSignalKind::Like,
			RecommendationSignalKind::Reply,
			RecommendationSignalKind::Bookmark,
			RecommendationSignalKind::Click,
		] as $kind) {
			$service->recordSignal(self::ALICE, $kind, 'local:signaled');
		}

		$first = $service->feed(self::ALICE, 10);
		$signaled = null;
		foreach ($first->items as $item) {
			if ($item->candidate->id === 'local:signaled') {
				$signaled = $item;
			}
		}

		self::assertNotNull($signaled);
		self::assertContains('signal:like', $signaled->reasons);
		self::assertContains('signal:reply', $signaled->reasons);
		self::assertContains('signal:bookmark', $signaled->reasons);
		self::assertContains('signal:click', $signaled->reasons);
		// Duplicate Like signals collapse to one reason and one score bump.
		self::assertSame(1, count(array_keys($signaled->reasons, 'signal:like', true)));

		// A repeated feed reproduces the identical order and scores.
		$again = $service->feed(self::ALICE, 10);
		self::assertSame(
			array_map(static fn ($item): string => $item->candidate->id . ':' . $item->score, $first->items),
			array_map(static fn ($item): string => $item->candidate->id . ':' . $item->score, $again->items),
		);
	}

	public function testWithdrawingConsentErasesSignalsAndStopsTheirInfluence(): void
	{
		$service = $this->service([
			$this->candidate('local:signaled', 'bob', 'signaled post', $this->ago(5000)),
			$this->candidate('local:plain', 'carol', 'plain post', $this->ago(10)),
		]);
		$service->updatePreferences(self::ALICE, ['behavioral_consent' => true]);
		$service->recordSignal(self::ALICE, RecommendationSignalKind::Like, 'local:signaled');
		$service->recordSignal(self::ALICE, RecommendationSignalKind::Bookmark, 'local:signaled');

		$withConsent = $service->feed(self::ALICE, 10);
		self::assertSame('local:signaled', $withConsent->items[0]->candidate->id);

		$service->updatePreferences(self::ALICE, ['behavioral_consent' => false]);

		self::assertSame(0, $this->store->signalCount(self::ALICE));
		$withoutConsent = $service->feed(self::ALICE, 10);
		self::assertSame('local:plain', $withoutConsent->items[0]->candidate->id);
		foreach ($withoutConsent->items as $item) {
			self::assertEmpty(array_filter(
				$item->reasons,
				static fn (string $reason): bool => str_starts_with($reason, 'signal:'),
			));
		}
	}

	public function testSignalsOlderThanTheRetentionWindowNoLongerInfluenceRanking(): void
	{
		$service = $this->service([
			$this->candidate('local:signaled', 'bob', 'signaled post', $this->ago(5000)),
			$this->candidate('local:plain', 'carol', 'plain post', $this->ago(10)),
		]);
		$service->updatePreferences(self::ALICE, ['behavioral_consent' => true]);
		$service->recordSignal(self::ALICE, RecommendationSignalKind::Like, 'local:signaled');
		$service->recordSignal(self::ALICE, RecommendationSignalKind::Bookmark, 'local:signaled');

		$this->clock->advance(RecommendationService::SIGNAL_RETENTION_SECONDS + 1);

		$page = $service->feed(self::ALICE, 10);
		self::assertSame('local:plain', $page->items[0]->candidate->id);
		foreach ($page->items as $item) {
			self::assertEmpty(array_filter(
				$item->reasons,
				static fn (string $reason): bool => str_starts_with($reason, 'signal:'),
			));
		}
		// The rows are retained for export; only their influence expires.
		self::assertSame(2, $this->store->signalCount(self::ALICE));
	}

	public function testPassiveSignalsCollapseInsideTheNoiseWindowButExplicitKindsDoNot(): void
	{
		$service = $this->service([$this->candidate('local:1', 'bob', 'one', $this->ago(10))]);
		$service->updatePreferences(self::ALICE, ['behavioral_consent' => true]);

		$first = $service->recordSignal(self::ALICE, RecommendationSignalKind::Impression, 'local:1');
		$repeat = $service->recordSignal(self::ALICE, RecommendationSignalKind::Impression, 'local:1');
		self::assertSame($first->id, $repeat->id);
		self::assertSame(1, $this->store->signalCount(self::ALICE));

		$service->recordSignal(self::ALICE, RecommendationSignalKind::Click, 'local:1');
		$service->recordSignal(self::ALICE, RecommendationSignalKind::Like, 'local:1');
		$service->recordSignal(self::ALICE, RecommendationSignalKind::Like, 'local:1');
		self::assertSame(4, $this->store->signalCount(self::ALICE));

		$this->clock->advance(RecommendationService::SIGNAL_NOISE_WINDOW_SECONDS + 1);
		$service->recordSignal(self::ALICE, RecommendationSignalKind::Impression, 'local:1');
		self::assertSame(5, $this->store->signalCount(self::ALICE));
	}

	public function testInvalidPreferencesAreRejected(): void
	{
		$service = $this->service([]);

		$this->expectException(ValidationException::class);
		$service->updatePreferences(self::ALICE, ['languages' => ['not a language!']]);
	}

	public function testDisabledFeatureRefusesEveryReadAndWrite(): void
	{
		$service = $this->service([], enabled: false);

		$this->expectException(RecommendationDisabledException::class);
		$service->feed(self::ALICE);
	}

	/**
	 * @param list<RecommendationCandidate> $candidates
	 */
	public function testHideAiPreferenceExcludesDeclaredAiCandidates(): void
	{
		$preferences = new UserPreferenceService(
			new InMemoryUserPreferenceRepository(),
			new ArrayConfig([]),
			$this->clock,
		);
		$aiContent = new AiContentService(new ArrayConfig([]));
		$eligibility = new StoredRecommendationEligibility(
			$this->blocks,
			$this->mutes,
			new AllowsAllModeration(),
			$this->clock,
			userPreferences: $preferences,
			aiContent: $aiContent,
		);
		$publishedAt = $this->clock->now()->modify('-60 seconds');
		$ai = $this->candidate('local:ai', 'bob', 'a #aiart post', $publishedAt);
		$plain = $this->candidate('local:plain', 'bob', 'a #php post', $publishedAt);
		$preference = RecommendationPreference::defaults(self::ALICE, $this->clock->now());

		// Without the switch both candidates pass.
		$open = $eligibility->filter(self::ALICE, [$ai, $plain], $preference);
		self::assertCount(2, $open);

		$preferences->update(self::ALICE, ['hide_ai' => true]);
		$hidden = $eligibility->filter(self::ALICE, [$ai, $plain], $preference);
		self::assertSame(['local:plain'], array_map(static fn (RecommendationCandidate $c): string => $c->id, $hidden));
	}

	private function service(
		array $candidates = [],
		bool $enabled = true,
		?RecommendationCandidateRefresher $refresher = null,
		?InMemoryHiddenDomainRepository $hiddenDomains = null,
	): RecommendationService
	{
		$config = new ArrayConfig([
			'social' => ['recommendations.enabled' => $enabled ? 'true' : 'false'],
		]);

		return new RecommendationService(
			$config,
			new InMemoryRecommendationCandidateSource($candidates),
			$this->store,
			new StoredRecommendationEligibility($this->blocks, $this->mutes, new AllowsAllModeration(), $this->clock, $hiddenDomains),
			new DefaultRecommendationRanker(),
			$this->clock,
			new RandomIdGenerator(),
			new InMemoryRecommendationSnapshotCache(),
			$refresher,
		);
	}

	/**
	 * @param list<string> $languages
	 */
	private function candidate(
		string $id,
		string $author,
		string $content,
		DateTimeImmutable $publishedAt,
		Visibility $visibility = Visibility::Public,
		?string $warning = null,
		array $languages = [],
	): RecommendationCandidate {
		return new RecommendationCandidate(
			$id,
			substr($id, 6),
			RecommendationCandidateKind::Local,
			$author,
			null,
			$content,
			$warning,
			$publishedAt,
			$visibility,
			$languages,
		);
	}

	private function post(
		string $id,
		string $author,
		string $content,
		DateTimeImmutable $publishedAt,
	): Post {
		return new Post(
			id: $id,
			authorId: $author,
			content: $content,
			visibility: Visibility::Public,
			publishedAt: $publishedAt,
		);
	}

	private function remoteCandidate(
		string $id,
		string $content,
		DateTimeImmutable $publishedAt,
	): RecommendationCandidate {
		return new RecommendationCandidate(
			$id,
			substr($id, 7),
			RecommendationCandidateKind::Remote,
			'https://remote.example/users/' . substr($id, 7),
			null,
			$content,
			null,
			$publishedAt,
			Visibility::Public,
			[],
		);
	}

	/**
	 * @param list<string> $languages
	 */
	private function remoteCandidateOn(
		string $id,
		string $author,
		string $content,
		DateTimeImmutable $publishedAt,
		array $languages = [],
	): RecommendationCandidate {
		return new RecommendationCandidate(
			$id,
			substr($id, 7),
			RecommendationCandidateKind::Remote,
			$author,
			null,
			$content,
			null,
			$publishedAt,
			Visibility::Public,
			$languages,
		);
	}

	private function remotePost(
		string $activityId,
		DateTimeImmutable $publishedAt,
		?Visibility $audience = Visibility::Public,
	): RemotePost {
		return new RemotePost(
			activityId: $activityId,
			objectId: 'https://remote.example/notes/' . $activityId,
			actorId: 'https://remote.example/users/' . $activityId,
			kind: RemotePostKind::Post,
			content: 'content of ' . $activityId,
			contentWarning: null,
			publishedAt: $publishedAt,
			objectAuthorId: 'https://remote.example/users/' . $activityId,
			audience: $audience,
		);
	}

	private function ago(int $seconds): DateTimeImmutable
	{
		return $this->clock->now()->modify('-' . $seconds . ' seconds');
	}
}
