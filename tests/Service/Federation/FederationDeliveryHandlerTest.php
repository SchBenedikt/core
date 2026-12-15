<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InMemoryInteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InteractionDelivery;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryState;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Jobs\TerminalJobException;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\Federation\DeliveryFailedException;
use AlohaSocial\Core\Service\Federation\DeliveryRejectedException;
use AlohaSocial\Core\Service\Federation\FederationDeliveryHandler;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\Federation\InvalidJobPayloadException;
use AlohaSocial\Core\Service\Federation\OutboundInteractionGuard;
use AlohaSocial\Core\Service\Federation\OutboundPolicyGuard;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FederationDeliveryHandlerTest extends TestCase
{
	private const INBOX = 'https://remote.example/users/bob/inbox';

	private const KEY_ID = 'https://social.example/@alice#main-key';

	private FakeHttpClient $http;

	private FederationDeliveryHandler $handler;

	protected function setUp(): void
	{
		$this->http = new FakeHttpClient();
		$this->handler = new FederationDeliveryHandler(
			$this->http,
			RsaKeyPair::generate(),
			new FrozenClock(Time::parse('2026-11-13T12:00:00Z')),
			new FederationTargetGuard(new TestHostResolver([
				'remote.example' => ['93.184.216.34'],
				'private.example' => ['10.0.0.5'],
			])),
		);
	}

	public function testAnUnpinnableTargetIsTerminalWithoutARequest(): void
	{
		// A resolver-backed guard that yields no usable address leaves
		// nothing to pin: the guard refuses the destination
		// (RemoteFetchException) before any request, instead of falling
		// back to an unchecked, unbounded send.
		$handler = new FederationDeliveryHandler(
			$this->http,
			RsaKeyPair::generate(),
			new FrozenClock(Time::parse('2026-11-13T12:00:00Z')),
			new FederationTargetGuard(new TestHostResolver(['remote.example' => []])),
		);

		try {
			$handler->deliver(self::INBOX, ['type' => 'Follow'], self::KEY_ID);
			self::fail('An unpinnable inbox was delivered.');
		} catch (\AlohaSocial\Core\Service\Federation\RemoteFetchException $exception) {
			self::assertSame('dns_failed', $exception->reason);
			self::assertSame([], $this->http->requests);
		}
	}

	public function testAPublicTargetIsSignedAndSent(): void
	{
		$this->handler->deliver(self::INBOX, ['type' => 'Follow'], self::KEY_ID);

		self::assertCount(1, $this->http->requests);
		self::assertSame('POST', $this->http->requests[0]['method']);
		self::assertSame(self::INBOX, $this->http->requests[0]['url']);
		self::assertArrayHasKey('Signature', $this->http->requests[0]['headers']);
	}

	public function testAPrivateTargetIsRefusedBeforeTheRequest(): void
	{
		try {
			$this->handler->deliver('https://private.example/inbox', ['type' => 'Follow'], self::KEY_ID);
			self::fail('A private target must not be delivered.');
		} catch (RemoteFetchException $exception) {
			self::assertSame('ssrf_blocked', $exception->reason);
		}

		self::assertSame([], $this->http->requests);
	}

	/**
	 * @return iterable<string, array{int}>
	 */
	public static function retryableStatuses(): iterable
	{
		yield 'request timeout' => [408];
		yield 'too early' => [425];
		yield 'rate limited' => [429];
		yield 'server error' => [500];
		yield 'bad gateway' => [502];
		yield 'no real status' => [0];
	}

	#[DataProvider('retryableStatuses')]
	public function testARetryableAnswerFailsTheJobForAnotherAttempt(int $status): void
	{
		$this->http->queueResponse(new HttpResponse($status));

		try {
			$this->handler->deliver(self::INBOX, ['type' => 'Follow'], self::KEY_ID);
			self::fail('A retryable answer must fail the job.');
		} catch (DeliveryFailedException $exception) {
			self::assertSame($status, $exception->status);
		}
	}

	/**
	 * @return iterable<string, array{int}>
	 */
	public static function permanentStatuses(): iterable
	{
		yield 'moved permanently' => [301];
		yield 'bad request' => [400];
		yield 'unauthorized' => [401];
		yield 'forbidden' => [403];
		yield 'not found' => [404];
		yield 'gone' => [410];
		yield 'unprocessable' => [422];
	}

	#[DataProvider('permanentStatuses')]
	public function testAPermanentRefusalDeadLettersTheJob(int $status): void
	{
		$this->http->queueResponse(new HttpResponse($status));

		try {
			$this->handler->deliver(self::INBOX, ['type' => 'Follow'], self::KEY_ID);
			self::fail('A permanent refusal must not look retryable.');
		} catch (DeliveryRejectedException $exception) {
			self::assertInstanceOf(TerminalJobException::class, $exception);
			self::assertSame($status, $exception->status);
			self::assertSame('delivery_rejected', $exception->errorCode());
		}
	}

	public function testARateLimitCarriesThePeersRetryAfter(): void
	{
		$this->http->queueResponse(new HttpResponse(429, ['retry-after' => '120']));

		try {
			$this->handler->deliver(self::INBOX, ['type' => 'Follow'], self::KEY_ID);
			self::fail('A 429 must fail the job for another attempt.');
		} catch (DeliveryFailedException $exception) {
			self::assertSame(429, $exception->status);
			self::assertSame(120, $exception->retryAfterSeconds());
		}
	}

	public function testAnHttpDateRetryAfterIsConvertedToSeconds(): void
	{
		// The frozen clock sits at 2026-11-13T12:00:00Z; the peer asks for
		// 12:05:00 the same day.
		$this->http->queueResponse(new HttpResponse(
			503,
			['retry-after' => 'Fri, 13 Nov 2026 12:05:00 GMT'],
		));

		try {
			$this->handler->deliver(self::INBOX, ['type' => 'Follow'], self::KEY_ID);
			self::fail('A 503 must fail the job for another attempt.');
		} catch (DeliveryFailedException $exception) {
			self::assertSame(300, $exception->retryAfterSeconds());
		}
	}

	public function testAResponseWithoutRetryAfterReportsNoDelay(): void
	{
		$this->http->queueResponse(new HttpResponse(500));

		try {
			$this->handler->deliver(self::INBOX, ['type' => 'Follow'], self::KEY_ID);
			self::fail('A 500 must fail the job for another attempt.');
		} catch (DeliveryFailedException $exception) {
			self::assertSame(0, $exception->retryAfterSeconds());
		}
	}

	public function testACurrentGuardedJobIsDelivered(): void
	{
		$handler = new FederationDeliveryHandler(
			$this->http,
			RsaKeyPair::generate(),
			new FrozenClock(Time::parse('2026-11-13T12:00:00Z')),
			new FederationTargetGuard(new TestHostResolver(['remote.example' => ['93.184.216.34']])),
			new class implements OutboundInteractionGuard {
				public function isCurrent(array $descriptor): bool
				{
					return $descriptor['operation'] === 'add';
				}
			},
		);

		$handler->handle($this->deliveryJob(['operation' => 'add']));

		self::assertCount(1, $this->http->requests);
	}

	public function testAStaleGuardedJobCompletesWithoutASend(): void
	{
		$handler = new FederationDeliveryHandler(
			$this->http,
			RsaKeyPair::generate(),
			new FrozenClock(Time::parse('2026-11-13T12:00:00Z')),
			new FederationTargetGuard(new TestHostResolver(['remote.example' => ['93.184.216.34']])),
			new class implements OutboundInteractionGuard {
				public function isCurrent(array $descriptor): bool
				{
					return false;
				}
			},
		);

		$handler->handle($this->deliveryJob(['operation' => 'undo']));

		self::assertSame([], $this->http->requests);
	}

	public function testAGuardedJobWithoutAGuardIsTerminal(): void
	{
		$this->expectException(InvalidJobPayloadException::class);
		$this->handler->handle($this->deliveryJob(['operation' => 'add']));
	}

	public function testAMalformedGuardIsTerminal(): void
	{
		$handler = new FederationDeliveryHandler(
			$this->http,
			RsaKeyPair::generate(),
			new FrozenClock(Time::parse('2026-11-13T12:00:00Z')),
			new FederationTargetGuard(new TestHostResolver(['remote.example' => ['93.184.216.34']])),
			new class implements OutboundInteractionGuard {
				public function isCurrent(array $descriptor): bool
				{
					throw new InvalidJobPayloadException('bad descriptor');
				}
			},
		);

		$this->expectException(InvalidJobPayloadException::class);
		$handler->handle($this->deliveryJob(['operation' => 'add']));
	}

	public function testAPostGuardedJobUsesThePostGuard(): void
	{
		$handler = new FederationDeliveryHandler(
			$this->http,
			RsaKeyPair::generate(),
			new FrozenClock(Time::parse('2026-11-13T12:00:00Z')),
			new FederationTargetGuard(new TestHostResolver(['remote.example' => ['93.184.216.34']])),
			// The reaction guard would answer true; only the post guard —
			// selected by the payload's type — can veto the send.
			new class implements OutboundInteractionGuard {
				public function isCurrent(array $descriptor): bool
				{
					return true;
				}
			},
			new class implements OutboundInteractionGuard {
				public function isCurrent(array $descriptor): bool
				{
					return false;
				}
			},
		);

		$handler->handle(new Job(
			'job-2',
			JobType::FEDERATION_DELIVER,
			[
				'inbox' => self::INBOX,
				'activity' => ['type' => 'Create'],
				'key_id' => self::KEY_ID,
				'guard' => ['type' => 'post', 'post_id' => 'post-1', 'operation' => 'create', 'revision' => 1],
			],
			Time::parse('2026-11-13T12:00:00Z'),
		));

		// The stale post guard answered false: no request, and the reaction
		// guard was never consulted.
		self::assertSame([], $this->http->requests);
	}

	public function testAGuardRefusalIsTerminalOnTheQueuedPath(): void
	{
		try {
			$this->handler->handle(new Job(
				'job-ssrf',
				JobType::FEDERATION_DELIVER,
				[
					'inbox' => 'https://private.example/inbox',
					'activity' => ['type' => 'Create'],
					'key_id' => self::KEY_ID,
				],
				Time::parse('2026-11-13T12:00:00Z'),
			));
			self::fail('A guard-refused target must dead-letter, not retry.');
		} catch (InvalidJobPayloadException $exception) {
			self::assertInstanceOf(TerminalJobException::class, $exception);
		}

		self::assertSame([], $this->http->requests);
	}

	public function testAnUnknownGuardTypeIsTerminal(): void
	{
		$this->expectException(InvalidJobPayloadException::class);
		$this->handler->handle($this->deliveryJob(['type' => 'mystery']));
	}

	public function testAPolicyDropCompletesWithoutASendAndRecordsTheReason(): void
	{
		$deliveries = new InMemoryInteractionDeliveryRepository();
		$deliveries->record(new InteractionDelivery(
			jobId: 'job-1',
			subjectId: 'alice',
			actorId: 'https://remote.example/actors/bob',
			objectId: 'https://remote.example/posts/1',
			activityId: 'https://localhost:8080/users/alice/likes/1',
			activityType: 'Like',
			inbox: self::INBOX,
			host: 'remote.example',
			state: InteractionDeliveryState::Waiting,
			attempts: 0,
			lastError: null,
			createdAt: Time::parse('2026-11-13T12:00:00Z'),
			updatedAt: Time::parse('2026-11-13T12:00:00Z'),
		));

		$handler = new FederationDeliveryHandler(
			$this->http,
			RsaKeyPair::generate(),
			new FrozenClock(Time::parse('2026-11-13T12:00:00Z')),
			new FederationTargetGuard(new TestHostResolver(['remote.example' => ['93.184.216.34']])),
			policyGuard: new class implements OutboundPolicyGuard {
				public function dropReason(array $descriptor): ?string
				{
					return 'subject_blocked_actor';
				}
			},
			interactionDeliveries: $deliveries,
		);

		$job = new Job(
			'job-1',
			JobType::FEDERATION_DELIVER,
			[
				'inbox' => self::INBOX,
				'activity' => ['type' => 'Like'],
				'key_id' => self::KEY_ID,
				'policy' => ['subject_id' => 'alice', 'actor_id' => 'https://remote.example/actors/bob'],
			],
			Time::parse('2026-11-13T12:00:00Z'),
		);
		$handler->handle($job);

		self::assertSame([], $this->http->requests);
		$dropped = $deliveries->findByJobId('job-1');
		self::assertSame(InteractionDeliveryState::Dropped, $dropped?->state);
		self::assertSame('subject_blocked_actor', $dropped?->lastError);
	}

	public function testAClearPolicyStillDelivers(): void
	{
		$handler = new FederationDeliveryHandler(
			$this->http,
			RsaKeyPair::generate(),
			new FrozenClock(Time::parse('2026-11-13T12:00:00Z')),
			new FederationTargetGuard(new TestHostResolver(['remote.example' => ['93.184.216.34']])),
			policyGuard: new class implements OutboundPolicyGuard {
				public function dropReason(array $descriptor): ?string
				{
					return null;
				}
			},
		);

		$handler->handle(new Job(
			'job-1',
			JobType::FEDERATION_DELIVER,
			[
				'inbox' => self::INBOX,
				'activity' => ['type' => 'Like'],
				'key_id' => self::KEY_ID,
				'policy' => ['subject_id' => 'alice', 'actor_id' => 'https://remote.example/actors/bob'],
			],
			Time::parse('2026-11-13T12:00:00Z'),
		));

		self::assertCount(1, $this->http->requests);
	}

	public function testAPolicyGuardedJobWithoutAGuardIsTerminal(): void
	{
		$handler = new FederationDeliveryHandler(
			$this->http,
			RsaKeyPair::generate(),
			new FrozenClock(Time::parse('2026-11-13T12:00:00Z')),
			new FederationTargetGuard(new TestHostResolver(['remote.example' => ['93.184.216.34']])),
		);

		$this->expectException(InvalidJobPayloadException::class);
		$handler->handle(new Job(
			'job-1',
			JobType::FEDERATION_DELIVER,
			[
				'inbox' => self::INBOX,
				'activity' => ['type' => 'Like'],
				'key_id' => self::KEY_ID,
				'policy' => ['subject_id' => 'alice', 'actor_id' => 'https://remote.example/actors/bob'],
			],
			Time::parse('2026-11-13T12:00:00Z'),
		));
	}

	/**
	 * @param array<string, mixed> $guard
	 */
	private function deliveryJob(array $guard): Job
	{
		return new Job(
			'job-1',
			JobType::FEDERATION_DELIVER,
			[
				'inbox' => self::INBOX,
				'activity' => ['type' => 'Like'],
				'key_id' => self::KEY_ID,
				'guard' => $guard,
			],
			Time::parse('2026-11-13T12:00:00Z'),
		);
	}
}
