<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\Mute;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Service\AccountNoteService;
use AlohaSocial\Core\Service\BlockActor;
use AlohaSocial\Core\Service\BlockService;
use AlohaSocial\Core\Service\EndorsementService;
use AlohaSocial\Core\Service\FollowingBlockedException;
use AlohaSocial\Core\Service\FollowingNotConfiguredException;
use AlohaSocial\Core\Service\FollowRequestNotFoundException;
use AlohaSocial\Core\Service\FollowRequestService;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\PendingFollowCursorUnavailableException;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Service\Federation\DeliveryFailedException;
use AlohaSocial\Core\Service\Federation\DeliveryRejectedException;
use AlohaSocial\Core\Service\MuteService;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Social-graph endpoints of the Mastodon compatibility API: follows,
 * mutes, blocks, relationships and follow requests, including the
 * relationship projection the account endpoints reuse. Extracted
 * verbatim from MastodonService; shared plumbing (enablement, local
 * guard, remote-actor fetching, clamps) resolves through
 * MastodonSupport.
 */

final class MastodonSocialGraph
{
	public function __construct(
		private readonly MastodonSupport $support,
		private readonly ?LocalRelationshipService $relationships,
		private readonly ?FollowingService $federatedFollowing,
		private readonly ?FollowingRepository $followingRepository,
		private readonly ?BlockService $blockService,
		private readonly ?BlockRepository $blocks,
		private readonly ?InboundBlockRepository $inboundBlocks,
		private readonly ?MuteService $mutes,
		private readonly ?FollowRequestService $followRequests,
		private readonly ?AccountNoteService $accountNotes,
		private readonly ?EndorsementService $endorsements,
		private readonly ?LocalActorDirectory $localActors,
		private readonly MastodonPresenter $presenter,
	) {
	}

	/**
	 * Follows one local account and returns the resulting relationship.
	 *
	 * A repeat is idempotent through the follower identity; the route returns
	 * the same relationship without creating a second edge.
	 *
	 * @return array<string, mixed>
	 */
	public function followAccount(string $userId, string $targetId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		if ($this->support->isRemoteActorTarget($targetId)) {
			$existing = $this->followingRepository?->find($userId, $targetId);
			if ($existing !== null && $existing->state !== FollowState::Rejected) {
				return $this->remoteRelationship($userId, $targetId);
			}

			$actor = $this->support->fetchRemoteActor($targetId);
			$following = $this->federatedFollowing ?? throw new MastodonRequestException(
				503,
				'follows_not_configured',
				'Remote following is not configured.',
			);

			try {
				$following->follow($userId, $actor->actorId, $actor->inboxUrl);
			} catch (FollowingBlockedException $exception) {
				throw new MastodonRequestException(403, 'blocked_actor', $exception->getMessage());
			} catch (FollowingNotConfiguredException $exception) {
				throw new MastodonRequestException(503, 'follows_not_configured', $exception->getMessage());
			} catch (DeliveryFailedException|DeliveryRejectedException|HttpClientException $exception) {
				throw new MastodonRequestException(502, 'delivery_failed', 'The remote inbox did not accept the Follow.');
			} catch (ValidationException $exception) {
				throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
			}

			return $this->remoteRelationship($userId, $actor->actorId);
		}

		$this->support->requireLocalAccount($targetId);
		$this->requireRelationships()->follow($userId, $targetId);

		return $this->requireRelationships()->relationship($userId, $targetId);
	}

	/**
	 * Removes a local follow and returns the resulting relationship.
	 *
	 * Unfollowing an absent local edge is a successful no-op, matching
	 * Mastodon's idempotent unfollow response.
	 *
	 * @return array<string, mixed>
	 */
	public function unfollowAccount(string $userId, string $targetId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		if ($this->support->isRemoteActorTarget($targetId)) {
			$following = $this->federatedFollowing ?? throw new MastodonRequestException(
				503,
				'follows_not_configured',
				'Remote following is not configured.',
			);
			try {
				$following->unfollow($userId, $targetId);
			} catch (FollowingNotConfiguredException $exception) {
				throw new MastodonRequestException(503, 'follows_not_configured', $exception->getMessage());
			} catch (DeliveryFailedException|DeliveryRejectedException|HttpClientException) {
				throw new MastodonRequestException(502, 'delivery_failed', 'The remote inbox did not accept the Unfollow.');
			}

			return $this->remoteRelationship($userId, $targetId);
		}

		$this->support->requireLocalAccount($targetId);
		$this->requireRelationships()->unfollow($userId, $targetId);

		return $this->requireRelationships()->relationship($userId, $targetId);
	}

	/**
	 * Mutes a local account or a remote actor URL and returns the relationship.
	 *
	 * The mute hides the target from the caller's home timeline. With
	 * `notifications` it also hides events caused by the target from the
	 * notification list and unread count. Repeating the call updates the same
	 * row; a duration of null means indefinite.
	 *
	 * @return array<string, mixed>
	 */
	public function muteAccount(
		string $userId,
		string $targetId,
		bool $notifications = false,
		?int $duration = null,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$targetId = trim($targetId);
		$this->requireMuteTarget($targetId);

		if ($targetId === $userId) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'You cannot mute yourself.',
			);
		}

		try {
			$this->requireMutes()->mute($userId, $targetId, $notifications, $duration);
		} catch (InvalidArgumentException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->muteRelationship($userId, $targetId);
	}

	/**
	 * Removes a mute and returns the resulting relationship.
	 *
	 * Removing an absent or expired mute is a successful no-op, matching the
	 * idempotent Mastodon unmute response.
	 *
	 * @return array<string, mixed>
	 */
	public function unmuteAccount(string $userId, string $targetId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$targetId = trim($targetId);
		$this->requireMuteTarget($targetId);
		$this->requireMutes()->unmute($userId, $targetId);

		return $this->muteRelationship($userId, $targetId);
	}

	/**
	 * The caller's active mutes as Mastodon accounts, newest first.
	 *
	 * The cursor is the account id of a mute; because Mastodon has no mute
	 * entity id, the account id is the only stable cursor a client can send.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function mutes(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$mutes = $this->requireMutes();
		[$before, $beforeActorId, $after, $afterActorId] = $this->muteCursor(
			$mutes,
			$userId,
			$maxId,
			$sinceId ?? $minId,
		);

		$muteList = $mutes->forUser(
			$userId,
			$this->support->clampAccountList($limit),
			$before,
			$beforeActorId,
			$after,
			$afterActorId,
		);
		$accounts = $this->presenter->actorAccountsFor(array_map(
			static fn (Mute $mute): string => $mute->actorId,
			$muteList,
		));

		return array_map(
			fn (Mute $mute): array => $accounts[$mute->actorId] ?? $this->presenter->actorAccount($mute->actorId),
			$muteList,
		);
	}

	/**
	 * `POST /accounts/{id}/block` — blocks a local account or a remote actor
	 * and returns the resulting relationship.
	 *
	 * The stored target is the actor URL, the same identity the native block
	 * API and inbound Block activities use, so a local account blocks through
	 * the exact row its relationship projection already reads. Repeating the
	 * call is idempotent through {@see BlockService}; a self-block is a
	 * validation error like Mastodon's.
	 *
	 * @return array<string, mixed>
	 */
	public function blockAccount(string $userId, string $targetId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$targetId = $this->requireBlockTarget($targetId);
		$actorUrl = $this->blockActorUrl($targetId);

		// The account id and its own actor URL name the same account; both
		// forms of a self-block are the validation error Mastodon answers.
		$base = $this->support->baseUrl();
		if ($targetId === $userId
			|| ($base !== '' && $actorUrl === $base . '/@' . rawurlencode($userId))
		) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'You cannot block yourself.',
			);
		}

		try {
			$this->requireBlockService()->block(new BlockActor($userId, $actorUrl));
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->accountRelationship($userId, $targetId);
	}

	/**
	 * `POST /accounts/{id}/unblock` — removes the caller's block. Unblocking
	 * an absent block is a successful no-op, matching Mastodon's idempotent
	 * unblock response.
	 *
	 * @return array<string, mixed>
	 */
	public function unblockAccount(string $userId, string $targetId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$targetId = $this->requireBlockTarget($targetId);

		$block = $this->requireBlocks()->findByActor($userId, $this->blockActorUrl($targetId));
		if ($block !== null) {
			$this->requireBlockService()->unblock($userId, $block->id);
		}

		return $this->accountRelationship($userId, $targetId);
	}

	/**
	 * `GET /blocks` — the caller's blocked accounts as Mastodon account
	 * entities, newest first.
	 *
	 * The cursor is the blocked account's id: a remote actor id is its actor
	 * URL, which is also the stored block target; a local account id resolves
	 * to the same actor URL the block row carries.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function blocks(
		string $userId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		if ($maxId !== null && $maxId !== ''
			&& (($sinceId !== null && $sinceId !== '') || ($minId !== null && $minId !== ''))
		) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforeActor = null;
		if ($maxId !== null && $maxId !== '') {
			[$before, $beforeActor] = $this->blockCursor($userId, $maxId);
		}

		$after = null;
		$afterActor = null;
		$since = $sinceId ?? $minId;
		if ($since !== null && $since !== '') {
			[$after, $afterActor] = $this->blockCursor($userId, $since);
		}

		$blockList = $this->requireBlocks()->blocks(
			$userId,
			$this->support->clampAccountList($limit),
			$before,
			$beforeActor,
			$after,
			$afterActor,
		);
		$accounts = $this->presenter->actorAccountsFor(array_map(
			static fn (\AlohaSocial\Core\Domain\Federation\Block $block): string => $block->actorId,
			$blockList,
		));

		return array_map(
			fn (\AlohaSocial\Core\Domain\Federation\Block $block): array
				=> $accounts[$block->actorId] ?? $this->presenter->actorAccount($block->actorId),
			$blockList,
		);
	}

	/**
	 * @param list<string> $targetIds
	 *
	 * @return list<array<string, mixed>>
	 */
	public function relationships(string $userId, array $targetIds): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		return array_map(function (string $targetId) use ($userId): array {
			if ($this->support->isRemoteActorTarget($targetId)) {
				return $this->remoteRelationship($userId, $targetId);
			}

			$this->support->requireLocalAccount($targetId);
			return $this->requireRelationships()->relationship($userId, $targetId);
		}, $targetIds);
	}

	/**
	 * The pending inbound Follow inbox in Mastodon's account-array shape.
	 * Mastodon account IDs are cursors; the repository cursor uses the internal
	 * row id as a stable tie-break for requests with the same timestamp.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function followRequests(string $userId, int $limit, ?string $maxId, ?string $sinceId, ?string $minId = null): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$requests = $this->requireFollowRequests();
		$since = $sinceId !== null && $sinceId !== '' ? $sinceId : ($minId !== null && $minId !== '' ? $minId : null);
		try {
			$pending = $requests->pendingBetweenActors(
				$userId,
				$this->support->clampAccountList($limit),
				$maxId,
				$since,
			);
		} catch (PendingFollowCursorUnavailableException $exception) {
			throw new MastodonRequestException(
				503,
				'follow_request_pagination_unavailable',
				$exception->getMessage(),
			);
		}

		$accounts = $this->presenter->actorAccountsFor(array_map(
			static fn (Follower $follower): string => $follower->actorId,
			$pending,
		));

		return array_map(
			fn (Follower $follower): array => $accounts[$follower->actorId] ?? $this->presenter->actorAccount($follower->actorId),
			$pending,
		);
	}

	/** @return array<string, mixed> */
	public function authorizeFollowRequest(string $userId, string $accountId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		try {
			$follower = $this->requireFollowRequests()->acceptActor($userId, $accountId);
		} catch (FollowRequestNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Follow request not found.');
		}

		return $this->remoteRelationship($userId, $follower->actorId);
	}

	/** @return array<string, mixed> */
	public function rejectFollowRequest(string $userId, string $accountId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		try {
			$follower = $this->requireFollowRequests()->rejectActor($userId, $accountId);
		} catch (FollowRequestNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Follow request not found.');
		}

		return $this->remoteRelationship($userId, $follower->actorId);
	}

	/**
	 * The actor URL a Mastodon account id blocks under. A local account id
	 * maps to its ActivityPub actor URL — the identity block rows and the
	 * relationship projection share — while a remote account id already is
	 * the actor URL.
	 */
	private function blockActorUrl(string $targetId): string
	{
		if ($this->support->isRemoteActorTarget($targetId)) {
			return $targetId;
		}

		$base = $this->support->baseUrl();
		if ($base === '') {
			throw new MastodonRequestException(
				503,
				'instance_not_configured',
				'The instance URL is not configured.',
			);
		}

		return $base . '/@' . rawurlencode($targetId);
	}

	/**
	 * Accepts a local account id or an absolute remote actor URL for the
	 * block routes, with the same unknown-target rule as account notes.
	 */
	private function requireBlockTarget(string $targetId): string
	{
		return $this->requireAccountTarget($targetId);
	}

	/**
	 * Resolves a `GET /blocks` account-id cursor to the stored block's
	 * (blocked_at, actor id) pair.
	 *
	 * @return array{0: \DateTimeImmutable, 1: string}
	 */
	private function blockCursor(string $userId, string $accountId): array
	{
		$block = $this->requireBlocks()->findByActor($userId, $this->blockActorUrl($accountId));
		if ($block === null) {
			throw new MastodonRequestException(404, 'not_found', 'Block cursor not found.');
		}

		return [$block->blockedAt, $block->actorId];
	}

	private function requireBlockService(): BlockService
	{
		if ($this->blockService === null) {
			throw new MastodonRequestException(
				503,
				'blocks_not_configured',
				'Block storage is not configured.',
			);
		}

		return $this->blockService;
	}

	private function requireBlocks(): BlockRepository
	{
		if ($this->blocks === null) {
			throw new MastodonRequestException(
				503,
				'blocks_not_configured',
				'Block storage is not configured.',
			);
		}

		return $this->blocks;
	}

	/**
	 * Accepts a local account id or an absolute remote actor URL.
	 *
	 * With no local directory the host has opted out of distinguishing local
	 * from remote ids, so any non-empty id is accepted, matching the account
	 * endpoints. Otherwise an unknown bare id is a 404 and a malformed URL is
	 * rejected instead of being stored as an unusable target.
	 */
	private function requireMuteTarget(string $targetId): void
	{
		if ($targetId === '' || mb_strlen($targetId) > Mute::MAX_ACTOR_LENGTH) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		if ($this->localActors?->has($targetId) === true || $this->support->isRemoteActorId($targetId)) {
			return;
		}

		if ($this->localActors !== null) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}
	}

	/**
	 * A local target uses the full relationship projection; a remote target is
	 * not in the local follow graph, so its relationship is the documented
	 * defaults with the mute flags filled in.
	 *
	 * @return array<string, mixed>
	 */
	private function muteRelationship(string $userId, string $targetId): array
	{
		if ($this->localActors?->has($targetId) === true) {
			return $this->requireRelationships()->relationship($userId, $targetId);
		}

		$mute = $this->requireMutes()->find($userId, $targetId);

		return [
			'id' => $targetId,
			'following' => false,
			'showing_reblogs' => true,
			'notifying' => false,
			'languages' => [],
			'followed_by' => false,
			'blocking' => false,
			'blocked_by' => false,
			'muting' => $mute !== null,
			'muting_notifications' => $mute?->notifications ?? false,
			'requested' => false,
			'domain_blocking' => false,
			'endorsed' => false,
			'note' => '',
		];
	}

	/**
	 * Resolves one account-id cursor to the caller's mute timestamp.
	 *
	 * @return array{0: ?\DateTimeImmutable, 1: ?string, 2: ?\DateTimeImmutable, 3: ?string}
	 */
	private function muteCursor(
		MuteService $mutes,
		string $userId,
		?string $maxId,
		?string $sinceId,
	): array {
		if ($maxId !== null && $maxId !== '' && $sinceId !== null && $sinceId !== '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforeActorId = null;
		if ($maxId !== null && $maxId !== '') {
			$mute = $this->muteCursorMute($mutes, $userId, $maxId);
			$before = $mute->createdAt;
			$beforeActorId = $mute->actorId;
		}

		$after = null;
		$afterActorId = null;
		if ($sinceId !== null && $sinceId !== '') {
			$mute = $this->muteCursorMute($mutes, $userId, $sinceId);
			$after = $mute->createdAt;
			$afterActorId = $mute->actorId;
		}

		return [$before, $beforeActorId, $after, $afterActorId];
	}

	private function muteCursorMute(MuteService $mutes, string $userId, string $actorId): Mute
	{
		$mute = $mutes->find($userId, $actorId);
		if ($mute === null) {
			throw new MastodonRequestException(404, 'not_found', 'Mute cursor not found.');
		}

		return $mute;
	}

	/** @return array<string, mixed> */
	private function remoteRelationship(string $userId, string $actorId): array
	{
		$followed = $this->followingRepository?->find($userId, $actorId);
		$state = $followed?->state;
		$blocking = $this->blocks?->findByActor($userId, $actorId) !== null;
		$blockedBy = $this->inboundBlocks?->isBlocked($userId, $actorId) ?? false;

		return [
			'id' => $actorId,
			'following' => $state === FollowState::Accepted,
			'showing_reblogs' => true,
			'notifying' => false,
			'languages' => [],
			'followed_by' => $this->followRequests?->isAcceptedFollower($userId, $actorId) ?? false,
			'blocking' => $blocking,
			'blocked_by' => $blockedBy,
			'muting' => false,
			'muting_notifications' => false,
			'requested' => $state === FollowState::Pending,
			'domain_blocking' => false,
			'endorsed' => $this->endorsements?->isEndorsed($userId, $actorId) ?? false,
			'note' => $this->accountNotes?->note($userId, $actorId)?->comment ?? '',
		];
	}

	public function requireRelationships(): LocalRelationshipService
	{
		if ($this->relationships === null) {
			throw new MastodonRequestException(
				503,
				'follows_not_configured',
				'Local relationship storage is not configured.',
			);
		}

		return $this->relationships;
	}

	private function requireFollowRequests(): FollowRequestService
	{
		if ($this->followRequests === null) {
			throw new MastodonRequestException(
				503,
				'follows_not_configured',
				'Follow request storage is not configured.',
			);
		}

		return $this->followRequests;
	}

	private function requireMutes(): MuteService
	{
		if ($this->mutes === null) {
			throw new MastodonRequestException(
				503,
				'mutes_not_configured',
				'Mute storage is not configured.',
			);
		}

		return $this->mutes;
	}

	/**
	 * The relationship projection for one target, local or remote.
	 *
	 * @return array<string, mixed>
	 */
	public function accountRelationship(string $userId, string $targetId): array
	{
		if ($this->support->isRemoteActorTarget($targetId)) {
			return $this->remoteRelationship($userId, $targetId);
		}

		$this->support->requireLocalAccount($targetId);

		return $this->requireRelationships()->relationship($userId, $targetId);
	}

	/**
	 * Accepts a local account id or an absolute remote actor URL for the
	 * account-note and endorsement targets.
	 */
	public function requireAccountTarget(string $targetId): string
	{
		$targetId = trim($targetId);
		if ($targetId === '' || mb_strlen($targetId) > Mute::MAX_ACTOR_LENGTH) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		if ($this->localActors?->has($targetId) === true || $this->support->isRemoteActorId($targetId)) {
			return $targetId;
		}

		if ($this->localActors !== null) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		return $targetId;
	}

}
