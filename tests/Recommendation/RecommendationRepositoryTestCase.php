<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Recommendation;

use AlohaSocial\Core\Domain\Recommendation\RecommendationFeedback;
use AlohaSocial\Core\Domain\Recommendation\RecommendationFeedbackKind;
use AlohaSocial\Core\Domain\Recommendation\RecommendationPreference;
use AlohaSocial\Core\Domain\Recommendation\RecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSignal;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSignalKind;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

use function array_map;
use function str_pad;

/**
 * The contract every {@see RecommendationRepository} adapter must satisfy.
 *
 * Preferences, feedback and signals are owner-scoped: a read, update or
 * delete for one reader never touches another reader's rows. Signals read
 * newest first (`created_at` then id descending) and honour the shared
 * {@see RecommendationSignalRepository::MAX_LIMIT} ceiling; feedback reads
 * newest first with the candidate id as the tie-break, matching the export
 * order a host shows the reader.
 */
abstract class RecommendationRepositoryTestCase extends TestCase
{
	abstract protected function repository(): RecommendationRepository;

	public function testPreferenceRoundTripsAndUpdatesInPlace(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		$preference = new RecommendationPreference('alice', true, false, ['php'], ['de'], $at);
		$repository->savePreference($preference);

		$stored = $repository->preference('alice');
		self::assertNotNull($stored);
		self::assertSame('alice', $stored->userId);
		self::assertTrue($stored->enabled);
		self::assertFalse($stored->behavioralConsent);
		self::assertSame(['php'], $stored->interests);
		self::assertSame(['de'], $stored->languages);
		self::assertSame(Time::format($at), Time::format($stored->updatedAt));

		$repository->savePreference($preference->with(true, true, ['php', 'sql'], [], $at->modify('+10 seconds')));
		$updated = $repository->preference('alice');
		self::assertNotNull($updated);
		self::assertTrue($updated->behavioralConsent);
		self::assertSame(['php', 'sql'], $updated->interests);
		self::assertSame([], $updated->languages);
		self::assertNull($repository->preference('bob'));
	}

	public function testPreferenceDeleteIsScopedToItsOwner(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		$repository->savePreference(new RecommendationPreference('alice', true, true, [], [], $at));
		$repository->savePreference(new RecommendationPreference('bob', true, true, [], [], $at));

		$repository->deletePreference('alice');

		self::assertNull($repository->preference('alice'));
		self::assertNotNull($repository->preference('bob'));
	}

	public function testFeedbackIsUpsertedPerOwnerAndCandidate(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		$repository->saveFeedback(new RecommendationFeedback('alice', 'local:1', RecommendationFeedbackKind::More, $at));
		$repository->saveFeedback(new RecommendationFeedback('alice', 'local:1', RecommendationFeedbackKind::Hide, $at->modify('+1 second')));
		$repository->saveFeedback(new RecommendationFeedback('alice', 'local:2', RecommendationFeedbackKind::Less, $at));
		$repository->saveFeedback(new RecommendationFeedback('bob', 'local:1', RecommendationFeedbackKind::More, $at));

		$verdict = $repository->feedback('alice', 'local:1');
		self::assertNotNull($verdict);
		self::assertSame(RecommendationFeedbackKind::Hide, $verdict->kind);
		self::assertSame(Time::format($at->modify('+1 second')), Time::format($verdict->createdAt));
		self::assertNull($repository->feedback('carol', 'local:1'));

		self::assertCount(2, $repository->feedbackFor('alice'));
		self::assertCount(1, $repository->feedbackFor('bob'));
		self::assertSame([], $repository->feedbackFor('carol'));
	}

	public function testFeedbackForIsNewestFirstWithCandidateIdAsTieBreak(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		// Insertion order deliberately differs from the expected read order.
		$repository->saveFeedback(new RecommendationFeedback('alice', 'local:c', RecommendationFeedbackKind::More, $at));
		$repository->saveFeedback(new RecommendationFeedback('alice', 'local:a', RecommendationFeedbackKind::More, $at));
		$repository->saveFeedback(new RecommendationFeedback('alice', 'local:b', RecommendationFeedbackKind::Less, $at->modify('+1 second')));

		self::assertSame(
			['local:b', 'local:a', 'local:c'],
			array_map(static fn (RecommendationFeedback $feedback): string => $feedback->candidateId, $repository->feedbackFor('alice')),
		);
	}

	public function testDeleteFeedbackIsScopedToItsOwner(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		$repository->saveFeedback(new RecommendationFeedback('alice', 'local:1', RecommendationFeedbackKind::More, $at));

		self::assertFalse($repository->deleteFeedback('bob', 'local:1'));
		self::assertNotNull($repository->feedback('alice', 'local:1'));

		self::assertTrue($repository->deleteFeedback('alice', 'local:1'));
		self::assertNull($repository->feedback('alice', 'local:1'));
		self::assertFalse($repository->deleteFeedback('alice', 'local:1'));
	}

	public function testDeleteFeedbackForOnlyClearsTheOwner(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		$repository->saveFeedback(new RecommendationFeedback('alice', 'local:1', RecommendationFeedbackKind::More, $at));
		$repository->saveFeedback(new RecommendationFeedback('bob', 'local:1', RecommendationFeedbackKind::More, $at));

		$repository->deleteFeedbackFor('alice');

		self::assertSame([], $repository->feedbackFor('alice'));
		self::assertCount(1, $repository->feedbackFor('bob'));
	}

	public function testSignalsReadNewestFirstAndHonourTheLimit(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		$repository->appendSignal(new RecommendationSignal('s1', 'alice', RecommendationSignalKind::Like, 'local:1', $at));
		$repository->appendSignal(new RecommendationSignal('s2', 'alice', RecommendationSignalKind::Click, 'local:2', $at->modify('+1 second')));
		$repository->appendSignal(new RecommendationSignal('s3', 'alice', RecommendationSignalKind::Bookmark, 'local:1', $at->modify('+2 seconds')));
		$repository->appendSignal(new RecommendationSignal('s4', 'bob', RecommendationSignalKind::Like, 'local:1', $at->modify('+3 seconds')));

		self::assertSame(
			['s3', 's2', 's1'],
			array_map(static fn (RecommendationSignal $signal): string => $signal->id, $repository->signalsFor('alice')),
		);
		self::assertSame(
			['s3', 's2'],
			array_map(static fn (RecommendationSignal $signal): string => $signal->id, $repository->signalsFor('alice', 2)),
		);
		self::assertSame(['s4'], array_map(static fn (RecommendationSignal $signal): string => $signal->id, $repository->signalsFor('bob')));
		self::assertSame(3, $repository->signalCount('alice'));
		self::assertSame(1, $repository->signalCount('bob'));
		self::assertSame(0, $repository->signalCount('carol'));
	}

	public function testSignalsForReadsBeyondTheFormerThousandRowCap(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		// The service asks for up to MAX_SIGNALS (5000) rows for ranking and
		// export; an adapter that silently caps lower truncates both.
		for ($i = 1; $i <= 1005; ++$i) {
			$repository->appendSignal(new RecommendationSignal(
				's' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
				'alice',
				RecommendationSignalKind::Impression,
				'local:' . $i,
				$at,
			));
		}

		$signals = $repository->signalsFor('alice', 5000);
		self::assertCount(1005, $signals);
		self::assertSame('s1005', $signals[0]->id);
		self::assertSame('s0001', $signals[1004]->id);
	}

	public function testRecentSignalFindsOnlyTheNewestMatchingRowInsideTheWindow(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		$repository->appendSignal(new RecommendationSignal('old', 'alice', RecommendationSignalKind::Click, 'local:1', $at->modify('-2 days')));
		$repository->appendSignal(new RecommendationSignal('mid', 'alice', RecommendationSignalKind::Click, 'local:1', $at->modify('-1 day')));
		$repository->appendSignal(new RecommendationSignal('tie-a', 'alice', RecommendationSignalKind::Click, 'local:1', $at));
		$repository->appendSignal(new RecommendationSignal('tie-b', 'alice', RecommendationSignalKind::Click, 'local:1', $at));
		$repository->appendSignal(new RecommendationSignal('other-kind', 'alice', RecommendationSignalKind::Like, 'local:1', $at->modify('+1 second')));
		$repository->appendSignal(new RecommendationSignal('other-user', 'bob', RecommendationSignalKind::Click, 'local:1', $at->modify('+2 seconds')));
		$repository->appendSignal(new RecommendationSignal('other-candidate', 'alice', RecommendationSignalKind::Click, 'local:2', $at->modify('+3 seconds')));

		$recent = $repository->recentSignal('alice', RecommendationSignalKind::Click, 'local:1', $at->modify('-36 hours'));
		self::assertNotNull($recent);
		// Equal timestamps break on the signal id, newest id first.
		self::assertSame('tie-b', $recent->id);

		$windowed = $repository->recentSignal('alice', RecommendationSignalKind::Click, 'local:1', $at->modify('+1 second'));
		self::assertNull($windowed);
	}

	public function testDeleteSignalsForOnlyClearsTheOwner(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		$repository->appendSignal(new RecommendationSignal('a', 'alice', RecommendationSignalKind::Like, 'local:1', $at));
		$repository->appendSignal(new RecommendationSignal('b', 'bob', RecommendationSignalKind::Like, 'local:1', $at));

		$repository->deleteSignalsFor('alice');

		self::assertSame(0, $repository->signalCount('alice'));
		self::assertSame(1, $repository->signalCount('bob'));
	}

	public function testDeleteForUserRemovesEveryStoreForTheOwnerOnly(): void
	{
		$repository = $this->repository();
		$at = $this->at();
		foreach (['alice', 'bob'] as $user) {
			$repository->savePreference(new RecommendationPreference($user, true, true, ['php'], [], $at));
			$repository->saveFeedback(new RecommendationFeedback($user, 'local:1', RecommendationFeedbackKind::More, $at));
			$repository->appendSignal(new RecommendationSignal('signal-' . $user, $user, RecommendationSignalKind::Like, 'local:1', $at));
		}

		$repository->deleteForUser('alice');

		self::assertNull($repository->preference('alice'));
		self::assertSame([], $repository->feedbackFor('alice'));
		self::assertSame(0, $repository->signalCount('alice'));
		self::assertNotNull($repository->preference('bob'));
		self::assertCount(1, $repository->feedbackFor('bob'));
		self::assertSame(1, $repository->signalCount('bob'));
	}

	private function at(int $offset = 0): DateTimeImmutable
	{
		return Time::parse('2026-11-15T12:00:00Z')->modify('+' . $offset . ' seconds');
	}
}
