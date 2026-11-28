<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\PostService;

/**
 * `GET /api/v1/posts/{id}/delivery`
 *
 * Where the deliveries of one of the viewer's own posts got to: per-state
 * counts and one entry per remote instance, read from the durable delivery
 * record rather than the live queue, so a completed delivery still counts.
 * Anybody else's post — or an anonymous caller — gets the same 404 as a
 * post that does not exist.
 */
final class PostDeliveryHandler implements Handler
{
	public function __construct(
		private readonly PostService $posts,
	) {
	}

	public function handle(Request $request): Response
	{
		$id = (string) $request->attribute('id', '');

		try {
			$delivery = $this->posts->delivery($id, $request->userId);
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Post not found.');
		}

		return Response::json(['delivery' => $delivery]);
	}
}
