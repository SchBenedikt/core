<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use DateTimeImmutable;
use InvalidArgumentException;

use function array_is_list;
use function is_array;
use function is_bool;
use function is_string;
use function mb_strlen;
use function preg_match;
use function trim;

use const DATE_ATOM;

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

	/**
	 * The lexicon-shaped wire form (`val`, `src`, `neg`, `exp`, `uri`) used by
	 * AppView payloads and by the inbound record store.
	 *
	 * @return array{val: string, src: string, neg: bool, exp: ?string, uri: ?string}
	 */
	public function toArray(): array
	{
		return [
			'val' => $this->value,
			'src' => $this->labelerDid,
			'neg' => $this->negated,
			'exp' => $this->expiresAt?->format(DATE_ATOM),
			'uri' => $this->subject,
		];
	}

	/**
	 * Reads one lexicon-shaped label; `null` when any field is unusable because
	 * a label whose lifetime or provenance cannot be judged is dropped, never
	 * guessed. `cts` and `ver` are accepted and ignored.
	 */
	public static function fromArray(mixed $value): ?self
	{
		if (!is_array($value) || array_is_list($value)) {
			return null;
		}

		$val = $value['val'] ?? null;
		$src = $value['src'] ?? null;
		if (!is_string($val) || !is_string($src)) {
			return null;
		}

		$neg = $value['neg'] ?? false;
		if (!is_bool($neg)) {
			return null;
		}

		$expiresAt = null;
		$exp = $value['exp'] ?? null;
		if ($exp !== null) {
			if (!is_string($exp)) {
				return null;
			}

			$expiresAt = self::expiry($exp);
			if ($expiresAt === null) {
				return null;
			}
		}

		$subject = $value['uri'] ?? null;
		if ($subject !== null && !is_string($subject)) {
			return null;
		}

		try {
			return new self(
				$val,
				$src,
				$neg,
				is_string($subject) ? $subject : null,
				$expiresAt,
			);
		} catch (InvalidArgumentException) {
			return null;
		}
	}

	private static function expiry(string $value): ?DateTimeImmutable
	{
		$value = trim($value);
		if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
			return null;
		}

		try {
			return new DateTimeImmutable($value);
		} catch (\Exception) {
			return null;
		}
	}
}
