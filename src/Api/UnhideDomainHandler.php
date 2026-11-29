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

/**
 * `DELETE /api/v1/domain_hides/{domain}`
 *
 * Removes the signed-in account's hide for a domain. An absent hide is a
 * successful no-op, and a malformed domain cannot match a stored row.
 */
final class UnhideDomainHandler implements Handler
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

		$removed = $this->domainHides->unhide(
			$userId,
			(string) $request->attribute('domain', ''),
		);

		return Response::json(['removed' => $removed], 200, ['Cache-Control' => 'private, no-store']);
	}
}
