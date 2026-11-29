<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\InboxRejectedException;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\ReplyGrant;
use AlohaSocial\Core\Domain\Post\ReplyGrantRepository;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Support\Time;

use function hash;
use function in_array;
use function is_array;
use function is_string;
use function mb_strlen;
use function parse_url;
use function substr;
use function trim;

/**
 * Answers a GoToSocial `gts:ReplyRequest` for one of this instance's posts.
 *
 * A remote server asks before letting its actor reply to a post whose reply
 * rule may need approval. The request is honored only when it is addressed to
 * the post's author, carries a reply object that verifiably belongs to the
 * signing actor and names this post as its parent, and the post's current
 * rule admits that actor. An accepted request stores a {@see ReplyGrant} and
 * the Accept carries the dereferenceable authorization URL; everything else
 * gets a signed Reject so the requester never waits.
 *
 * Requests that cannot concern this instance — a foreign target, a missing
 * instrument, an embedded reply that does not match its author — are ignored
 * rather than answered, matching the reference implementation.
 */
final class ReplyRequestService
{
	public const MAX_URL_LENGTH = 1024;

	/** The activity types a reply object may carry. */
	private const REPLY_TYPES = ['Note', 'Article', 'Page'];

	public function __construct(
		private readonly PostRepository $posts,
		private readonly ReplyGrantRepository $grants,
		private readonly JobQueue $queue,
		private readonly ActivityFactory $activities,
		private readonly Clock $clock,
		private readonly ?ReplyPolicyService $replyPolicies = null,
		private readonly ?BlockService $blocks = null,
		private readonly ?InboundBlockRepository $inboundBlocks = null,
	) {
	}

	public static function grantId(string $targetObjectId, string $replyObjectId): string
	{
		return substr(hash('sha256', $targetObjectId . "\0" . $replyObjectId), 0, 32);
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	public function handleReplyRequest(string $remoteActorId, string $inboxUrl, array $activity): void
	{
		$actor = $activity['actor'] ?? null;
		$object = $activity['object'] ?? null;
		$instrument = $activity['instrument'] ?? null;

		if (!is_string($actor) || trim($actor) !== $remoteActorId
			|| !is_string($object) || trim($object) === ''
			|| (!is_string($instrument) && !is_array($instrument))
		) {
			return;
		}

		$targetId = trim($object);
		$postId = $this->activities->postIdFromUrl($targetId);
		if ($postId === null) {
			return;
		}

		[$replyId, $replyObject] = $this->instrumentParts($instrument);
		if ($replyId === '') {
			return;
		}

		$post = $this->posts->find($postId);
		if ($post === null || $post->isDeleted()) {
			return;
		}

		$authorActorId = $this->activities->actorId($post->authorId);
		if (!$this->addressedTo($activity, $authorActorId)) {
			return;
		}

		if ($replyObject === null) {
			// A URI-only instrument cannot be checked against its author and
			// parent, so it is refused rather than left unanswered.
			$this->answer($post->authorId, $activity, $remoteActorId, null, $inboxUrl);

			return;
		}

		if (!$this->replyObjectMatches($replyObject, $replyId, $remoteActorId, $targetId)) {
			return;
		}

		if (!$post->visibility->isPubliclyVisible()) {
			// The authorization document is public, so no grant is issued for
			// a private target it would refuse to disclose.
			$this->answer($post->authorId, $activity, $remoteActorId, null, $inboxUrl);

			return;
		}

		if ($this->inboundBlocks?->isBlocked($post->authorId, $remoteActorId) === true) {
			throw new InboxRejectedException('blocked_actor', 'This account blocks reply requests from the actor.');
		}

		$allowed = $this->blocks?->isBlocked($post->authorId, $remoteActorId) !== true
			&& ($this->replyPolicies === null || $this->replyPolicies->allowsRemoteReply($post, $remoteActorId));

		$grant = null;
		if ($allowed) {
			$grantId = self::grantId($targetId, $replyId);
			$grant = $this->grants->find($grantId);
			if ($grant === null) {
				$now = Time::toSecondPrecision($this->clock->now());
				$grant = new ReplyGrant(
					id: $grantId,
					targetObjectId: $targetId,
					replyObjectId: $replyId,
					replyActorId: $remoteActorId,
					authorId: $post->authorId,
					createdAt: $now,
				);
				$this->grants->insert($grant);
			}
		}

		$this->answer($post->authorId, $activity, $remoteActorId, $grant, $inboxUrl);
	}

	/**
	 * The dereferenceable authorization, re-checked against the post's current
	 * state: a deleted, private or rule-tightened target answers not-found.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws ReplyAuthorizationNotFoundException
	 */
	public function authorizationDocument(string $grantId): array
	{
		$grant = $this->grants->find($grantId);
		$postId = $grant === null ? null : $this->activities->postIdFromUrl($grant->targetObjectId);
		$post = $postId === null ? null : $this->posts->find($postId);

		if ($grant === null || $post === null || $post->isDeleted() || !$post->visibility->isPubliclyVisible()) {
			throw new ReplyAuthorizationNotFoundException($grantId);
		}

		if ($this->replyPolicies !== null && !$this->replyPolicies->allowsRemoteReply($post, $grant->replyActorId)) {
			throw new ReplyAuthorizationNotFoundException($grantId);
		}

		return $this->activities->replyAuthorization($grant);
	}

	/**
	 * @param array<string, mixed> $instrument
	 *
	 * @return array{0: string, 1: array<string, mixed>|null} the reply object id and,
	 *         when the instrument embedded it, the reply object itself
	 */
	private function instrumentParts(array|string $instrument): array
	{
		if (is_string($instrument)) {
			$replyId = trim($instrument);

			return $this->validReplyId($replyId) ? [$replyId, null] : ['', null];
		}

		$replyId = $instrument['id'] ?? null;
		if (!is_string($replyId)) {
			return ['', null];
		}
		$replyId = trim($replyId);
		if (!$this->validReplyId($replyId)) {
			return ['', null];
		}

		return [$replyId, $instrument];
	}

	private function validReplyId(string $replyId): bool
	{
		return $replyId !== ''
			&& mb_strlen($replyId) <= self::MAX_URL_LENGTH
			&& in_array(parse_url($replyId, PHP_URL_SCHEME), ['http', 'https'], true);
	}

	/**
	 * Whether the embedded reply object proves it is the signing actor's reply
	 * to the target: its author is the actor, its parent is the target, and it
	 * carries a note-like type.
	 *
	 * @param array<string, mixed> $reply
	 */
	private function replyObjectMatches(array $reply, string $replyId, string $remoteActorId, string $targetId): bool
	{
		$type = $reply['type'] ?? null;
		if (!is_string($type) || !in_array($type, self::REPLY_TYPES, true)) {
			return false;
		}

		if ($this->idOf($reply['attributedTo'] ?? null) !== $remoteActorId) {
			return false;
		}

		return $this->idOf($reply['inReplyTo'] ?? null) === $targetId;
	}

	/**
	 * An actor or object reference as its id: a bare string, or an embedded
	 * object (or list of them) carrying `id`.
	 */
	private function idOf(mixed $value): string
	{
		if (is_string($value)) {
			return trim($value);
		}
		if (is_array($value)) {
			$id = $value['id'] ?? null;
			if (is_string($id)) {
				return trim($id);
			}
			foreach ($value as $entry) {
				$id = $this->idOf($entry);
				if ($id !== '') {
					return $id;
				}
			}
		}

		return '';
	}

	/**
	 * Whether the request's audience names the post author, in `to`, `cc` or
	 * `bcc` — the proof that the request was addressed to this instance's
	 * author rather than broadcast.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function addressedTo(array $activity, string $authorActorId): bool
	{
		foreach (['to', 'cc', 'bcc'] as $field) {
			$recipients = $activity[$field] ?? null;
			if (is_string($recipients)) {
				$recipients = [$recipients];
			}
			if (!is_array($recipients)) {
				continue;
			}
			foreach ($recipients as $recipient) {
				if (is_string($recipient) && trim($recipient) === $authorActorId) {
					return true;
				}
				// An embedded actor object names its id the same way.
				if (is_array($recipient) && $this->idOf($recipient) === $authorActorId) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Queues the signed answer: an Accept carrying the authorization URL, or
	 * a Reject.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function answer(string $authorId, array $activity, string $remoteActorId, ?ReplyGrant $grant, string $inboxUrl): void
	{
		$response = $grant !== null
			? $this->activities->acceptReplyRequest($authorId, $activity, $grant)
			: $this->activities->rejectReplyRequest($authorId, $activity, $remoteActorId);

		$this->queue->push(JobType::FEDERATION_DELIVER, [
			'inbox' => $inboxUrl,
			'activity' => $response,
			'key_id' => $this->activities->keyId($authorId),
		], subject: JobSubject::account($authorId));
	}
}
