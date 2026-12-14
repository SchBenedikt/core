<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\BlockedActorPolicy;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteObjectTombstoneStore;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Service\Federation\RemoteBackfillException;
use AlohaSocial\Core\Service\Federation\RemoteOutboxBackfill;
use AlohaSocial\Core\Service\Federation\RemotePostFactory;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\TestCase;

final class RemoteOutboxBackfillTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const OUTBOX = 'https://remote.example/users/bob/outbox';

	private FakeHttpClient $http;

	private InMemoryRemotePostRepository $posts;

	private InMemoryFollowingRepository $following;

	private RemoteOutboxBackfill $backfill;

	protected function setUp(): void
	{
		$this->http = new FakeHttpClient();
		$this->posts = new InMemoryRemotePostRepository();
		$this->following = new InMemoryFollowingRepository();
		$this->following->insert(new FollowedActor(
			'f1',
			'alice',
			self::ACTOR,
			'https://remote.example/users/bob/inbox',
			Time::parse('2026-11-11T09:00:00Z'),
		));

		$clock = new FrozenClock(Time::parse('2026-11-11T12:00:00Z'));
		$this->backfill = new RemoteOutboxBackfill(
			$this->http,
			new TestHostResolver([
				'remote.example' => ['93.184.216.34'],
				'other.example' => ['93.184.216.35'],
			]),
			$this->posts,
			new RemotePostFactory($clock),
			$this->following,
		);
	}

	public function testFollowsFirstThenNextPageAndDeduplicatesActivities(): void
	{
		$this->queue(['type' => 'OrderedCollection', 'first' => self::OUTBOX . '?page=1']);
		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-1', 'https://remote.example/notes/1', 'one'),
				$this->announce('https://remote.example/activities/announce-1', 'https://remote.example/notes/3', 'three'),
				$this->create('https://remote.example/activities/foreign', 'https://remote.example/notes/4', 'four', 'https://other.example/users/eve'),
				'not an object',
			],
			'next' => self::OUTBOX . '?page=2',
		]);
		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-2', 'https://remote.example/notes/2', 'two'),
				$this->create('https://remote.example/activities/create-1', 'https://remote.example/notes/1', 'one'),
			],
		]);

		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX);

		self::assertSame(3, $report->pages);
		self::assertSame(6, $report->items);
		self::assertSame(3, $report->stored);
		self::assertSame(1, $report->duplicates);
		self::assertSame(2, $report->skipped);
		self::assertSame([
			'pages' => 3,
			'items' => 6,
			'stored' => 3,
			'duplicates' => 1,
			'skipped' => 2,
		], $report->toArray());
		self::assertNotNull($this->posts->findByActivityId('https://remote.example/activities/create-2'));
	}

	public function testAnUnfollowedActorIsRefusedBeforeAnyFetch(): void
	{
		$service = new RemoteOutboxBackfill(
			$this->http,
			new TestHostResolver([
				'remote.example' => ['93.184.216.34'],
				'other.example' => ['93.184.216.35'],
			]),
			$this->posts,
			new RemotePostFactory(new FrozenClock(Time::parse('2026-11-11T12:00:00Z'))),
			new InMemoryFollowingRepository(),
		);

		try {
			$service->backfill(self::ACTOR, self::OUTBOX);
			self::fail('The unfollowed actor was accepted.');
		} catch (RemoteBackfillException $exception) {
			self::assertSame('not_followed', $exception->reason);
		}

		self::assertSame([], $this->http->requests);
	}

	public function testAnOutboxOnALinkLocalAddressIsRefusedBeforeAnyFetch(): void
	{
		// The outbox URL is peer-supplied: a followed actor whose host
		// resolves into a private or link-local range must never be fetched,
		// bounded or not. The guard refuses before the client sees a request.
		$evilActor = 'https://169.254.169.254/users/bob';
		$this->following->insert(new FollowedActor(
			'f2',
			'alice',
			$evilActor,
			'https://169.254.169.254/users/bob/inbox',
			Time::parse('2026-11-11T09:00:00Z'),
		));

		try {
			$this->backfill->backfill($evilActor, $evilActor . '/outbox');
			self::fail('A link-local outbox was accepted.');
		} catch (RemoteBackfillException $exception) {
			self::assertSame('fetch_failed', $exception->reason);
		}

		self::assertSame([], $this->http->requests);
	}

	public function testABlockedActorIsRefusedBeforeAnyFetch(): void
	{
		$service = new RemoteOutboxBackfill(
			$this->http,
			new TestHostResolver([
				'remote.example' => ['93.184.216.34'],
				'other.example' => ['93.184.216.35'],
			]),
			$this->posts,
			new RemotePostFactory(new FrozenClock(Time::parse('2026-11-11T12:00:00Z'))),
			$this->following,
			new class(self::ACTOR) implements BlockedActorPolicy {
				public function __construct(
					private readonly string $actorId,
				) {
				}

				public function isBlocked(string $actor): bool
				{
					return $actor === $this->actorId;
				}
			},
		);

		try {
			$service->backfill(self::ACTOR, self::OUTBOX);
			self::fail('The blocked actor was backfilled.');
		} catch (RemoteBackfillException $exception) {
			self::assertSame('blocked_actor', $exception->reason);
		}

		self::assertSame([], $this->http->requests);
	}

	public function testPaginationCannotLeaveTheOutboxOrigin(): void
	{
		$this->queue(['type' => 'OrderedCollection', 'first' => 'https://other.example/outbox?page=1']);

		try {
			$this->backfill->backfill(self::ACTOR, self::OUTBOX);
			self::fail('Cross-origin pagination was followed.');
		} catch (RemoteBackfillException $exception) {
			self::assertSame('pagination_scope', $exception->reason);
		}

		self::assertCount(1, $this->http->requests);
	}

	public function testTheItemLimitStopsInsideAPage(): void
	{
		$this->queue([
			'type' => 'OrderedCollection',
			'first' => [
				'type' => 'OrderedCollectionPage',
				'orderedItems' => [
					$this->create('https://remote.example/activities/create-1', 'https://remote.example/notes/1', 'one'),
					$this->create('https://remote.example/activities/create-2', 'https://remote.example/notes/2', 'two'),
					$this->create('https://remote.example/activities/create-3', 'https://remote.example/notes/3', 'three'),
				],
			],
		]);

		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX, maxPages: 10, maxItems: 2);

		self::assertSame(1, $report->pages);
		self::assertSame(2, $report->items);
		self::assertSame(2, $report->stored);
		self::assertNull($this->posts->findByActivityId('https://remote.example/activities/create-3'));
	}

	public function testAnAuthorTombstoneKeepsDeletedObjectsOutOfTheBackfill(): void
	{
		$tombstones = new InMemoryRemoteObjectTombstoneStore();
		$clock = new FrozenClock(Time::parse('2026-11-11T12:00:00Z'));
		$tombstones->record(
			self::ACTOR,
			'https://remote.example/notes/deleted',
			'https://remote.example/activities/delete-1',
			$clock->now(),
		);
		$service = new RemoteOutboxBackfill(
			$this->http,
			new TestHostResolver([
				'remote.example' => ['93.184.216.34'],
				'other.example' => ['93.184.216.35'],
			]),
			$this->posts,
			new RemotePostFactory($clock),
			$this->following,
			tombstones: $tombstones,
			clock: $clock,
		);

		$this->queue([
			'type' => 'OrderedCollection',
			'first' => [
				'type' => 'OrderedCollectionPage',
				'orderedItems' => [
					$this->create('https://remote.example/activities/create-deleted', 'https://remote.example/notes/deleted', 'deleted'),
					$this->create('https://remote.example/activities/create-live', 'https://remote.example/notes/live', 'live'),
				],
			],
		]);

		$report = $service->backfill(self::ACTOR, self::OUTBOX);

		self::assertSame(1, $report->stored);
		self::assertSame(1, $report->skipped);
		self::assertNull($this->posts->findByActivityId('https://remote.example/activities/create-deleted'));
		self::assertNotNull($this->posts->findByActivityId('https://remote.example/activities/create-live'));
	}

	public function testUriOnlyAndLinkEntriesAreResolvedAndIdVerified(): void
	{
		$this->queue([
			'type' => 'OrderedCollection',
			'first' => [
				'type' => 'OrderedCollectionPage',
				'id' => 'https://remote.example/users/bob/outbox?page=1',
				'orderedItems' => [
					'https://remote.example/activities/create-uri',
					['type' => 'Link', 'href' => 'https://remote.example/activities/announce-uri'],
					['id' => 'https://remote.example/activities/create-ref'],
				],
			],
		]);
		$this->queue($this->create('https://remote.example/activities/create-uri', 'https://remote.example/notes/u1', 'uri one'));
		$this->queue([
			'id' => 'https://remote.example/activities/announce-uri',
			'type' => 'Announce',
			'actor' => self::ACTOR,
			'published' => '2026-11-11T10:01:00Z',
			'object' => [
				'id' => 'https://remote.example/notes/u2',
				'type' => 'Note',
				'attributedTo' => self::ACTOR,
				'content' => 'uri two',
				'published' => '2026-11-11T10:01:00Z',
			],
		]);
		$this->queue($this->create('https://remote.example/activities/create-ref', 'https://remote.example/notes/u3', 'ref three'));

		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX);

		self::assertSame(3, $report->stored);
		self::assertSame(0, $report->skipped);
		self::assertNotNull($this->posts->findByActivityId('https://remote.example/activities/create-uri'));
		self::assertNotNull($this->posts->findByActivityId('https://remote.example/activities/announce-uri'));
		self::assertNotNull($this->posts->findByActivityId('https://remote.example/activities/create-ref'));
		self::assertSame([
			self::OUTBOX,
			'https://remote.example/activities/create-uri',
			'https://remote.example/activities/announce-uri',
			'https://remote.example/activities/create-ref',
		], array_map(
			static fn (array $request): string => $request['url'],
			$this->http->requests,
		));
	}

	public function testAReferenceWhoseFetchedIdDoesNotMatchIsSkipped(): void
	{
		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => ['https://remote.example/activities/create-x'],
		]);
		// The peer answers a different document than the one requested.
		$this->queue($this->create('https://remote.example/activities/other', 'https://remote.example/notes/9', 'nine'));

		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX);

		self::assertSame(1, $report->skipped);
		self::assertSame(0, $report->stored);
		self::assertNull($this->posts->findByActivityId('https://remote.example/activities/other'));
	}

	public function testAFailedReferenceIsIsolatedFromTheRestOfThePage(): void
	{
		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [
				'https://remote.example/activities/missing',
				$this->create('https://remote.example/activities/create-ok', 'https://remote.example/notes/ok', 'ok'),
			],
		]);
		$this->http->queueResponse(new HttpResponse(404, [], 'not found'));
		$this->queue($this->create('https://remote.example/activities/create-ok', 'https://remote.example/notes/ok', 'ok'));

		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX);

		self::assertSame(1, $report->stored);
		self::assertSame(1, $report->skipped);
		self::assertNotNull($this->posts->findByActivityId('https://remote.example/activities/create-ok'));
	}

	public function testMixedActivityTypesAreWalkedWithoutImportingThem(): void
	{
		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-1', 'https://remote.example/notes/1', 'one'),
				[
					'id' => 'https://remote.example/activities/update-1',
					'type' => 'Update',
					'actor' => self::ACTOR,
					'object' => ['id' => 'https://remote.example/notes/1'],
				],
				[
					'id' => 'https://remote.example/activities/delete-1',
					'type' => 'Delete',
					'actor' => self::ACTOR,
					'object' => 'https://remote.example/notes/old',
				],
				$this->announce('https://remote.example/activities/announce-1', 'https://remote.example/notes/2', 'two'),
				'https://remote.example/activities/delete-uri',
			],
		]);
		$this->queue([
			'id' => 'https://remote.example/activities/delete-uri',
			'type' => 'Delete',
			'actor' => self::ACTOR,
			'object' => 'https://remote.example/notes/older',
		]);

		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX);

		self::assertSame(2, $report->stored);
		self::assertSame(3, $report->skipped);
	}

	public function testRelativeNextResolvesAgainstThePageId(): void
	{
		$this->queue([
			'type' => 'OrderedCollection',
			'first' => 'https://remote.example/users/bob/outbox?page=1',
		]);
		$this->queue([
			'type' => 'OrderedCollectionPage',
			'id' => 'https://remote.example/users/bob/outbox?page=1',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-1', 'https://remote.example/notes/1', 'one'),
			],
			'next' => '?page=2',
		]);
		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-2', 'https://remote.example/notes/2', 'two'),
			],
		]);

		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX);

		self::assertSame(2, $report->stored);
		self::assertSame([
			self::OUTBOX,
			'https://remote.example/users/bob/outbox?page=1',
			'https://remote.example/users/bob/outbox?page=2',
		], array_map(
			static fn (array $request): string => $request['url'],
			$this->http->requests,
		));
	}

	public function testAnEmbeddedFirstPageSuppliesTheBaseForRelativeLinks(): void
	{
		$this->queue([
			'type' => 'OrderedCollection',
			'first' => [
				'type' => 'OrderedCollectionPage',
				'id' => 'https://remote.example/collections/bob-history',
				'orderedItems' => [
					$this->create('https://remote.example/activities/create-1', 'https://remote.example/notes/1', 'one'),
				],
				'next' => '?page=2',
			],
		]);
		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [
				$this->create('https://remote.example/activities/create-2', 'https://remote.example/notes/2', 'two'),
			],
		]);

		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX);

		self::assertSame(2, $report->stored);
		self::assertSame([
			self::OUTBOX,
			'https://remote.example/collections/bob-history?page=2',
		], array_map(
			static fn (array $request): string => $request['url'],
			$this->http->requests,
		));
	}

	public function testCollectionLinksCannotCarryCredentials(): void
	{
		$this->queue(['type' => 'OrderedCollection', 'first' => 'https://user:secret@remote.example/users/bob/outbox?page=1']);

		try {
			$this->backfill->backfill(self::ACTOR, self::OUTBOX);
			self::fail('A credentialed page link was followed.');
		} catch (RemoteBackfillException $exception) {
			self::assertSame('invalid_document', $exception->reason);
		}

		self::assertCount(1, $this->http->requests);
	}

	public function testACrossOriginReferenceIsNotFetched(): void
	{
		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => ['https://other.example/activities/create-1'],
		]);

		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX);

		self::assertSame(1, $report->skipped);
		self::assertSame(0, $report->stored);
		// Only the page itself was fetched; the foreign URI was never requested.
		self::assertCount(1, $this->http->requests);
	}

	public function testCreateObjectReferencesAreResolvedAndVerified(): void
	{
		$activity = $this->create('https://remote.example/activities/create-1', 'placeholder', 'one');
		$activity['object'] = 'https://remote.example/notes/9';
		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [$activity],
		]);
		$this->queue([
			'id' => 'https://remote.example/notes/9',
			'type' => 'Note',
			'attributedTo' => self::ACTOR,
			'content' => 'resolved note',
			'published' => '2026-11-11T10:00:00Z',
		]);

		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX);

		self::assertSame(1, $report->stored);
		$post = $this->posts->findByActivityId('https://remote.example/activities/create-1');
		self::assertNotNull($post);
		self::assertSame('https://remote.example/notes/9', $post->objectId);
		self::assertSame('resolved note', $post->content);
	}

	public function testAnAdvertisedFollowersCollectionIsHonouredAndAnUnknownOneFailsClosed(): void
	{
		$followersUrl = 'https://remote.example/users/bob/followers-list';
		$activity = $this->create(
			'https://remote.example/activities/create-f',
			'https://remote.example/notes/f',
			'followers only',
		);
		$activity['to'] = [$followersUrl];

		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [$activity],
		]);

		// Without the actor document the non-conventional collection matches
		// neither Public nor the conventional fallback, so the object is refused.
		$report = $this->backfill->backfill(self::ACTOR, self::OUTBOX);
		self::assertSame(0, $report->stored);
		self::assertSame(1, $report->skipped);

		$service = new RemoteOutboxBackfill(
			$this->http,
			new TestHostResolver([
				'remote.example' => ['93.184.216.34'],
				'other.example' => ['93.184.216.35'],
			]),
			$this->posts,
			new RemotePostFactory(new FrozenClock(Time::parse('2026-11-11T12:00:00Z'))),
			$this->following,
			actors: new InMemoryRemoteActorFetcher([
				self::ACTOR => new RemoteActor(
					actorId: self::ACTOR,
					keyId: self::ACTOR . '#main-key',
					inboxUrl: 'https://remote.example/users/bob/inbox',
					publicKeyPem: 'pem',
					followersUrl: $followersUrl,
				),
			]),
		);

		$this->queue([
			'type' => 'OrderedCollectionPage',
			'orderedItems' => [$activity],
		]);

		$report = $service->backfill(self::ACTOR, self::OUTBOX);
		self::assertSame(1, $report->stored);
		$post = $this->posts->findByActivityId('https://remote.example/activities/create-f');
		self::assertNotNull($post);
		self::assertSame(Visibility::Followers, $post->audience);
	}

	/**
	 * @param array<string, mixed> $document
	 */
	private function queue(array $document): void
	{
		$this->http->queueResponse(new HttpResponse(
			200,
			['content-type' => 'application/activity+json'],
			json_encode($document, JSON_THROW_ON_ERROR),
		));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function create(
		string $activityId,
		string $noteId,
		string $content,
		string $actor = self::ACTOR,
	): array {
		return [
			'id' => $activityId,
			'type' => 'Create',
			'actor' => $actor,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'published' => '2026-11-11T10:00:00Z',
			'object' => [
				'id' => $noteId,
				'type' => 'Note',
				'attributedTo' => $actor,
				'content' => $content,
				'published' => '2026-11-11T10:00:00Z',
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function announce(string $activityId, string $noteId, string $content): array
	{
		return [
			'id' => $activityId,
			'type' => 'Announce',
			'actor' => self::ACTOR,
			'published' => '2026-11-11T10:01:00Z',
			'object' => [
				'id' => $noteId,
				'type' => 'Note',
				'attributedTo' => self::ACTOR,
				'content' => $content,
				'published' => '2026-11-11T10:01:00Z',
			],
		];
	}
}
