<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InMemoryRemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Service\Federation\RemoteEngagementTotalsRefresher;
use AlohaSocial\Core\Service\Federation\RemoteFetcher;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\TestCase;

/**
 * The off-path refresh of peer-reported engagement totals.
 *
 * The refresher is the only place that asks a peer for its like/share
 * totals; status reads only ever look the cached answer up. A failed fetch
 * stores nothing so a later pass may retry, while a successful answer is
 * cached even when it reports no totals.
 */
final class RemoteEngagementTotalsRefresherTest extends TestCase
{
	private const NOW = '2026-11-29T10:00:00Z';

	private const OBJECT = 'https://peer.example/statuses/42';

	private FakeHttpClient $http;

	private InMemoryRemoteEngagementTotalsStore $totals;

	protected function setUp(): void
	{
		$this->http = new FakeHttpClient();
		$this->totals = new InMemoryRemoteEngagementTotalsStore();
	}

	public function testARefreshStoresTheReportedTotals(): void
	{
		$this->http->queueResponse(new HttpResponse(200, [], (string) json_encode([
			'id' => self::OBJECT,
			'type' => 'Note',
			'like' => ['type' => 'Collection', 'totalItems' => 7],
			'shares' => ['type' => 'Collection', 'totalItems' => 3],
		])));

		$refresher = $this->refresher();

		self::assertTrue($refresher->refresh($this->post()));

		$stored = $this->totals->find(self::OBJECT);
		self::assertNotNull($stored);
		self::assertSame(7, $stored->likes);
		self::assertSame(3, $stored->boosts);
		self::assertSame(Time::format(Time::parse(self::NOW)), Time::format($stored->fetchedAt));

		self::assertCount(1, $this->http->requests);
		self::assertSame(self::OBJECT, $this->http->requests[0]['url']);
	}

	public function testAMissingTotalStaysUnknown(): void
	{
		$this->http->queueResponse(new HttpResponse(200, [], (string) json_encode([
			'id' => self::OBJECT,
			'type' => 'Note',
			'like' => ['type' => 'Collection', 'totalItems' => 7],
		])));

		$refresher = $this->refresher();

		self::assertTrue($refresher->refresh($this->post()));

		$stored = $this->totals->find(self::OBJECT);
		self::assertNotNull($stored);
		self::assertSame(7, $stored->likes);
		self::assertNull($stored->boosts);
	}

	public function testAnAnswerWithoutTotalsIsStillACachedAnswer(): void
	{
		$this->http->queueResponse(new HttpResponse(200, [], (string) json_encode([
			'id' => self::OBJECT,
			'type' => 'Note',
		])));

		$refresher = $this->refresher();

		self::assertTrue($refresher->refresh($this->post()));

		$stored = $this->totals->find(self::OBJECT);
		self::assertNotNull($stored);
		self::assertNull($stored->likes);
		self::assertNull($stored->boosts);
	}

	public function testAnOutOfRangeTotalIsUnknownNotStored(): void
	{
		$this->http->queueResponse(new HttpResponse(200, [], (string) json_encode([
			'id' => self::OBJECT,
			'type' => 'Note',
			'like' => ['type' => 'Collection', 'totalItems' => -4],
			'shares' => ['type' => 'Collection', 'totalItems' => 9007199254740993],
		])));

		$refresher = $this->refresher();

		self::assertTrue($refresher->refresh($this->post()));

		$stored = $this->totals->find(self::OBJECT);
		self::assertNotNull($stored);
		self::assertNull($stored->likes);
		self::assertNull($stored->boosts);
	}

	public function testAFailedFetchStoresNothing(): void
	{
		$this->http->queueResponse(new HttpResponse(404));

		$refresher = $this->refresher();

		self::assertFalse($refresher->refresh($this->post()));
		self::assertNull($this->totals->find(self::OBJECT));
	}

	public function testADocumentForAnotherObjectStoresNothing(): void
	{
		$this->http->queueResponse(new HttpResponse(200, [], (string) json_encode([
			'id' => 'https://peer.example/statuses/43',
			'type' => 'Note',
			'like' => ['type' => 'Collection', 'totalItems' => 7],
			'shares' => ['type' => 'Collection', 'totalItems' => 3],
		])));

		$refresher = $this->refresher();

		self::assertFalse($refresher->refresh($this->post()));
		self::assertNull($this->totals->find(self::OBJECT));
		self::assertNull($this->totals->find('https://peer.example/statuses/43'));
	}

	public function testAMalformedBodyStoresNothing(): void
	{
		$this->http->queueResponse(new HttpResponse(200, [], 'not json'));

		$refresher = $this->refresher();

		self::assertFalse($refresher->refresh($this->post()));
		self::assertNull($this->totals->find(self::OBJECT));
	}

	public function testABoostIsNeverFetched(): void
	{
		$refresher = $this->refresher();

		self::assertFalse($refresher->refresh(new RemotePost(
			activityId: 'https://peer.example/activities/boost-1',
			objectId: self::OBJECT,
			actorId: 'https://peer.example/@fan',
			kind: RemotePostKind::Boost,
			content: '',
			contentWarning: null,
			publishedAt: Time::parse(self::NOW),
			audience: Visibility::Public,
		)));

		self::assertCount(0, $this->http->requests);
	}

	public function testAFollowersOnlyPostIsNeverFetched(): void
	{
		$refresher = $this->refresher();

		self::assertFalse($refresher->refresh(new RemotePost(
			activityId: 'https://peer.example/activities/create-1',
			objectId: self::OBJECT,
			actorId: 'https://peer.example/@author',
			kind: RemotePostKind::Post,
			content: '',
			contentWarning: null,
			publishedAt: Time::parse(self::NOW),
			audience: Visibility::Followers,
		)));

		self::assertCount(0, $this->http->requests);
	}

	public function testAnUnverifiedAudienceIsNeverFetched(): void
	{
		$refresher = $this->refresher();

		self::assertFalse($refresher->refresh(new RemotePost(
			activityId: 'https://peer.example/activities/create-1',
			objectId: self::OBJECT,
			actorId: 'https://peer.example/@author',
			kind: RemotePostKind::Post,
			content: '',
			contentWarning: null,
			publishedAt: Time::parse(self::NOW),
		)));

		self::assertCount(0, $this->http->requests);
	}

	private function post(): RemotePost
	{
		return new RemotePost(
			activityId: 'https://peer.example/activities/create-1',
			objectId: self::OBJECT,
			actorId: 'https://peer.example/@author',
			kind: RemotePostKind::Post,
			content: 'hello',
			contentWarning: null,
			publishedAt: Time::parse(self::NOW),
			audience: Visibility::Public,
		);
	}

	private function refresher(): RemoteEngagementTotalsRefresher
	{
		return new RemoteEngagementTotalsRefresher(
			$this->totals,
			new RemoteFetcher(
				$this->http,
				new TestHostResolver(['peer.example' => ['93.184.216.34']]),
			),
			new FrozenClock(Time::parse(self::NOW)),
		);
	}
}
