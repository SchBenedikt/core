<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Tests\Support\SeededRandom;
use AlohaSocial\Core\Tests\Support\SocialWriteOp;
use AlohaSocial\Core\Tests\Support\SocialWriteWorld;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Repository invariants and failure injection across the social writes.
 *
 * A seeded stream of create/edit/delete/follow/like/boost/reply/poll/media
 * operations replays identically on the PDO and the in-memory assemblies.
 * After every operation both adapters must satisfy the same invariants —
 * canonical ids, audience rules, uniqueness, counters, referential
 * integrity, notification/queue consistency and tombstones — and expose
 * the same observable state.
 *
 * On the PDO adapter the same stream is then replayed with the job queue
 * armed to throw at every push ordinal: the write must roll back whole
 * (the pre-operation snapshot is the proof) and a retry must reach a
 * consistent state without duplicating the logical effect. A separate
 * probe fails the media metadata insert to prove blob cleanup, and a
 * statement-level probe fails writes inside the poll vote transaction to
 * prove the vote row and both counters roll back together.
 *
 * Every failure message names the seed and the operation index so a red
 * run replays exactly. The suite is deterministic and needs no network;
 * set ALOHASOCIAL_WRITE_TESTS_DSN to run it against PostgreSQL instead of
 * the default SQLite.
 */
final class SocialWriteInvariantsTest extends TestCase
{
	private const OP_COUNT = 44;

	/** Kinds whose second application must be a no-op. */
	private const IDEMPOTENT_KINDS = [
		SocialWriteOp::FOLLOW_REMOTE,
		SocialWriteOp::UNFOLLOW_REMOTE,
		SocialWriteOp::LIKE_REMOTE,
		SocialWriteOp::UNLIKE_REMOTE,
		SocialWriteOp::BOOST_REMOTE,
		SocialWriteOp::UNBOOST_REMOTE,
		SocialWriteOp::BOOST_LOCAL,
		SocialWriteOp::UNBOOST_LOCAL,
		SocialWriteOp::FAVOURITE,
		SocialWriteOp::UNFAVOURITE,
		SocialWriteOp::VOTE_POLL,
		SocialWriteOp::FOLLOW_LOCAL,
		SocialWriteOp::UNFOLLOW_LOCAL,
	];

	/** @return array<string, array{int}> */
	public static function seeds(): array
	{
		return [
			'seed 1' => [1],
			'seed 7' => [7],
			'seed 42' => [42],
		];
	}

	#[DataProvider('seeds')]
	public function testSeededWritesKeepAdaptersIdentical(int $seed): void
	{
		$ops = self::generateOps($seed);
		$pdo = SocialWriteWorld::pdo();
		$memory = SocialWriteWorld::memory();

		foreach ($ops as $index => $op) {
			$context = self::context($seed, $index, $op);

			$pdo->apply($op, $index);
			$memory->apply($op, $index);

			$pdo->assertInvariants($context . ' [pdo]');
			$memory->assertInvariants($context . ' [memory]');

			Assert::assertSame(
				$pdo->snapshot(),
				$memory->snapshot(),
				$context . ': the PDO and in-memory adapters diverged',
			);
		}
	}

	#[DataProvider('seeds')]
	public function testQueueFailureInjectionRollsBackAndRetries(int $seed): void
	{
		$ops = self::generateOps($seed);

		foreach ($ops as $index => $op) {
			$context = self::context($seed, $index, $op);

			// Replay the prefix so this world sits exactly at the state the
			// operation would meet in the clean stream.
			$world = SocialWriteWorld::pdo();
			for ($prefix = 0; $prefix < $index; $prefix++) {
				$world->apply($ops[$prefix], $prefix);
			}

			$before = $world->snapshot();
			$failures = 0;
			$completed = false;

			// Arm the queue at each successive push ordinal. Every armed
			// attempt must throw inside the transaction and leave the
			// snapshot untouched; the first attempt that completes is the
			// retry that proves the operation is recoverable.
			for ($push = 1; $push <= 12; $push++) {
				$world->expectQueueFailureAt($push);

				try {
					$world->apply($op, $index);
					$completed = true;
				} catch (RuntimeException $exception) {
					if (!str_contains($exception->getMessage(), 'injected queue failure')) {
						throw $exception;
					}

					$failures++;
					Assert::assertSame(
						$before,
						$world->snapshot(),
						$context . ': push ' . $push . ' left a partial mutation',
					);
					$world->assertInvariants(
						$context . ' after injected failure at push ' . $push,
					);

					continue;
				}

				break;
			}

			Assert::assertTrue(
				$completed,
				$context . ': the operation pushed more jobs than the probe covers',
			);

			$world->expectQueueFailureAt(null);
			$world->assertInvariants($context . ' after retry');

			// A second application of an idempotent write must change
			// nothing: no duplicate edge, no second notification, no extra
			// queue job.
			if (in_array($op->kind, self::IDEMPOTENT_KINDS, true)) {
				$afterRetry = $world->snapshot();
				$world->apply($op, $index);
				$world->assertInvariants($context . ' after repeated application');
				Assert::assertSame(
					$afterRetry,
					$world->snapshot(),
					$context . ': a repeated ' . $op->kind . ' was not idempotent',
				);
			}
		}
	}

	public function testMediaInsertFailureLeavesNoBlobOrRow(): void
	{
		$world = SocialWriteWorld::pdo();
		$before = $world->attachments->count();
		$world->attachments->armInsertFailure(true);

		$op = new SocialWriteOp(SocialWriteOp::UPLOAD_MEDIA, 'alice');
		try {
			$world->apply($op, 0);
			Assert::fail('the injected attachment failure did not propagate');
		} catch (DatabaseException $exception) {
			Assert::assertStringContainsString('injected attachment insert failure', $exception->getMessage());
		}

		$attempt = $world->attachments->lastAttempt();
		Assert::assertNotNull($attempt, 'the failed insert was not recorded');

		// The blob write and the metadata row are one unit: neither may
		// survive the failed insert.
		Assert::assertFalse(
			$world->blobs->exists($attempt->storageKey),
			'the original blob survived a failed attachment insert',
		);
		Assert::assertFalse(
			$attempt->thumbnailKey !== '' && $world->blobs->exists($attempt->thumbnailKey),
			'the thumbnail blob survived a failed attachment insert',
		);
		Assert::assertFalse(
			$world->attachmentExists($attempt->id),
			'the attachment row survived a failed insert',
		);
		Assert::assertSame($before, $world->attachments->count());

		// The retry is a clean upload: one row, one blob, invariants hold.
		$world->apply($op, 0);
		Assert::assertSame($before + 1, $world->attachments->count());
		Assert::assertNotEmpty(
			array_filter($world->blobPaths(), static fn (string $path): bool => str_starts_with($path, 'media/')),
			'the retried upload left no blob behind',
		);
		$world->assertInvariants('media retry');
	}

	public function testPollVoteFailureRollsBackVoteAndCounters(): void
	{
		$world = SocialWriteWorld::pdo();
		$world->apply(
			new SocialWriteOp(
				SocialWriteOp::CREATE_POST,
				'carol',
				null,
				null,
				Visibility::Public,
				'seed poll target',
				true,
			),
			0,
		);

		$op = new SocialWriteOp(
			SocialWriteOp::VOTE_POLL,
			'alice',
			'poll',
			null,
			null,
			null,
			false,
			false,
			[1],
		);

		$before = $world->snapshot();
		$failures = 0;
		$completed = false;

		// The vote is one insert plus two counter updates inside a single
		// transaction. Failing each write ordinal must leave neither the
		// vote row nor a half-advanced counter behind; the first ordinal
		// past the last statement is the retry that completes the vote.
		for ($execute = 1; $execute <= 6; $execute++) {
			$world->expectStatementFailureAt($execute);

			try {
				$world->apply($op, 1);
				$completed = true;
			} catch (DatabaseException $exception) {
				if (!str_contains($exception->getMessage(), 'injected connection failure')) {
					throw $exception;
				}

				$failures++;
				Assert::assertSame(
					$before,
					$world->snapshot(),
					'execute ' . $execute . ' left a partial poll vote',
				);
				$world->assertInvariants('after injected vote failure at execute ' . $execute);

				continue;
			}

			break;
		}

		Assert::assertTrue(
			$completed,
			'the poll vote used more statements than the probe covers',
		);
		Assert::assertGreaterThan(
			0,
			$failures,
			'the statement probe never fired inside the vote transaction',
		);

		$world->expectStatementFailureAt(null);
		$world->assertInvariants('after poll vote retry');

		$afterVote = $world->snapshot();
		$world->apply($op, 1);
		Assert::assertSame(
			$afterVote,
			$world->snapshot(),
			'a repeated poll vote was not idempotent',
		);
		$world->assertInvariants('after repeated poll vote');
	}

	private static function context(int $seed, int $index, SocialWriteOp $op): string
	{
		return 'seed ' . $seed . ' op ' . $index . ' (' . $op->describe() . ')';
	}

	/** @return list<SocialWriteOp> */
	private static function generateOps(int $seed): array
	{
		$rng = new SeededRandom($seed);
		$users = SocialWriteWorld::USERS;
		$ops = [];

		$add = function (string $kind, ?string $userId = null, ?string $target = null, ?string $aux = null,
			?Visibility $visibility = null, ?string $content = null, bool $poll = false,
			bool $attach = false, ?array $positions = null) use (&$ops, $rng, $users, $seed): void {
			$ops[] = new SocialWriteOp(
				kind: $kind,
				userId: $userId ?? $users[$rng->next(count($users))],
				targetId: $target,
				aux: $aux,
				visibility: $visibility,
				content: $content,
				withPoll: $poll,
				withAttachment: $attach,
				positions: $positions,
			);
		};

		$visibility = function () use ($rng): ?Visibility {
			return match ($rng->next(100)) {
				0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19,
				20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 37, 38, 39,
				40, 41, 42, 43, 44, 45, 46, 47, 48, 49 => Visibility::Public,
				50, 51, 52, 53, 54, 55, 56, 57, 58, 59, 60, 61, 62 => Visibility::Unlisted,
				63, 64, 65, 66, 67, 68, 69, 70, 71, 72, 73, 74, 75, 76, 77, 78, 79 => Visibility::Followers,
				default => Visibility::Direct,
			};
		};

		// A deterministic opening that exercises every write kind once,
		// ordered so dependent writes find their targets.
		$add(SocialWriteOp::CREATE_POST, 'alice', null, null, Visibility::Public, 'seed ' . $seed . ' post 0');
		$add(SocialWriteOp::UPLOAD_MEDIA, 'bob');
		$add(SocialWriteOp::CREATE_POST, 'bob', null, null, Visibility::Unlisted, 'seed ' . $seed . ' post 1', false, true);
		$add(SocialWriteOp::CREATE_POST, 'carol', null, null, Visibility::Public, 'seed ' . $seed . ' poll post', true);
		$add(SocialWriteOp::EDIT_POST, 'alice', 'self', null, null, 'seed ' . $seed . ' edited');
		$add(SocialWriteOp::FOLLOW_REMOTE, 'alice', 'actor:any');
		$add(SocialWriteOp::LIKE_REMOTE, 'bob', null, 'remote:any');
		$add(SocialWriteOp::BOOST_REMOTE, 'carol', null, 'remote:1');
		$add(SocialWriteOp::FAVOURITE, 'bob', 'any');
		$add(SocialWriteOp::VOTE_POLL, 'alice', 'poll', null, null, null, false, false, [$rng->next(3)]);
		$add(SocialWriteOp::BOOST_LOCAL, 'alice', 'any');
		$add(SocialWriteOp::FOLLOW_LOCAL, 'bob');
		$add(SocialWriteOp::CREATE_POST, 'carol', 'reply', null, Visibility::Direct, 'seed ' . $seed . ' direct reply');
		$add(SocialWriteOp::UNFOLLOW_REMOTE, 'alice', 'actor:any');
		$add(SocialWriteOp::UNLIKE_REMOTE, 'bob', null, 'remote:any');
		$add(SocialWriteOp::UNBOOST_REMOTE, 'carol', null, 'remote:any');
		$add(SocialWriteOp::UNFAVOURITE, 'bob', 'any');
		$add(SocialWriteOp::DELETE_POST, 'carol', 'self');
		$add(SocialWriteOp::UNBOOST_LOCAL, 'alice', 'any');
		$add(SocialWriteOp::UNFOLLOW_LOCAL, 'bob');
		$add(SocialWriteOp::DISCARD_MEDIA, 'bob', 'attachment:any');
		$add(SocialWriteOp::CREATE_POST, 'alice', null, null, Visibility::Followers, 'seed ' . $seed . ' followers post');

		// A seeded tail: weighted kinds, randomized actors and targets.
		$pool = [
			SocialWriteOp::CREATE_POST, SocialWriteOp::CREATE_POST, SocialWriteOp::CREATE_POST,
			SocialWriteOp::CREATE_POST, SocialWriteOp::EDIT_POST, SocialWriteOp::EDIT_POST,
			SocialWriteOp::DELETE_POST, SocialWriteOp::FOLLOW_REMOTE, SocialWriteOp::FOLLOW_REMOTE,
			SocialWriteOp::UNFOLLOW_REMOTE, SocialWriteOp::LIKE_REMOTE, SocialWriteOp::LIKE_REMOTE,
			SocialWriteOp::UNLIKE_REMOTE, SocialWriteOp::BOOST_REMOTE, SocialWriteOp::UNBOOST_REMOTE,
			SocialWriteOp::BOOST_LOCAL, SocialWriteOp::UNBOOST_LOCAL, SocialWriteOp::FAVOURITE,
			SocialWriteOp::FAVOURITE, SocialWriteOp::UNFAVOURITE, SocialWriteOp::VOTE_POLL,
			SocialWriteOp::UPLOAD_MEDIA, SocialWriteOp::DISCARD_MEDIA,
			SocialWriteOp::FOLLOW_LOCAL, SocialWriteOp::UNFOLLOW_LOCAL,
		];

		for ($i = count($ops); $i < self::OP_COUNT; $i++) {
			$kind = $pool[$rng->next(count($pool))];
			$userId = $users[$rng->next(count($users))];

			$target = match (true) {
				in_array($kind, [
					SocialWriteOp::EDIT_POST, SocialWriteOp::DELETE_POST,
					SocialWriteOp::BOOST_LOCAL, SocialWriteOp::UNBOOST_LOCAL,
					SocialWriteOp::FAVOURITE, SocialWriteOp::UNFAVOURITE,
				], true) => ['self', 'any', 'other', 'none'][$rng->next(4)],
				in_array($kind, [SocialWriteOp::FOLLOW_REMOTE, SocialWriteOp::UNFOLLOW_REMOTE], true) => 'actor:any',
				$kind === SocialWriteOp::DISCARD_MEDIA => 'attachment:any',
				$kind === SocialWriteOp::CREATE_POST && $rng->chance(30) => 'reply',
				default => null,
			};

			$aux = in_array($kind, [
				SocialWriteOp::LIKE_REMOTE, SocialWriteOp::UNLIKE_REMOTE,
				SocialWriteOp::BOOST_REMOTE, SocialWriteOp::UNBOOST_REMOTE,
			], true) ? ($rng->chance(50) ? 'remote:any' : 'remote:' . $rng->next(4)) : null;

			$add(
				kind: $kind,
				userId: $userId,
				target: $target,
				aux: $aux,
				visibility: in_array($kind, [SocialWriteOp::CREATE_POST, SocialWriteOp::EDIT_POST], true)
					&& $rng->chance(60) ? $visibility() : null,
				content: $kind === SocialWriteOp::CREATE_POST || $kind === SocialWriteOp::EDIT_POST
					? 'seed ' . $seed . ' op ' . $i . ' ' . $rng->next(1000) : null,
				poll: $kind === SocialWriteOp::CREATE_POST && $rng->chance(25),
				attach: $kind === SocialWriteOp::CREATE_POST && $rng->chance(20),
				positions: $kind === SocialWriteOp::VOTE_POLL ? [$rng->next(3)] : null,
			);
		}

		return $ops;
	}
}
