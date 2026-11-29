<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InMemoryRemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Search\RemoteActorProfile;
use AlohaSocial\Core\Domain\Search\RemoteActorSearch;
use AlohaSocial\Core\Domain\Search\RemoteHandle;
use AlohaSocial\Core\Domain\Search\RemoteSearchException;
use AlohaSocial\Core\Service\Federation\RemoteFollowIntentService;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * A FEP-3b86 follow intent is a confirmation prompt, never an action: the
 * service resolves who would be followed and validates the redirect, and
 * nothing here stores an edge or queues a delivery.
 */
final class RemoteFollowIntentServiceTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private function service(?RemoteActorSearch $search = null, ?InMemoryRemoteActorFetcher $actors = null): RemoteFollowIntentService
	{
		return new RemoteFollowIntentService($actors, $search);
	}

	public function testAnAcctIntentResolvesTheActorForConfirmation(): void
	{
		$search = new class implements RemoteActorSearch {
			public function lookup(RemoteHandle $handle): ?RemoteActorProfile
			{
				return new RemoteActorProfile(
					actorId: 'https://remote.example/users/bob',
					handle: $handle->normalized(),
					displayName: 'Bob',
					summary: '',
					avatarUrl: null,
					headerUrl: null,
					aliases: [],
					fetchedAt: Time::parse('2026-11-11T12:00:00Z'),
				);
			}
		};

		$intent = $this->service($search)->inspect('acct:bob@remote.example', '/timeline');

		self::assertNotNull($intent);
		self::assertSame('https://remote.example/users/bob', $intent->actorId);
		self::assertSame('Bob', $intent->displayName);
		self::assertSame('bob@remote.example', $intent->handle);
		self::assertSame('/timeline', $intent->nextUrl);
	}

	public function testABareHandleResolvesLikeAnAcctUri(): void
	{
		$search = new class implements RemoteActorSearch {
			public function lookup(RemoteHandle $handle): ?RemoteActorProfile
			{
				return new RemoteActorProfile(
					actorId: 'https://remote.example/users/bob',
					handle: $handle->normalized(),
					displayName: 'Bob',
					summary: '',
					avatarUrl: null,
					headerUrl: null,
					aliases: [],
					fetchedAt: Time::parse('2026-11-11T12:00:00Z'),
				);
			}
		};

		$intent = $this->service($search)->inspect('@bob@remote.example');

		self::assertNotNull($intent);
		self::assertSame('https://remote.example/users/bob', $intent->actorId);
	}

	public function testAnActorUrlResolvesThroughTheActorFetcher(): void
	{
		$actors = (new InMemoryRemoteActorFetcher())->with(new RemoteActor(
			self::ACTOR,
			self::ACTOR . '#main-key',
			'https://remote.example/users/bob/inbox',
			'pem',
		));

		$intent = $this->service(null, $actors)->inspect(self::ACTOR);

		self::assertNotNull($intent);
		self::assertSame(self::ACTOR, $intent->actorId);
		self::assertNull($intent->displayName);
	}

	public function testAnUnknownActorAnswersNull(): void
	{
		$search = new class implements RemoteActorSearch {
			public function lookup(RemoteHandle $handle): ?RemoteActorProfile
			{
				return null;
			}
		};

		self::assertNull($this->service($search)->inspect('acct:nobody@remote.example'));
		self::assertNull($this->service(null, new InMemoryRemoteActorFetcher())->inspect(self::ACTOR));
	}

	public function testAFailedLookupAnswersNull(): void
	{
		$search = new class implements RemoteActorSearch {
			public function lookup(RemoteHandle $handle): ?RemoteActorProfile
			{
				throw new RemoteSearchException('webfinger_timeout', 'The remote lookup timed out.');
			}
		};

		self::assertNull($this->service($search)->inspect('acct:bob@remote.example'));
	}

	public function testAnUnparseableResourceAnswersNull(): void
	{
		$service = $this->service();

		foreach (['', '   ', 'not a handle', 'javascript:alert(1)', 'acct:', 'acct:@host'] as $resource) {
			self::assertNull($service->inspect($resource), 'Resource: ' . $resource);
		}
	}

	public function testAnUnsafeRedirectIsDropped(): void
	{
		$actors = (new InMemoryRemoteActorFetcher())->with(new RemoteActor(
			self::ACTOR,
			self::ACTOR . '#main-key',
			'https://remote.example/users/bob/inbox',
			'pem',
		));
		$service = $this->service(null, $actors);

		foreach (['javascript:alert(1)', '//evil.example/path', 'timeline', 'ftp://x', 'https://'] as $next) {
			$intent = $service->inspect(self::ACTOR, $next);
			self::assertNotNull($intent);
			self::assertNull($intent->nextUrl, 'Next: ' . $next);
		}
	}

	public function testASafeRedirectSurvives(): void
	{
		$actors = (new InMemoryRemoteActorFetcher())->with(new RemoteActor(
			self::ACTOR,
			self::ACTOR . '#main-key',
			'https://remote.example/users/bob/inbox',
			'pem',
		));

		$intent = $this->service(null, $actors)->inspect(self::ACTOR, 'https://social.example/@bob');

		self::assertSame('https://social.example/@bob', $intent?->nextUrl);
	}

	public function testTheIntentMutatesNothing(): void
	{
		// The service holds no repositories at all: resolving an intent cannot
		// create a follow edge, queue a delivery or write a notification. The
		// confirmation itself is the signed-in follow API's job.
		$search = new class implements RemoteActorSearch {
			public function lookup(RemoteHandle $handle): ?RemoteActorProfile
			{
				return new RemoteActorProfile(
					actorId: 'https://remote.example/users/bob',
					handle: $handle->normalized(),
					displayName: 'Bob',
					summary: '',
					avatarUrl: null,
					headerUrl: null,
					aliases: [],
					fetchedAt: Time::parse('2026-11-11T12:00:00Z'),
				);
			}
		};

		$intent = $this->service($search)->inspect('acct:bob@remote.example');

		self::assertNotNull($intent);
		self::assertSame('https://remote.example/users/bob', $intent->actorId);
		self::assertNull($intent->nextUrl);
	}
}
