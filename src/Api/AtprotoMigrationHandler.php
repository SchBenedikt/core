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

use function is_array;
use function is_string;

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
		// Dispatch is by bound route name; the {id} segment arrives as a
		// bound request attribute from the matched contract route.
		$id = (string) $request->attribute('id', '');

		return match ($request->routeName()) {
			'atproto.migrations.list' => Response::json(['migrations' => $service->list($userId)]),
			'atproto.migrations.moveIn' => $this->begin($service, $userId, $request, true),
			'atproto.migrations.moveOut' => $this->begin($service, $userId, $request, false),
			'atproto.migrations.show' => $this->show($service, $userId, $id),
			'atproto.migrations.confirm' => $this->confirm($service, $userId, $id),
			'atproto.migrations.plcOperation' => $this->plcOperation($service, $userId, $id, $request),
			'atproto.migrations.resume' => $this->resume($service, $userId, $id),
			'atproto.migrations.cancel' => $this->cancel($service, $userId, $id),
			'atproto.migrations.complete' => $this->complete($service, $userId, $id, $request),
			default => throw HttpException::notFound('Unknown route.'),
		};
	}

	private function begin(PdsMigrationService $service, string $userId, Request $request, bool $moveIn): Response
	{
		$body = $this->body($request);
		$migration = $moveIn ? $service->beginMoveIn($userId, $body) : $service->beginMoveOut($userId, $body);

		return Response::json(['migration' => $migration->toArray()], 201);
	}

	private function show(PdsMigrationService $service, string $userId, string $id): Response
	{
		if ($id === '') {
			throw HttpException::notFound('Unknown route.');
		}

		return Response::json(['migration' => $service->show($userId, $id)->toArray()]);
	}

	private function confirm(PdsMigrationService $service, string $userId, string $id): Response
	{
		if ($id === '') {
			throw HttpException::notFound('Unknown route.');
		}

		return Response::json(['migration' => $this->run($service->confirm($userId, $id))]);
	}

	private function complete(PdsMigrationService $service, string $userId, string $id, Request $request): Response
	{
		if ($id === '') {
			throw HttpException::notFound('Unknown route.');
		}

		return Response::json(['migration' => $this->run($service->complete($userId, $id, $this->body($request)))]);
	}

	private function resume(PdsMigrationService $service, string $userId, string $id): Response
	{
		if ($id === '') {
			throw HttpException::notFound('Unknown route.');
		}

		return Response::json(['migration' => $this->run($service->advance($userId, $id))]);
	}

	private function cancel(PdsMigrationService $service, string $userId, string $id): Response
	{
		if ($id === '') {
			throw HttpException::notFound('Unknown route.');
		}

		return Response::json(['migration' => $this->run($service->cancel($userId, $id))]);
	}

	private function plcOperation(PdsMigrationService $service, string $userId, string $id, Request $request): Response
	{
		if ($id === '') {
			throw HttpException::notFound('Unknown route.');
		}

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
