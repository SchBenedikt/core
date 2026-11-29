<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\DomainHideService;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\ValidationException;

use function array_map;

/**
 * `GET /api/v1/domain_hides?limit=&before=&before_domain=`
 *
 * The signed-in account's personal domain hides, newest first. The list is
 * private and bounded; it never exposes instance moderation policy.
 */
final class DomainHidesHandler implements Handler
{
	public function __construct(
		private readonly DomainHideService $domainHides,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		try {
			$hides = $this->domainHides->page(
				$userId,
				$request->queryInt(
					'limit',
					DomainHideService::DEFAULT_LIMIT,
					1,
					DomainHideService::MAX_LIMIT,
				),
				$request->queryParam('before'),
				$request->queryParam('before_domain'),
			);
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		}

		return Response::json([
			'hides' => array_map(
				static fn ($hidden): array => $hidden->toArray(),
				$hides,
			),
		], 200, ['Cache-Control' => 'private, no-store']);
	}
}
