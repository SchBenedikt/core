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
 * One label emitted with an event or returned by an AppView.
 *
 * `labelerDid` is kept separately from the value because a blocked labeler
 * must be refused even when the label itself sounds harmless. A negation only
 * reverses a previous label; it never grants access on its own.
 *
 * `subject` is the per-target scope of the label: `null` means the label
 * describes the event it arrived with, an AT URI scopes it to one record and
 * a DID scopes it to a whole account. `expiresAt` is the labeler's own
 * revocation horizon; an expired label is ignored everywhere it is judged.
 */
final readonly class AtprotoLabel
{
	public const MAX_VALUE_LENGTH = 64;

	public function __construct(
		public string $value,
		public string $labelerDid,
		public bool $negated = false,
		public ?string $subject = null,
		public ?DateTimeImmutable $expiresAt = null,
	) {
		$value = trim($value);
		if ($value === '' || mb_strlen($value) > self::MAX_VALUE_LENGTH) {
			throw new InvalidArgumentException('An AT Protocol label needs a bounded value.');
		}

		if (!AtprotoIdentifiers::isDid($labelerDid)) {
			throw new InvalidArgumentException('An AT Protocol label needs a valid labeler DID.');
		}

		if ($subject !== null
			&& !AtprotoIdentifiers::isAtUri($subject)
			&& !AtprotoIdentifiers::isDid($subject)
		) {
			throw new InvalidArgumentException('An AT Protocol label subject must be an AT URI or a DID.');
		}
	}

	/**
	 * Whether the labeler's expiry horizon has passed. An expired label is
	 * treated as absent: it neither hides nor warns anything.
	 */
	public function isExpired(DateTimeImmutable $now): bool
	{
		return $this->expiresAt !== null && $this->expiresAt <= $now;
	}

	/**
	 * Whether this label describes the projected item. A subject-less label
	 * applies to the record it arrived with; a record URI must match the item
	 * and a DID subject must be the item's author.
	 */
	public function appliesTo(string $subjectUri, string $authorDid): bool
	{
		return $this->subject === null
			|| $this->subject === $subjectUri
			|| $this->subject === $authorDid;
	}
}
