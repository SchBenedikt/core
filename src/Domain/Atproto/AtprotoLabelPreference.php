<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;
use function trim;

/**
 * One viewer preference for a label value produced by subscribed labelers.
 *
 * `labelValue` is either `*` — the fallback for every label — or one concrete
 * label value. A concrete preference always beats the wildcard for the same
 * labeler output. The preference only applies to labels whose labeler the
 * viewer subscribes to; it never overrides the host moderation policy.
 */
final readonly class AtprotoLabelPreference
{
	public const WILDCARD = '*';

	public string $labelValue;

	public function __construct(
		public string $userId,
		public string $accountDid,
		string $labelValue,
		public AtprotoLabelAction $action,
		public DateTimeImmutable $updatedAt,
	) {
		if ($userId === '') {
			throw new InvalidArgumentException('A label preference needs a user.');
		}

		if (!AtprotoIdentifiers::isDid($accountDid)) {
			throw new InvalidArgumentException('A label preference needs a valid account DID.');
		}

		$labelValue = trim($labelValue);
		if ($labelValue !== self::WILDCARD
			&& ($labelValue === '' || mb_strlen($labelValue) > AtprotoLabel::MAX_VALUE_LENGTH)
		) {
			throw new InvalidArgumentException('A label preference needs a bounded label value.');
		}

		$this->labelValue = $labelValue;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'label' => $this->labelValue,
			'action' => $this->action->value,
			'account_did' => $this->accountDid,
			'updated_at' => $this->updatedAt->format(DATE_ATOM),
		];
	}
}
