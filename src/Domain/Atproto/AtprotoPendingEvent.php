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
 * A destructive claim an unverified source made, held until an authoritative
 * re-check confirms it.
 *
 * The row is the verification queue entry: it carries enough of the original
 * event to re-apply the tombstone or purge once
 * {@see AtprotoDestructiveVerifier} confirms it, plus the attempt count so a
 * bounded reconciler can see how often it was checked. `subject()` is the
 * deduplication key — the record URI for a record delete, the bare DID for
 * an account takedown.
 */
final readonly class AtprotoPendingEvent
{
	/**
	 * @param int $attempts how many authoritative re-checks already ran
	 */
	public function __construct(
		public string $source,
		public AtprotoPendingKind $kind,
		public string $did,
		public DateTimeImmutable $receivedAt,
		public ?string $collection = null,
		public ?string $rkey = null,
		public ?string $uri = null,
		public ?string $cid = null,
		public int $attempts = 0,
		public ?DateTimeImmutable $lastAttemptAt = null,
	) {
		$source = trim($source);
		if ($source === ''
			|| mb_strlen($source) > AtprotoEvent::MAX_SOURCE_LENGTH
		) {
			throw new InvalidArgumentException('A pending event needs a stable source name.');
		}

		if (!AtprotoIdentifiers::isDid($did)) {
			throw new InvalidArgumentException('A pending event needs a valid DID.');
		}

		if ($this->kind === AtprotoPendingKind::RecordDelete) {
			if (!AtprotoIdentifiers::isCollection($this->collection)
				|| !AtprotoIdentifiers::isRkey($this->rkey)
				|| !is_string($this->uri)
				|| $this->uri !== AtprotoIdentifiers::uri($did, (string) $this->collection, (string) $this->rkey)
			) {
				throw new InvalidArgumentException('A pending record delete needs consistent repository identifiers.');
			}
		} elseif ($this->collection !== null || $this->rkey !== null || $this->uri !== null || $this->cid !== null) {
			throw new InvalidArgumentException('A pending account event cannot carry record fields.');
		}

		if ($attempts < 0) {
			throw new InvalidArgumentException('A pending event attempt count cannot be negative.');
		}
	}

	public static function forRecord(
		string $source,
		string $did,
		string $collection,
		string $rkey,
		?string $cid,
		DateTimeImmutable $receivedAt,
	): self {
		return new self(
			source: $source,
			kind: AtprotoPendingKind::RecordDelete,
			did: $did,
			receivedAt: $receivedAt,
			collection: $collection,
			rkey: $rkey,
			uri: AtprotoIdentifiers::uri($did, $collection, $rkey),
			cid: $cid,
		);
	}

	public static function forAccount(string $source, string $did, DateTimeImmutable $receivedAt): self
	{
		return new self(
			source: $source,
			kind: AtprotoPendingKind::AccountUnavailable,
			did: $did,
			receivedAt: $receivedAt,
		);
	}

	/**
	 * The deduplication subject stored with the row.
	 */
	public function subject(): string
	{
		return $this->uri ?? $this->did;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'source' => $this->source,
			'kind' => $this->kind->value,
			'did' => $this->did,
			'subject' => $this->subject(),
			'collection' => $this->collection,
			'rkey' => $this->rkey,
			'uri' => $this->uri,
			'cid' => $this->cid,
			'attempts' => $this->attempts,
			'received_at' => $this->receivedAt->format(DATE_ATOM),
			'last_attempt_at' => $this->lastAttemptAt?->format(DATE_ATOM),
		];
	}
}
