<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPoll;
use AlohaSocial\Core\Domain\Team\TeamAccessDeniedException;
use AlohaSocial\Core\Domain\Team\TeamNotFoundException;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Http\ApiVersion;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\CreatePost;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\PostHeldException;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\UserPreferenceService;
use AlohaSocial\Core\Service\ValidationException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

use function array_key_exists;
use function hash;
use function is_string;
use function substr;
use function trim;

/**
 * `POST /api/v1/posts`
 *
 * Accepts `content`, optional `content_warning` and optional `visibility`.
 * Validation lives in the service; this handler only maps input to it and
 * the outcome to the documented JSON shapes.
 */
final class CreatePostHandler implements Handler
{
	public function __construct(
		private readonly PostService $posts,
		private readonly ?MediaService $media = null,
		private readonly ?UserPreferenceService $userPreferences = null,
		private readonly ?AiContentService $aiContent = null,
		private readonly ?Clock $clock = null,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$body = $request->json();

		// Stored composer defaults fill what the request leaves out; an
		// explicit value always wins, and no stored choice means the
		// historical public/unlabelled start.
		$preference = $this->userPreferences?->preference($userId);

		$content = $body['content'] ?? '';
		if (!is_string($content)) {
			throw HttpException::validationFailed(['content' => 'content must be a string.']);
		}

		$contentWarning = $body['content_warning'] ?? null;
		if ($contentWarning !== null && !is_string($contentWarning)) {
			throw HttpException::validationFailed(['content_warning' => 'content_warning must be a string or null.']);
		}

		// The stored sensitive-media default marks the post the same way an
		// explicit warning does; an explicit warning always wins.
		if (($contentWarning === null || trim($contentWarning) === '')
			&& $preference?->postingSensitive === true
		) {
			$contentWarning = 'Sensitive';
		}

		$language = array_key_exists('language', $body)
			? $body['language']
			: $preference?->postingLanguage;
		if ($language !== null && !is_string($language)) {
			throw HttpException::validationFailed(['language' => 'language must be a string or null.']);
		}

		$rawAttachmentIds = $body['attachment_ids'] ?? [];
		if (!is_array($rawAttachmentIds) || !array_is_list($rawAttachmentIds)) {
			throw HttpException::validationFailed(['attachment_ids' => 'attachment_ids must be a list of strings.']);
		}

		$attachmentIds = [];
		foreach ($rawAttachmentIds as $attachmentId) {
			if (!is_string($attachmentId) || trim($attachmentId) === '') {
				throw HttpException::validationFailed(['attachment_ids' => 'attachment_ids must be a list of strings.']);
			}

			$attachmentIds[] = $attachmentId;
		}

		$rawRecipientIds = $body['recipient_ids'] ?? [];
		if (!is_array($rawRecipientIds) || !array_is_list($rawRecipientIds)) {
			throw HttpException::validationFailed(['recipient_ids' => 'recipient_ids must be a list of local account ids.']);
		}

		$recipientIds = [];
		foreach ($rawRecipientIds as $recipientId) {
			if (!is_string($recipientId) || trim($recipientId) === '') {
				throw HttpException::validationFailed(['recipient_ids' => 'recipient_ids must contain non-empty strings.']);
			}

			$recipientIds[] = $recipientId;
		}

		$inReplyToId = $body['in_reply_to_id'] ?? null;
		if ($inReplyToId !== null && !is_string($inReplyToId)) {
			throw HttpException::validationFailed(['in_reply_to_id' => 'in_reply_to_id must be a string or null.']);
		}

		$quotedPostId = $body['quoted_post_id'] ?? null;
		if ($quotedPostId !== null && !is_string($quotedPostId)) {
			throw HttpException::validationFailed(['quoted_post_id' => 'quoted_post_id must be a string or null.']);
		}

		$replyPolicy = $body['reply_policy'] ?? null;
		if ($replyPolicy !== null && !is_string($replyPolicy)) {
			throw HttpException::validationFailed(['reply_policy' => 'reply_policy must be a string or null.']);
		}

		$postAs = $body['post_as'] ?? null;
		if ($postAs !== null && !is_string($postAs)) {
			throw HttpException::validationFailed(['post_as' => 'post_as must be a string or null.']);
		}

		// The poll shape is the scheduled-post one (`ScheduledPoll`): option
		// titles plus exactly one expiry. An immediate post resolves the
		// relative expiry against now, so `expires_in` counts from creation.
		$poll = null;
		if (array_key_exists('poll', $body) && $body['poll'] !== null) {
			if (!is_array($body['poll'])) {
				throw HttpException::validationFailed(['poll' => 'poll must be an object or null.']);
			}

			try {
				$pollSpec = ScheduledPoll::fromInput($body['poll']);
			} catch (InvalidArgumentException $exception) {
				throw HttpException::validationFailed(['poll' => $exception->getMessage()]);
			}

			$now = $this->clock?->now() ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
			$poll = $pollSpec->resolve($now);
		}

		$rawVisibility = $body['visibility']
			?? $preference?->postingVisibility?->value
			?? Visibility::Public->value;
		if (!is_string($rawVisibility)) {
			throw HttpException::validationFailed(['visibility' => 'visibility must be a string.']);
		}

		try {
			$visibility = Visibility::fromString($rawVisibility);
		} catch (InvalidArgumentException $exception) {
			throw HttpException::validationFailed(['visibility' => $exception->getMessage()]);
		}

		$idempotencyKey = trim((string) $request->header('idempotency-key'));
		$postId = $idempotencyKey === ''
			? null
			: 'idem-' . substr(hash('sha256', $userId . "\0" . $idempotencyKey), 0, 32);
		$command = new CreatePost(
			authorId: $userId,
			content: $content,
			visibility: $visibility,
			contentWarning: $contentWarning,
			attachmentIds: $attachmentIds,
			postId: $postId,
			poll: $poll,
			recipientIds: $recipientIds,
			inReplyToId: $inReplyToId,
			quotedPostId: $quotedPostId,
			language: $language,
			replyRule: $replyPolicy,
			postAs: $postAs,
		);

		try {
			$post = $this->posts->create($command);
		} catch (PostHeldException $exception) {
			return Response::json([
				'held' => true,
				'held_post' => $exception->heldPost->toArray(),
			], 202);
		} catch (TeamNotFoundException|TeamAccessDeniedException) {
			// An unknown team and a team the writer may not post as get the
			// same answer, so the route is not a membership oracle.
			throw HttpException::notFound('Team account not found.');
		} catch (ValidationException $exception) {
			throw HttpException::validationFailed($exception->fields(), $exception->getMessage());
		} catch (ConfigurationException $exception) {
			// There are followers to deliver to but no instance URL to build
			// the activity from: a server problem, not a client one.
			throw new HttpException(503, 'instance_not_configured', $exception->getMessage());
		} catch (DatabaseException $exception) {
			// A repeated Idempotency-Key maps to the same deterministic post
			// id. The row already exists: replay it when the payload matches,
			// refuse the retry when it does not, and let a real storage
			// failure propagate.
			if ($postId === null) {
				throw $exception;
			}

			$existing = $this->posts->findStored($postId);
			if ($existing === null) {
				throw $exception;
			}

			if ($existing->isDeleted()) {
				throw HttpException::notFound('This post no longer exists.');
			}

			if (!$command->matchesPost(
				$existing,
				$this->posts->quoteObjectIdOf($quotedPostId),
			)) {
				throw new HttpException(
					409,
					'idempotency_conflict',
					'This Idempotency-Key was already used for a different post.',
				);
			}

			return $this->respond($existing, $userId);
		}

		return $this->respond($post, $userId);
	}

	private function respond(Post $post, ?string $viewerId = null): Response
	{
		if ($this->media === null) {
			$row = $post->toArray();
			$row['ai_generated'] = $this->aiContent?->isAiGenerated($post->content) ?? false;
			$shape = $row;
		} else {
			$shape = $this->media->presentPost($post, $viewerId ?? $post->authorId);
		}

		return Response::json(
			['post' => $shape],
			201,
			['Location' => ApiVersion::BASE_PATH . '/posts/' . rawurlencode($post->id)],
		);
	}
}
