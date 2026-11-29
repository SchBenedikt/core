<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Account\AccountEndorsement;
use AlohaSocial\Core\Domain\Account\AccountEndorsementRepository;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Support\IdGenerator;
use AlohaSocial\Core\Support\Time;

use function mb_strlen;
use function trim;

/**
 * Public endorsements: a local account featuring another account on its
 * profile.
 *
 * An endorsement is a claim the follow graph has to back: the viewer must
 * already have an accepted follow of the target, a pending or absent edge
 * is a validation failure, and featuring oneself or an account the viewer
 * has blocked — or that has blocked the viewer — is refused. Featuring is
 * idempotent and keeps the first timestamp; unfeaturing is always a
 * successful no-op when nothing was featured.
 */
final class EndorsementService
{
	public function __construct(
		private readonly AccountEndorsementRepository $endorsements,
		private readonly FollowerRepository $followers,
		private readonly FollowingRepository $following,
		private readonly LocalActorDirectory $actors,
		private readonly ActivityFactory $activities,
		private readonly Clock $clock,
		private readonly IdGenerator $ids,
		private readonly ?BlockRepository $blocks = null,
		private readonly ?InboundBlockRepository $inboundBlocks = null,
	) {
	}

	/**
	 * @return array{0: AccountEndorsement, 1: bool} the endorsement and
	 *         whether it is new
	 *
	 * @throws ValidationException
	 */
	public function endorse(string $viewerId, string $targetId): array
	{
		$viewerId = $this->viewer($viewerId);
		$targetId = $this->target($targetId);

		if ($targetId === $viewerId) {
			throw new ValidationException(['id' => 'An account cannot endorse itself.']);
		}

		if (!$this->hasAcceptedFollow($viewerId, $targetId)) {
			throw new ValidationException([
				'id' => 'Only an account you follow can be endorsed.',
			]);
		}

		$targetActor = $this->actors->has($targetId)
			? $this->activities->actorId($targetId)
			: $targetId;

		if ($this->blocks?->findByActor($viewerId, $targetActor) !== null
			|| $this->inboundBlocks?->isBlocked($viewerId, $targetActor) === true
		) {
			throw new ValidationException([
				'id' => 'An account cannot be endorsed while either side has blocked the other.',
			]);
		}

		$existing = $this->endorsements->find($viewerId, $targetId);
		if ($existing !== null) {
			return [$existing, false];
		}

		$endorsedAt = Time::toSecondPrecision($this->clock->now());
		$endorsement = new AccountEndorsement(
			id: $this->ids->generate(),
			userId: $viewerId,
			targetId: $targetId,
			endorsedAt: $endorsedAt,
		);

		if (!$this->endorsements->endorse($endorsement)) {
			// A concurrent write won the unique key; the stored row is the answer.
			return [$this->endorsements->find($viewerId, $targetId) ?? $endorsement, false];
		}

		return [$endorsement, true];
	}

	public function unendorse(string $viewerId, string $targetId): void
	{
		$viewerId = $this->viewer($viewerId);
		$targetId = trim($targetId);

		$this->endorsements->unendorse($viewerId, $targetId);
	}

	public function isEndorsed(string $viewerId, string $targetId): bool
	{
		return $this->endorsements->isEndorsed($viewerId, trim($targetId));
	}

	/**
	 * The viewer's endorsements newest first.
	 *
	 * @return list<AccountEndorsement>
	 */
	public function list(string $viewerId, int $limit, int $offset = 0): array
	{
		return $this->endorsements->list($this->viewer($viewerId), $limit, $offset);
	}

	/**
	 * Whether the viewer's follow of the target is accepted. Local targets
	 * read the marked local edge in the follower graph; remote targets read
	 * the outgoing follow edge. Pending and rejected edges do not qualify.
	 */
	private function hasAcceptedFollow(string $viewerId, string $targetId): bool
	{
		if ($this->actors->has($targetId)) {
			$edge = $this->followers->findByActor(
				$targetId,
				$this->activities->actorId($viewerId),
			);

			return $edge !== null
				&& $edge->state === FollowState::Accepted;
		}

		return $this->following->find($viewerId, $targetId)?->state === FollowState::Accepted;
	}

	private function viewer(string $viewerId): string
	{
		$viewerId = trim($viewerId);
		if ($viewerId === '' || !$this->actors->has($viewerId)) {
			throw new ValidationException(['id' => 'The viewer is not a known local account.']);
		}

		return $viewerId;
	}

	private function target(string $targetId): string
	{
		$targetId = trim($targetId);
		if ($targetId === '' || mb_strlen($targetId) > AccountEndorsement::MAX_TARGET_LENGTH) {
			throw new ValidationException(['id' => 'The account id is not valid.']);
		}

		return $targetId;
	}
}
