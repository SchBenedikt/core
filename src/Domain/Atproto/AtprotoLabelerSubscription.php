<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One local user's subscription to an AT Protocol labeler.
 *
 * Keyed by the local user, the DID of the linked AT identity and the
 * labeler's DID, mirroring feed subscriptions: two linked identities keep
 * independent labeler lists and switching identities never leaks another
 * identity's subscriptions. Only subscribed labelers produce viewer label
 * verdicts; the host moderation policy remains the instance-wide gate.
 */
final readonly class AtprotoLabelerSubscription
{
	public function __construct(
		public string $userId,
		public string $accountDid,
		public string $labelerDid,
		public DateTimeImmutable $createdAt,
	) {
		if ($userId === '') {
			throw new InvalidArgumentException('A labeler subscription needs a user.');
		}

		if (!AtprotoIdentifiers::isDid($accountDid)) {
			throw new InvalidArgumentException('A labeler subscription needs a valid account DID.');
		}

		if (!AtprotoIdentifiers::isDid($labelerDid)) {
			throw new InvalidArgumentException('A labeler subscription needs a valid labeler DID.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'labeler_did' => $this->labelerDid,
			'account_did' => $this->accountDid,
			'created_at' => $this->createdAt->format(DATE_ATOM),
		];
	}
}
