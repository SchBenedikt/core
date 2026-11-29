<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Atproto\AtprotoLabelPreference;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerSubscription;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoLabelerService;
use AlohaSocial\Core\Service\ValidationException;

use function array_map;
use function is_string;

/**
 * The neutral AT Protocol labeler routes:
 *
 * - `GET    /api/v1/atproto/labelers`             subscribed labelers
 * - `POST   /api/v1/atproto/labelers`             subscribe (`labeler_did`)
 * - `DELETE /api/v1/atproto/labelers`             unsubscribe (`labeler_did`)
 * - `GET    /api/v1/atproto/label-preferences`    label preferences
 * - `PUT    /api/v1/atproto/label-preferences`    set (`label`, `action`)
 * - `DELETE /api/v1/atproto/label-preferences`    remove (`label`)
 *
 * Every route acts as the signed-in user's linked AT identity; `account_did`
 * selects a specific linked identity on a multi-identity account.
 */
final class AtprotoLabelerHandler implements Handler
{
	private const LABELERS = '/api/v1/atproto/labelers';

	private const PREFERENCES = '/api/v1/atproto/label-preferences';

	public function __construct(
		private readonly ?AtprotoLabelerService $labelers,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$service = $this->labelers;
		if ($service === null) {
			throw new HttpException(503, 'atproto_not_configured', 'AT Protocol labelers are not configured on this host.');
		}

		try {
			return match (true) {
				$request->method === 'GET' && $request->path === self::LABELERS => $this->list($service, $userId, $request),
				$request->method === 'POST' && $request->path === self::LABELERS => $this->subscribe($service, $userId, $request),
				$request->method === 'DELETE' && $request->path === self::LABELERS => $this->unsubscribe($service, $userId, $request),
				$request->method === 'GET' && $request->path === self::PREFERENCES => $this->preferences($service, $userId, $request),
				$request->method === 'PUT' && $request->path === self::PREFERENCES => $this->setPreference($service, $userId, $request),
				$request->method === 'DELETE' && $request->path === self::PREFERENCES => $this->removePreference($service, $userId, $request),
				default => throw HttpException::notFound('Unknown route.'),
			};
		} catch (AtprotoAccountNotConnectedException $exception) {
			throw new HttpException(409, 'atproto_account_not_connected', $exception->getMessage());
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		}
	}

	private function list(AtprotoLabelerService $service, string $userId, Request $request): Response
	{
		$subscriptions = $service->subscriptions($userId, $this->accountDid($request));

		return Response::json(['labelers' => array_map(
			static fn (AtprotoLabelerSubscription $subscription): array => $subscription->toArray(),
			$subscriptions,
		)]);
	}

	private function subscribe(AtprotoLabelerService $service, string $userId, Request $request): Response
	{
		$body = $request->json();
		$did = $body['labeler_did'] ?? null;
		if (!is_string($did) || $did === '') {
			throw HttpException::validationFailed(['labeler_did' => 'labeler_did must be a did: identifier.']);
		}

		$subscription = $service->subscribe($userId, $did, $this->bodyAccountDid($body) ?? $this->accountDid($request));

		return Response::json(['labeler' => $subscription->toArray()], 201);
	}

	private function unsubscribe(AtprotoLabelerService $service, string $userId, Request $request): Response
	{
		$body = $request->json();
		$did = $body['labeler_did'] ?? $request->queryParam('labeler_did');
		if (!is_string($did) || $did === '') {
			throw HttpException::validationFailed(['labeler_did' => 'labeler_did must be a did: identifier.']);
		}

		$service->unsubscribe($userId, $did, $this->bodyAccountDid($body) ?? $this->accountDid($request));

		return Response::json((object) []);
	}

	private function preferences(AtprotoLabelerService $service, string $userId, Request $request): Response
	{
		$preferences = $service->preferences($userId, $this->accountDid($request));

		return Response::json(['preferences' => array_map(
			static fn (AtprotoLabelPreference $preference): array => $preference->toArray(),
			$preferences,
		)]);
	}

	private function setPreference(AtprotoLabelerService $service, string $userId, Request $request): Response
	{
		$body = $request->json();
		$label = $body['label'] ?? null;
		if (!is_string($label) || $label === '') {
			throw HttpException::validationFailed(['label' => 'label must be a label value or *.']);
		}

		$action = $body['action'] ?? null;
		if (!is_string($action) || $action === '') {
			throw HttpException::validationFailed(['action' => 'action must be hide, warn or ignore.']);
		}

		$preference = $service->setPreference(
			$userId,
			$label,
			$action,
			$this->bodyAccountDid($body) ?? $this->accountDid($request),
		);

		return Response::json(['preference' => $preference->toArray()]);
	}

	private function removePreference(AtprotoLabelerService $service, string $userId, Request $request): Response
	{
		$body = $request->json();
		$label = $body['label'] ?? $request->queryParam('label');
		if (!is_string($label) || $label === '') {
			throw HttpException::validationFailed(['label' => 'label must be a label value or *.']);
		}

		$service->removePreference($userId, $label, $this->bodyAccountDid($body) ?? $this->accountDid($request));

		return Response::json((object) []);
	}

	private function accountDid(Request $request): ?string
	{
		$did = $request->queryParam('account_did');

		return is_string($did) && $did !== '' ? $did : null;
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function bodyAccountDid(array $body): ?string
	{
		$did = $body['account_did'] ?? null;

		return is_string($did) && $did !== '' ? $did : null;
	}
}
