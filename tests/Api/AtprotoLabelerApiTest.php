<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoAccountResolver;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The neutral AT Protocol labeler routes end to end: subscriptions and
 * preferences persist per linked identity, invalid input maps to stable
 * errors and unlinked or anonymous callers are refused.
 */
final class AtprotoLabelerApiTest extends TestCase
{
	private const LABELER = 'did:plc:labeler';

	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
	}

	public function testSubscribeListUnsubscribeRoundTrip(): void
	{
		$app = $this->app();

		$created = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/atproto/labelers',
			body: json_encode(['labeler_did' => self::LABELER], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $created->status);
		$body = json_decode($created->body, true, 64, JSON_THROW_ON_ERROR);
		self::assertSame(self::LABELER, $body['labeler']['labeler_did']);
		self::assertSame('did:plc:alice', $body['labeler']['account_did']);

		$listed = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/labelers',
			userId: 'alice',
		));
		$labelers = json_decode($listed->body, true, 64, JSON_THROW_ON_ERROR)['labelers'];
		self::assertCount(1, $labelers);
		self::assertSame(self::LABELER, $labelers[0]['labeler_did']);

		$deleted = $app->handle(new Request(
			method: 'DELETE',
			path: '/api/v1/atproto/labelers',
			query: ['labeler_did' => self::LABELER],
			userId: 'alice',
		));
		self::assertSame(200, $deleted->status);

		$after = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/labelers',
			userId: 'alice',
		));
		self::assertSame([], json_decode($after->body, true, 64, JSON_THROW_ON_ERROR)['labelers']);
	}

	public function testPreferenceSetListAndRemoveRoundTrip(): void
	{
		$app = $this->app();

		$set = $app->handle(new Request(
			method: 'PUT',
			path: '/api/v1/atproto/label-preferences',
			body: json_encode(['label' => 'spam', 'action' => 'hide'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(200, $set->status);
		$body = json_decode($set->body, true, 64, JSON_THROW_ON_ERROR);
		self::assertSame('spam', $body['preference']['label']);
		self::assertSame('hide', $body['preference']['action']);

		$listed = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/label-preferences',
			userId: 'alice',
		));
		$preferences = json_decode($listed->body, true, 64, JSON_THROW_ON_ERROR)['preferences'];
		self::assertCount(1, $preferences);
		self::assertSame('spam', $preferences[0]['label']);

		$removed = $app->handle(new Request(
			method: 'DELETE',
			path: '/api/v1/atproto/label-preferences',
			query: ['label' => 'spam'],
			userId: 'alice',
		));
		self::assertSame(200, $removed->status);

		$after = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/label-preferences',
			userId: 'alice',
		));
		self::assertSame([], json_decode($after->body, true, 64, JSON_THROW_ON_ERROR)['preferences']);
	}

	public function testInvalidInputMapsToStableErrors(): void
	{
		$app = $this->app();

		$badDid = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/atproto/labelers',
			body: json_encode(['labeler_did' => 'not-a-did'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(422, $badDid->status);

		$badAction = $app->handle(new Request(
			method: 'PUT',
			path: '/api/v1/atproto/label-preferences',
			body: json_encode(['label' => 'spam', 'action' => 'destroy'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(422, $badAction->status);

		$missing = $app->handle(new Request(
			method: 'POST',
			path: '/api/v1/atproto/labelers',
			body: json_encode([], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(422, $missing->status);
	}

	public function testAnonymousAndUnlinkedCallersAreRefused(): void
	{
		$app = $this->app();

		$anonymous = $app->handle(new Request(method: 'GET', path: '/api/v1/atproto/labelers'));
		self::assertSame(401, $anonymous->status);

		$unlinked = $app->handle(new Request(
			method: 'GET',
			path: '/api/v1/atproto/labelers',
			userId: 'mallory',
		));
		self::assertSame(409, $unlinked->status);
		self::assertSame(
			'atproto_account_not_connected',
			json_decode($unlinked->body, true, 64, JSON_THROW_ON_ERROR)['error']['code'],
		);
	}

	private function app(): Application
	{
		return Application::inMemory(
			clock: $this->clock,
			atprotoAccounts: new InMemoryAtprotoAccountResolver([
				'alice' => new AtprotoAccount('did:plc:alice', 'alice.test', 'https://pds.example', 'token'),
			]),
		);
	}
}
