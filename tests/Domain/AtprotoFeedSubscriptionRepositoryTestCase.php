<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscription;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both subscription repositories must satisfy: rows are
 * owner-scoped, keyed by the linked identity's DID and the generator URI,
 * and listed pinned-first then newest-first.
 */
abstract class AtprotoFeedSubscriptionRepositoryTestCase extends TestCase
{
	abstract protected function repository(): AtprotoFeedSubscriptionRepository;

	public function testSubscriptionsAreScopedPinnedAndOrdered(): void
	{
		$repository = $this->repository();
		$repository->save($this->subscription('alice', 'did:plc:a1', 'at://did:plc:x/app.bsky.feed.generator/one', '2026-11-11T10:00:00Z'));
		$repository->save($this->subscription('alice', 'did:plc:a1', 'at://did:plc:x/app.bsky.feed.generator/two', '2026-11-11T10:02:00Z', pinned: true));
		$repository->save($this->subscription('alice', 'did:plc:a2', 'at://did:plc:x/app.bsky.feed.generator/three', '2026-11-11T10:01:00Z'));
		$repository->save($this->subscription('bob', 'did:plc:b1', 'at://did:plc:x/app.bsky.feed.generator/bob', '2026-11-11T10:03:00Z'));

		$all = $repository->subscriptions('alice');
		self::assertSame(
			['two', 'three', 'one'],
			array_map(fn (AtprotoFeedSubscription $s): string => $this->rkey($s->feedUri), $all),
		);
		self::assertTrue($all[0]->pinned);

		$first = $repository->subscriptions('alice', 'did:plc:a1');
		self::assertSame(['two', 'one'], array_map(fn (AtprotoFeedSubscription $s): string => $this->rkey($s->feedUri), $first));

		self::assertCount(1, $repository->subscriptions('bob'));
		self::assertSame([], $repository->subscriptions('carol'));
	}

	public function testFindSaveAndDeleteRoundTrip(): void
	{
		$repository = $this->repository();
		$uri = 'at://did:plc:x/app.bsky.feed.generator/hot';

		self::assertNull($repository->find('alice', 'did:plc:a1', $uri));

		$repository->save($this->subscription('alice', 'did:plc:a1', $uri, '2026-11-11T10:00:00Z', name: 'Hot'));
		$found = $repository->find('alice', 'did:plc:a1', $uri);
		self::assertNotNull($found);
		self::assertSame('Hot', $found->name);
		self::assertSame('did:plc:x', $found->creatorDid);

		// Saving again refreshes the snapshot but keeps the identity key.
		$repository->save($this->subscription('alice', 'did:plc:a1', $uri, '2026-11-11T11:00:00Z', name: 'Hotter', pinned: true));
		$updated = $repository->find('alice', 'did:plc:a1', $uri);
		self::assertNotNull($updated);
		self::assertSame('Hotter', $updated->name);
		self::assertTrue($updated->pinned);
		self::assertSame('2026-11-11T11:00:00Z', Time::format($updated->createdAt));

		$repository->delete('alice', 'did:plc:a1', $uri);
		self::assertNull($repository->find('alice', 'did:plc:a1', $uri));
	}

	public function testDeleteWithoutAnIdentityClearsEveryLinkedIdentity(): void
	{
		$repository = $this->repository();
		$uri = 'at://did:plc:x/app.bsky.feed.generator/hot';
		$repository->save($this->subscription('alice', 'did:plc:a1', $uri, '2026-11-11T10:00:00Z'));
		$repository->save($this->subscription('alice', 'did:plc:a2', $uri, '2026-11-11T10:01:00Z'));

		$repository->delete('alice', 'did:plc:a1', $uri);
		self::assertNull($repository->find('alice', 'did:plc:a1', $uri));
		self::assertNotNull($repository->find('alice', 'did:plc:a2', $uri));

		$repository->delete('alice', null, $uri);
		self::assertSame([], $repository->subscriptions('alice'));
	}

	private function subscription(
		string $userId,
		string $accountDid,
		string $feedUri,
		string $createdAt,
		?string $name = null,
		bool $pinned = false,
	): AtprotoFeedSubscription {
		return new AtprotoFeedSubscription(
			userId: $userId,
			accountDid: $accountDid,
			feedUri: $feedUri,
			cid: 'bafy-' . $this->rkey($feedUri),
			name: $name,
			description: null,
			avatar: null,
			creatorHandle: 'x.test',
			creatorDid: 'did:plc:x',
			pinned: $pinned,
			createdAt: Time::parse($createdAt),
		);
	}

	private function rkey(string $feedUri): string
	{
		$parts = explode('/', $feedUri);

		return (string) ($parts[4] ?? $feedUri);
	}
}
