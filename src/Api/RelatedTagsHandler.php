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
use AlohaSocial\Core\Service\InvalidHashtagException;
use AlohaSocial\Core\Service\TimelineService;

/**
 * `GET /api/v1/tags/{tag}/related?limit=`
 *
 * Hashtags co-occurring with the tag on public posts, most shared first.
 * The corpus is the same public-only set as the tag timeline, so the
 * route needs no viewer and cannot leak a restricted post.
 */
final class RelatedTagsHandler implements Handler
{
	public function __construct(
		private readonly TimelineService $timelines,
	) {
	}

	public function handle(Request $request): Response
	{
		$limit = $request->queryInt('limit', 10, 1, 50);

		try {
			$related = $this->timelines->relatedTags(
				(string) $request->attribute('tag', ''),
				$limit,
			);
		} catch (InvalidHashtagException $exception) {
			throw HttpException::badRequest('invalid_tag', $exception->getMessage());
		}

		$tags = [];
		foreach ($related as $hashtag => $count) {
			$tags[] = ['hashtag' => $hashtag, 'count' => $count];
		}

		return Response::json(['related' => $tags]);
	}
}
