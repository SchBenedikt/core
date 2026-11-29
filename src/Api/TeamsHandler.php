<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Team\TeamAccount;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Team\TeamService;

use function array_map;

/**
 * `GET /api/v1/teams`
 *
 * The team accounts the signed-in user may publish as right now. The list is
 * a fresh read of live memberships on every call, so a revoked membership
 * stops appearing on the next request rather than at the next login. An
 * empty list is the ordinary answer: most instances have no teams.
 */
final class TeamsHandler implements Handler
{
	public function __construct(
		private readonly TeamService $teams,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		return Response::json([
			'teams' => array_map(
				static fn (TeamAccount $team): array => $team->toArray(),
				$this->teams->teamsForUser($userId),
			),
		]);
	}
}
