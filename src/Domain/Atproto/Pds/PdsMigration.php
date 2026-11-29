<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One checkpointed AT Protocol account migration.
 *
 * The checkpoint holds only public, non-secret progress: the peer PDS URL,
 * the DID and handle, the recommended public key multibase values needed to
 * validate the PLC operation, import/blob counters and cursors, and the
 * move-out CAR manifest. Private or sealed key material is never stored here.
 */
final readonly class PdsMigration
{
	public const MAX_ID_LENGTH = 64;

	public const MAX_DID_LENGTH = 255;

	public const MAX_HANDLE_LENGTH = 253;

	public const MAX_PEER_LENGTH = 512;

	/**
	 * @param array<string, mixed> $checkpoint
	 */
	public function __construct(
		public string $id,
		public PdsMigrationDirection $direction,
		public string $localUserId,
		public string $did,
		public string $handle,
		public string $peer,
		public PdsMigrationState $state,
		public string $step,
		public array $checkpoint,
		public ?string $confirmedAt,
		public ?string $lastError,
		public string $createdAt,
		public string $updatedAt,
	) {
		if ($id === '' || strlen($id) > self::MAX_ID_LENGTH) {
			throw new InvalidArgumentException('A PDS migration needs a bounded id.');
		}

		if ($localUserId === '' || $did === '' || $step === '') {
			throw new InvalidArgumentException('A PDS migration needs a user, DID and step.');
		}

		if (strlen($did) > self::MAX_DID_LENGTH
			|| strlen($handle) > self::MAX_HANDLE_LENGTH
			|| strlen($peer) > self::MAX_PEER_LENGTH
		) {
			throw new InvalidArgumentException('A PDS migration field exceeds its bound.');
		}
	}

	public function isTerminal(): bool
	{
		return in_array($this->state, [PdsMigrationState::Completed, PdsMigrationState::Cancelled], true);
	}

	/**
	 * @param array<string, mixed>|null $checkpoint
	 */
	public function with(
		DateTimeImmutable $updatedAt,
		?PdsMigrationState $state = null,
		?string $step = null,
		?array $checkpoint = null,
		?string $confirmedAt = null,
		?string $lastError = null,
	): self {
		return new self(
			$this->id,
			$this->direction,
			$this->localUserId,
			$this->did,
			$this->handle,
			$this->peer,
			$state ?? $this->state,
			$step ?? $this->step,
			$checkpoint ?? $this->checkpoint,
			$confirmedAt ?? $this->confirmedAt,
			$lastError ?? $this->lastError,
			$this->createdAt,
			Time::format($updatedAt),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'direction' => $this->direction->value,
			'did' => $this->did,
			'handle' => $this->handle,
			'peer' => $this->peer,
			'state' => $this->state->value,
			'step' => $this->step,
			'checkpoint' => $this->checkpoint,
			'confirmed_at' => $this->confirmedAt,
			'last_error' => $this->lastError,
			'created_at' => $this->createdAt,
			'updated_at' => $this->updatedAt,
		];
	}
}
