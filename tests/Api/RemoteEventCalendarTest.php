<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Api\RemoteEventCalendarHandler;
use AlohaSocial\Core\Domain\Federation\InMemoryActivityLog;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\HttpSignature;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\InMemoryActorResolver;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

use function json_encode;
use function rawurlencode;

use const JSON_THROW_ON_ERROR;

/**
 * `GET /api/v1/remote-posts/{id}/calendar` through the real kernel.
 *
 * The download shares the detail read's audience rule: a public event is a
 * file anybody may fetch, a followers-only event answers 404 to everyone
 * but an accepted follower, and a non-Event post has nothing to export.
 */
final class RemoteEventCalendarTest extends TestCase
{
	private const ACTOR = 'https://remote.example/users/bob';

	private const KEY_ID = 'https://remote.example/users/bob#main-key';

	private const INBOX = 'https://remote.example/users/bob/inbox';

	private const EVENT = 'https://gancio.example/events/1';

	private static RsaKeyPair $remoteKey;

	private static RsaKeyPair $localKey;

	private FrozenClock $clock;

	private Application $app;

	public static function setUpBeforeClass(): void
	{
		self::$remoteKey = RsaKeyPair::generate();
		self::$localKey = RsaKeyPair::generate();
	}

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://localhost:8080',
			]]),
			localActors: new InMemoryActorDirectory(['alice', 'carol']),
			httpClient: new FakeHttpClient(),
			signingKey: self::$localKey,
			actorResolver: new InMemoryActorResolver([
				self::KEY_ID => new RemoteActor(
					self::ACTOR,
					self::KEY_ID,
					self::INBOX,
					self::$remoteKey->publicKeyPem(),
				),
			]),
			activityLog: new InMemoryActivityLog(),
		);
	}

	public function testAPublicEventDownloadsAsIcs(): void
	{
		$this->followAccepted();
		$this->deliverEvent();

		$response = $this->calendar(null);

		self::assertSame(200, $response->status);
		self::assertSame('text/calendar; charset=utf-8', $response->header('Content-Type'));
		self::assertSame('attachment; filename="event.ics"', $response->header('Content-Disposition'));
		self::assertStringContainsString('BEGIN:VCALENDAR', $response->body);
		self::assertStringContainsString('BEGIN:VEVENT', $response->body);
		self::assertStringContainsString('UID:' . self::EVENT, $response->body);
		self::assertStringContainsString('SUMMARY:Concert', $response->body);
		self::assertStringContainsString('DTSTART:20261201T160000Z', $response->body);
		self::assertStringContainsString('STATUS:CANCELLED', $response->body);
	}

	public function testAFollowersOnlyEventIsHiddenFromNonFollowers(): void
	{
		$this->followAccepted();
		$this->deliverEvent(['to' => ['https://remote.example/users/bob/followers']]);

		// A guest and a signed-in stranger get the same 404 as an unknown id.
		self::assertSame(404, $this->calendar(null)->status);
		self::assertSame(404, $this->calendar('carol')->status);

		self::assertSame(200, $this->calendar('alice')->status);
	}

	public function testANonEventPostHasNothingToExport(): void
	{
		$this->followAccepted();
		$this->deliver([
			'id' => 'https://remote.example/activities/note-1',
			'type' => 'Create',
			'actor' => self::ACTOR,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => [
				'id' => 'https://remote.example/notes/1',
				'type' => 'Note',
				'content' => 'hello',
				'attributedTo' => self::ACTOR,
			],
		]);

		$response = $this->app->handle(new Request(
			method: 'GET',
			path: '/api/v1/remote-posts/' . rawurlencode('https://remote.example/notes/1') . '/calendar',
			userId: 'alice',
		));

		self::assertSame(404, $response->status);
	}

	public function testAnUnconfiguredExportAnswersServiceUnavailable(): void
	{
		$handler = new RemoteEventCalendarHandler(null);

		try {
			$handler->handle(new Request('GET', '/api/v1/remote-posts/x/calendar'));
			self::fail('An unwired export must refuse, not answer an empty file.');
		} catch (HttpException $exception) {
			self::assertSame(503, $exception->status);
			self::assertSame('calendar_not_configured', $exception->errorCode);
		}
	}

	public function testAnUnknownOrDeletedEventIsNotFound(): void
	{
		self::assertSame(404, $this->calendar('alice')->status);
		self::assertSame(
			404,
			$this->app->handle(new Request(
				method: 'GET',
				path: '/api/v1/remote-posts/' . rawurlencode('https://gancio.example/events/missing') . '/calendar',
				userId: 'alice',
			))->status,
		);
	}

	public function testAnEditedEventExportsTheNewSchedule(): void
	{
		$this->followAccepted();
		$this->deliverEvent();

		// The peer moves the start and cancels; the stored metadata must
		// follow the edit or the download keeps serving the old VEVENT.
		$this->deliver([
			'id' => 'https://gancio.example/updates/1',
			'type' => 'Update',
			'actor' => self::ACTOR,
			'object' => [
				'id' => self::EVENT,
				'type' => 'Event',
				'name' => 'Concert',
				'content' => 'Moved',
				'startTime' => '2026-12-03T20:00:00Z',
				'eventStatus' => 'cancelled',
				'updated' => '2026-11-20T09:00:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		$response = $this->calendar('alice');

		self::assertSame(200, $response->status);
		self::assertStringContainsString('DTSTART:20261203T200000Z', $response->body);
		self::assertStringContainsString('STATUS:CANCELLED', $response->body);
		self::assertStringContainsString('LAST-MODIFIED:20261120T090000Z', $response->body);
	}

	/**
	 * @param array<string, mixed> $overrides
	 */
	private function deliverEvent(array $overrides = []): void
	{
		$activity = [
			'id' => 'https://gancio.example/activities/1',
			'type' => 'Create',
			'actor' => self::ACTOR,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => [
				'id' => self::EVENT,
				'type' => 'Event',
				'name' => 'Concert',
				'content' => 'An evening <b>of</b> music',
				'startTime' => '2026-12-01T18:00:00+02:00',
				'endTime' => '2026-12-01T20:00:00+02:00',
				'location' => ['type' => 'Place', 'name' => 'Town hall'],
				'eventStatus' => 'cancelled',
				'attributedTo' => self::ACTOR,
			],
		];

		foreach ($overrides as $key => $value) {
			$activity[$key] = $value;
		}

		$response = $this->deliver($activity);
		self::assertSame(202, $response->status, (string) json_encode($response->decodedBody()));
	}

	private function followAccepted(): void
	{
		$result = $this->app->following->follow('alice', self::ACTOR, self::INBOX);

		$this->deliver([
			'id' => 'https://remote.example/activities/accept-1',
			'type' => 'Accept',
			'actor' => self::ACTOR,
			'object' => [
				'id' => $result->followed->followActivityId,
				'type' => 'Follow',
				'actor' => 'https://localhost:8080/@alice',
				'object' => self::ACTOR,
			],
		]);
	}

	private function calendar(?string $userId): Response
	{
		return $this->app->handle(new Request(
			method: 'GET',
			path: '/api/v1/remote-posts/' . rawurlencode(self::EVENT) . '/calendar',
			userId: $userId,
		));
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function deliver(array $activity): Response
	{
		$body = json_encode($activity, JSON_THROW_ON_ERROR);
		$headers = HttpSignature::sign(
			self::$remoteKey,
			self::KEY_ID,
			'POST',
			'/inbox',
			'localhost',
			$body,
			$this->clock->now(),
			$this->clock->now(),
		);

		return $this->app->handle(new Request(
			method: 'POST',
			path: '/inbox',
			headers: $headers,
			body: $body,
		));
	}
}
