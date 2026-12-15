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
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\PollVoteException;
use AlohaSocial\Core\Service\PollVotingService;

use function is_array;

/**
 * `POST /api/v1/posts/{id}/poll/votes`
 *
 * The neutral counterpart of the Mastodon poll vote: same service, no
 * compatibility gate. An identical retry returns the stored vote; the
 * response is the updated poll projection with the viewer's own
 * choices (`voted`/`own_votes`) merged in.
 */
final class VoteLocalPollHandler implements Handler
{
	public function __construct(
		private readonly PollVotingService $pollVoting,
		private readonly ?MediaService $media = null,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$body = $request->json();
		$choices = $body['choices'] ?? null;
		if (!is_array($choices)) {
			throw HttpException::validationFailed(['choices' => 'choices must be a non-empty list of poll option positions.']);
		}

		try {
			$result = $this->pollVoting->vote($userId, (string) $request->attribute('id', ''), $choices);
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Poll not found.');
		} catch (PollVoteException $exception) {
			if ($exception->status >= 500) {
				throw new HttpException($exception->status, $exception->reason, $exception->getMessage());
			}

			throw HttpException::validationFailed(['choices' => $exception->getMessage()], $exception->getMessage());
		}

		$post = $result['post'];
		$data = $this->media?->presentPost($post, $userId) ?? $post->toArray();
		$poll = $data['poll'] ?? null;
		if (is_array($poll)) {
			$poll['voted'] = true;
			$poll['own_votes'] = $result['vote']->positions;
		}

		return Response::json(['poll' => $poll]);
	}
}
