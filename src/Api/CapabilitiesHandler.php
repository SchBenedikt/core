<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Capabilities\CapabilityManifest;

/**
 * `GET /api/v1/capabilities`
 *
 * Public: the instance-level manifest needs no account. When the request
 * carries a viewer, the response echoes its authentication state and token
 * scopes so a client can tell a missing scope apart from a missing feature.
 * The host stays the authority on scopes; this endpoint only reports what
 * the request already proved.
 */
final class CapabilitiesHandler implements Handler
{
	public function __construct(
		private readonly CapabilityManifest $capabilities,
	) {
	}

	public function handle(Request $request): Response
	{
		return Response::json([
			'capabilities' => $this->capabilities->toArray(),
			'viewer' => [
				'authenticated' => $request->userId !== null,
				'scopes' => $request->scopes,
			],
		]);
	}
}
