<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Conversation\Conversation;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Service\ConversationService;

/**
 * Conversation (direct message) endpoints of the Mastodon compatibility
 * API. Extracted verbatim from MastodonService; the enablement gate and
 * pagination clamp resolve through MastodonSupport.
 */

final class MastodonConversations
{
	public function __construct(
		private readonly MastodonSupport $support,
		private readonly ?ConversationService $conversations,
		private readonly PostRepository $posts,
		private readonly MastodonPresenter $presenter,
	) {
	}

	/**
	 * The account's direct-message threads as Mastodon `Conversation` entities.
	 *
	 * Paging is by message: `max_id` continues after the newest message of the
	 * last returned thread, which is also the `Link` cursor the handler sends.
	 * `since_id` and `min_id` are the same forward cursor here (exclusively
	 * newer messages, newest first); they cannot be combined with `max_id`.
	 *
	 * @return array{conversations: list<array<string, mixed>>, next_max_id: ?string}
	 */
	public function conversations(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->support->requireEnabled();
		$since = $sinceId !== null && $sinceId !== '' ? $sinceId : ($minId !== null && $minId !== '' ? $minId : null);
		if ($maxId !== null && $maxId !== '' && $since !== null) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforeId = null;
		if ($maxId !== null && $maxId !== '') {
			$post = $this->posts->find($maxId);
			if ($post === null || $post->isDeleted()) {
				throw new MastodonRequestException(404, 'not_found', 'Conversation cursor not found.');
			}
			$before = $post->publishedAt;
			$beforeId = $post->id;
		}

		$after = null;
		$afterId = null;
		if ($since !== null) {
			$post = $this->posts->find($since);
			if ($post === null || $post->isDeleted()) {
				throw new MastodonRequestException(404, 'not_found', 'Conversation cursor not found.');
			}
			$after = $post->publishedAt;
			$afterId = $post->id;
		}

		$page = $this->requireConversations()->page(
			$userId,
			$this->support->clamp($limit),
			$before?->format('Y-m-d\\TH:i:s\\Z'),
			$beforeId,
			$after?->format('Y-m-d\\TH:i:s\\Z'),
			$afterId,
		);

		// Last messages and participant accounts present once for the page
		// instead of through the singular projections per conversation.
		$lastMessages = [];
		$participantIds = [];
		foreach ($page->conversations as $conversation) {
			$lastMessages[$conversation->lastMessage->id] = $conversation->lastMessage;
			foreach ($conversation->participants as $participantId) {
				$participantIds[$participantId] = true;
			}
		}
		$presentedLast = [];
		if ($lastMessages !== []) {
			foreach ($this->presenter->statuses(array_values($lastMessages), $userId, filterAiHidden: false) as $presented) {
				$presentedLast[(string) $presented['id']] = $presented;
			}
		}
		$accounts = $this->presenter->accountsForUsers(array_keys($participantIds));

		$conversations = [];
		foreach ($page->conversations as $conversation) {
			$conversations[] = $this->conversationEntity(
				$conversation,
				$userId,
				$presentedLast[$conversation->lastMessage->id] ?? null,
				$accounts,
			);
		}

		return [
			'conversations' => $conversations,
			'next_max_id' => $page->hasMore ? $page->cursorPost?->id : null,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function conversation(string $userId, string $conversationId): array
	{
		$this->support->requireEnabled();

		try {
			$conversation = $this->requireConversations()->markReadLatest($userId, $conversationId);
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Conversation not found.');
		} catch (DatabaseException) {
			throw new MastodonRequestException(503, 'conversations_unavailable', 'Conversation storage is not available.');
		}

		return $this->conversationEntity($conversation, $userId);
	}

	/**
	 * @param array<string, mixed>|null $presentedStatus precomputed presenter projection of the last message
	 * @param array<string, array<string, mixed>>|null $accounts precomputed account projections keyed by user id
	 * @return array<string, mixed>
	 */
	public function conversationEntity(Conversation $conversation, string $userId, ?array $presentedStatus = null, ?array $accounts = null): array
	{
		return [
			'id' => $conversation->id,
			'unread' => $conversation->unread,
			'accounts' => array_map(
				fn (string $participantId): array => $accounts[$participantId] ?? $this->presenter->account($participantId),
				$conversation->participants,
			),
			'last_status' => $presentedStatus ?? $this->presenter->status($conversation->lastMessage, $userId),
		];
	}

	/**
	 * `{count}` — conversations holding an unread message, capped at 99.
	 */
	public function conversationUnreadCount(string $userId): int
	{
		$this->support->requireEnabled();
		try {
			return $this->requireConversations()->unreadCount($userId);
		} catch (DatabaseException) {
			throw new MastodonRequestException(503, 'conversations_unavailable', 'Conversation storage is not available.');
		}
	}

	/**
	 * Marks every unread conversation read; answers `{count}`.
	 */
	public function readAllConversations(string $userId): int
	{
		$this->support->requireEnabled();
		try {
			return $this->requireConversations()->markAllRead($userId);
		} catch (DatabaseException) {
			throw new MastodonRequestException(503, 'conversations_unavailable', 'Conversation storage is not available.');
		}
	}

	/**
	 * Removes the thread from the account's list; no message is deleted.
	 */
	public function deleteConversation(string $userId, string $conversationId): void
	{
		$this->support->requireEnabled();
		try {
			$this->requireConversations()->delete($userId, $conversationId);
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Conversation not found.');
		} catch (DatabaseException) {
			throw new MastodonRequestException(503, 'conversations_unavailable', 'Conversation storage is not available.');
		}
	}

	private function requireConversations(): ConversationService
	{
		if ($this->conversations === null) {
			throw new MastodonRequestException(
				503,
				'conversations_unavailable',
				'Conversation storage is not configured.',
			);
		}

		return $this->conversations;
	}

}
