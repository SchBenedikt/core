<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Security\OpenSslSecretBox;
use PHPUnit\Framework\TestCase;

use function json_encode;

/**
 * The migration routes end to end: authentication, ownership, the
 * confirmation gate and the checkpointed step responses.
 */
final class AtprotoMigrationApiTest extends TestCase
{
	private const DID = 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa';

	public function testMigrationRoutesRequireAuthentication(): void
	{
		$app = $this->app();

		$list = $app->handle(new Request('GET', '/api/v1/atproto/migrations'));
		self::assertSame(401, $list->status);

		$begin = $app->handle(new Request(
			'POST',
			'/api/v1/atproto/migrations/move-in',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['did' => self::DID, 'peer' => 'https://source.example'], JSON_THROW_ON_ERROR),
		));
		self::assertSame(401, $begin->status);
	}

	public function testMoveInLifecycleThroughTheApi(): void
	{
		$app = $this->app();

		$created = $app->handle(new Request(
			'POST',
			'/api/v1/atproto/migrations/move-in',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'did' => self::DID,
				'handle' => 'alice.pds.example',
				'peer' => 'https://source.example',
			], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(201, $created->status, $created->body);
		$migration = $created->decodedBody()['migration'];
		self::assertSame('awaiting_confirmation', $migration['state']);
		self::assertSame('move_in', $migration['direction']);
		self::assertSame(self::DID, $migration['did']);

		$list = $app->handle(new Request('GET', '/api/v1/atproto/migrations', userId: 'alice'));
		self::assertSame(200, $list->status);
		self::assertCount(1, $list->decodedBody()['migrations']);

		$shown = $app->handle(new Request('GET', '/api/v1/atproto/migrations/' . $migration['id'], userId: 'alice'));
		self::assertSame(200, $shown->status);
		self::assertSame($migration['id'], $shown->decodedBody()['migration']['id']);

		// Another account cannot read it.
		$foreign = $app->handle(new Request('GET', '/api/v1/atproto/migrations/' . $migration['id'], userId: 'bob'));
		self::assertSame(404, $foreign->status);

		// Advancing before confirmation is refused.
		$resume = $app->handle(new Request('POST', '/api/v1/atproto/migrations/' . $migration['id'] . '/resume', userId: 'alice'));
		self::assertSame(409, $resume->status);

		$confirmed = $app->handle(new Request('POST', '/api/v1/atproto/migrations/' . $migration['id'] . '/confirm', userId: 'alice'));
		self::assertSame(200, $confirmed->status, $confirmed->body);
		self::assertSame('awaiting_plc_operation', $confirmed->decodedBody()['migration']['step']);

		// A malformed PLC operation answers the PDS error shape.
		$operation = $app->handle(new Request(
			'POST',
			'/api/v1/atproto/migrations/' . $migration['id'] . '/plc-operation',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['operation' => 'AAAA'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(400, $operation->status);

		$cancelled = $app->handle(new Request('POST', '/api/v1/atproto/migrations/' . $migration['id'] . '/cancel', userId: 'alice'));
		self::assertSame(200, $cancelled->status);
		self::assertSame('cancelled', $cancelled->decodedBody()['migration']['state']);
	}

	public function testMoveOutWithoutARepositoryIsRefused(): void
	{
		$app = $this->app();

		$response = $app->handle(new Request(
			'POST',
			'/api/v1/atproto/migrations/move-out',
			headers: ['Content-Type' => 'application/json'],
			body: '{}',
			userId: 'alice',
		));
		self::assertSame(400, $response->status);
		self::assertSame('invalid_migration_request', $response->decodedBody()['error']['code'] ?? null);
	}

	public function testMigrationRoutesAnswer503WhenThePdsIsOff(): void
	{
		$app = Application::inMemory();

		$response = $app->handle(new Request(
			'POST',
			'/api/v1/atproto/migrations/move-in',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['did' => self::DID, 'peer' => 'https://source.example'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		self::assertSame(503, $response->status);
	}

	private function app(): Application
	{
		return Application::inMemory(
			config: new ArrayConfig(['social' => [
				'atproto.pds.enabled' => 'true',
				'atproto.pds.public_url' => 'https://pds.example',
				'atproto.pds.handle_domain' => 'pds.example',
			]]),
			pdsSecrets: OpenSslSecretBox::fromBase64Key(OpenSslSecretBox::generateKey()),
		);
	}
}
