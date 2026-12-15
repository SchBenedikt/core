<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\FavouriteBookmarkService;
use AlohaSocial\Core\Service\MediaService;

/**
 * `POST|DELETE /api/v1/posts/{id}/favourite`
 *
 * The neutral counterpart of the Mastodon favourite writes: same
 * service, no compatibility gate. Repeating a favourite (or removing
 * an absent one) is a successful no-op; the response is the presented
 * post with the viewer's `favourited` flag merged in.
 */
final class FavouritePostHandler implements Handler
{
	public function __construct(
		private readonly FavouriteBookmarkService $favouriteBookmarks,
		private readonly ?MediaService $media = null,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$postId = (string) $request->attribute('id', '');
		$favourited = $request->routeName() !== 'posts.unfavourite';

		try {
			$post = $favourited
				? $this->favouriteBookmarks->favourite($userId, $postId)
				: $this->favouriteBookmarks->unfavourite($userId, $postId);
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Post not found.');
		} catch (ConfigurationException $exception) {
			throw new HttpException(503, 'favourites_not_configured', $exception->getMessage());
		}

		$data = $this->media?->presentPost($post, $userId) ?? $post->toArray();
		$data['favourited'] = $favourited;

		return Response::json(['post' => $data]);
	}
}
