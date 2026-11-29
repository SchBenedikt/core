<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Atproto\Pds\PdsError;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigration;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Service\Atproto\PdsMigrationException;
use AlohaSocial\Core\Service\Atproto\PdsMigrationService;

use function count;
use function explode;
use function is_array;
use function is_string;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * The authenticated account-migration routes:
 *
 * - `GET  /api/v1/atproto/migrations`                    list the caller's migrations
 * - `POST /api/v1/atproto/migrations/move-in`            open a move-in checkpoint
 * - `POST /api/v1/atproto/migrations/move-out`           open a move-out checkpoint
 * - `GET  /api/v1/atproto/migrations/{id}`               read one migration
 * - `POST /api/v1/atproto/migrations/{id}/confirm`       the required user confirmation
 * - `POST /api/v1/atproto/migrations/{id}/plc-operation` stage the signed PLC operation
 * - `POST /api/v1/atproto/migrations/{id}/resume`        drive an interrupted migration forward
 * - `POST /api/v1/atproto/migrations/{id}/cancel`        abort before the point of no return
 * - `POST /api/v1/atproto/migrations/{id}/complete`      acknowledge a finished move-out
 *
 * Every route acts only on migrations owned by the signed-in local user; a
 * migration belonging to someone else answers 404, not 403, so ids cannot be
 * probed.
 */
final class AtprotoMigrationHandler implements Handler
{
	private const BASE = '/api/v1/atproto/migrations';

	public function __construct(
		private readonly ?PdsMigrationService $migrations,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$service = $this->migrations;
		if ($service === null) {
			throw new HttpException(503, 'atproto_migrations_not_configured', 'AT Protocol migrations are not configured on this host.');
		}

		try {
			return $this->dispatch($service, $userId, $request);
		} catch (PdsMigrationException $exception) {
			throw new HttpException($exception->status, $exception->errorCode, $exception->getMessage());
		} catch (PdsError $exception) {
			throw new HttpException($exception->status, $exception->error, $exception->getMessage());
		} catch (HttpClientException $exception) {
			throw new HttpException(502, 'migration_upstream_error', $exception->getMessage());
		}
	}

	private function dispatch(PdsMigrationService $service, string $userId, Request $request): Response
	{
		$path = $request->path;
		$method = $request->method;

		if ($path === self::BASE) {
			if ($method !== 'GET') {
				throw HttpException::notFound('Unknown route.');
			}

			return Response::json(['migrations' => $service->list($userId)]);
		}

		if ($path === self::BASE . '/move-in' || $path === self::BASE . '/move-out') {
			if ($method !== 'POST') {
				throw HttpException::notFound('Unknown route.');
			}

			$body = $this->body($request);
			$migration = $path === self::BASE . '/move-in'
				? $service->beginMoveIn($userId, $body)
				: $service->beginMoveOut($userId, $body);

			return Response::json(['migration' => $migration->toArray()], 201);
		}

		$prefix = self::BASE . '/';
		if (!str_starts_with($path, $prefix)) {
			throw HttpException::notFound('Unknown route.');
		}

		$segments = explode('/', substr($path, strlen($prefix)));
		if (count($segments) > 2 || $segments[0] === '') {
			throw HttpException::notFound('Unknown route.');
		}

		$id = $segments[0];
		$action = $segments[1] ?? '';

		return match (true) {
			$action === '' && $method === 'GET' => Response::json([
				'migration' => $service->show($userId, $id)->toArray(),
			]),
			$action === 'confirm' && $method === 'POST' => Response::json([
				'migration' => $this->run($service->confirm($userId, $id)),
			]),
			$action === 'plc-operation' && $method === 'POST' => $this->plcOperation($service, $userId, $id, $request),
			$action === 'resume' && $method === 'POST' => Response::json([
				'migration' => $this->run($service->advance($userId, $id)),
			]),
			$action === 'cancel' && $method === 'POST' => Response::json([
				'migration' => $this->run($service->cancel($userId, $id)),
			]),
			$action === 'complete' && $method === 'POST' => Response::json([
				'migration' => $this->run($service->complete($userId, $id, $this->body($request))),
			]),
			default => throw HttpException::notFound('Unknown route.'),
		};
	}

	private function plcOperation(PdsMigrationService $service, string $userId, string $id, Request $request): Response
	{
		$body = $this->body($request);
		$operation = $body['operation'] ?? null;
		if (!is_string($operation) || $operation === '') {
			throw HttpException::validationFailed(['operation' => 'operation must be base64-encoded DAG-CBOR bytes.']);
		}

		return Response::json([
			'migration' => $this->run($service->submitPlcOperation($userId, $id, $operation)),
		]);
	}

	/** @return array<string, mixed> */
	private function run(PdsMigration $migration): array
	{
		return $migration->toArray();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function body(Request $request): array
	{
		$body = $request->json();

		return is_array($body) ? $body : [];
	}
}
