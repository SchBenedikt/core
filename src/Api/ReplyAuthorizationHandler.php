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
use AlohaSocial\Core\Service\ReplyAuthorizationNotFoundException;
use AlohaSocial\Core\Service\ReplyRequestService;

/**
 * `GET /api/v1/reply-authorizations/{id}`
 *
 * The ReplyAuthorization document a peer dereferences after an Accept. It is
 * public because the post author published it; a grant whose post was deleted,
 * made private or whose rule no longer admits the replier answers 404.
 */
final class ReplyAuthorizationHandler implements Handler
{
	public function __construct(
		private readonly ReplyRequestService $replyRequests,
	) {
	}

	public function handle(Request $request): Response
	{
		try {
			$document = $this->replyRequests->authorizationDocument((string) $request->attribute('id', ''));
		} catch (ReplyAuthorizationNotFoundException $exception) {
			throw HttpException::notFound($exception->getMessage());
		}

		return Response::json($document, 200, ['Content-Type' => 'application/activity+json']);
	}
}
