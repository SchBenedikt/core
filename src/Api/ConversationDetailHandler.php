<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\ConversationService;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\TimelineService;
use AlohaSocial\Core\Support\Time;

/**
 * `GET /api/v1/conversations/{id}?limit=&before=&before_id=`
 *
 * One thread and a page of its visible messages, newest first. The id may
 * name the root or any message of the thread; the answer always carries the
 * root's conversation id.
 */
final class ConversationDetailHandler implements Handler
{
	public function __construct(
		private readonly ConversationService $conversations,
		private readonly ?MediaService $media = null,
		private readonly ?AiContentService $aiContent = null,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$limit = $request->queryInt('limit', TimelineService::DEFAULT_LIMIT, 1, TimelineService::MAX_LIMIT);
		try {
			$detail = $this->conversations->thread(
				$userId,
				(string) $request->attribute('id', ''),
				$limit,
				$request->queryParam('before'),
				$request->queryParam('before_id'),
			);
		} catch (PostNotFoundException) {
			throw HttpException::notFound('Conversation not found.');
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		} catch (DatabaseException) {
			throw new HttpException(503, 'conversation_unavailable', 'Conversation storage is not available.');
		}

		$conversation = $detail->conversation;
		return Response::json([
			'conversation' => [
				'id' => $conversation->id,
				'unread' => $conversation->unread,
				'muted' => $conversation->muted,
				'participants' => $conversation->participants,
				'e2ee' => false,
				'last_message' => $this->present($conversation->lastMessage, $userId),
				'last_message_at' => Time::format($conversation->lastMessage->publishedAt),
			],
			'messages' => array_map(
				fn (Post $post): array => $this->present($post, $userId),
				$detail->messages,
			),
			'has_more' => $detail->hasMore,
			'next_before' => $detail->cursorPost === null ? null : Time::format($detail->cursorPost->publishedAt),
			'next_before_id' => $detail->cursorPost?->id,
		]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function present(Post $post, string $userId): array
	{
		if ($this->media === null) {
			$row = $post->toArray();
			$row['ai_generated'] = $this->aiContent?->isAiGenerated($post->content) ?? false;

			return $row;
		}

		return $this->media->presentPost($post, $userId);
	}
}
