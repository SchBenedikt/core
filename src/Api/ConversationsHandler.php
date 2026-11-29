<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Conversation\Conversation;
use AlohaSocial\Core\Domain\Post\Post;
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
 * `GET /api/v1/conversations?limit=&before=&before_id=`
 *
 * The account's direct-message threads, newest message first. Paging is by
 * message: `next_before`/`next_before_id` continue after the newest message
 * of the last returned thread.
 */
final class ConversationsHandler implements Handler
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
			$page = $this->conversations->page(
				$userId,
				$limit,
				$request->queryParam('before'),
				$request->queryParam('before_id'),
			);
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		} catch (DatabaseException) {
			throw new HttpException(503, 'conversation_unavailable', 'Conversation storage is not available.');
		}

		return Response::json([
			'conversations' => array_map(
				fn (Conversation $conversation): array => $this->conversation($conversation, $userId),
				$page->conversations,
			),
			'has_more' => $page->hasMore,
			'next_before' => $page->cursorPost === null ? null : Time::format($page->cursorPost->publishedAt),
			'next_before_id' => $page->cursorPost?->id,
		]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function conversation(Conversation $conversation, string $userId): array
	{
		return [
			'id' => $conversation->id,
			'unread' => $conversation->unread,
			'muted' => $conversation->muted,
			'participants' => $conversation->participants,
			// Direct messages here are not end-to-end encrypted; the flag
			// stays explicit so a client never assumes E2EE coverage.
			'e2ee' => false,
			'last_message' => $this->present($conversation->lastMessage, $userId),
			'last_message_at' => Time::format($conversation->lastMessage->publishedAt),
		];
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
