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
 * `GET /api/v1/posts/{id}/source`
 *
 * The stored text and content warning of one of the viewer's own posts, in
 * the `StatusSource` shape Mastodon clients need before they offer an edit.
 * Anyone else's post — or an anonymous caller — gets the same 404 as a post
 * that does not exist.
 */
final class PostSourceHandler implements Handler
{
	public function __construct(
		private readonly PostService $posts,
	) {
	}

	public function handle(Request $request): Response
	{
		$id = (string) $request->attribute('id', '');

		try {
			$source = $this->posts->source($id, $request->userId);
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Post not found.');
		}

		return Response::json(['source' => $source]);
	}
}
