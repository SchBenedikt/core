<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Jobs;

use InvalidArgumentException;

use function trim;

/**
 * The durable subject a job acts for.
 *
 * Account jobs carry `account`/`local-user-id`, so a deletion can cancel them
 * without guessing from a payload or relying on an owner column in the queue.
 * Jobs without a reliable subject stay global and are not cancelled by one
 * account's deletion.
 *
 * The optional `ref` is a second, indexed lookup dimension inside the
 * subject (for an AT Protocol publish job: the post id and target DID).
 * Delivery-status readers can then find one job by subject and ref in SQL
 * instead of scanning payloads, while cancellation still matches the plain
 * account subject: a subject with a ref cancels nothing by itself, because
 * {@see \AlohaSocial\Core\Jobs\PdoJobQueue::cancelBySubject()} compares the
 * subject id only.
 */
final readonly class JobSubject
{
	public const ACCOUNT = 'account';

	public const POLL = 'poll';

	public function __construct(
		public string $type,
		public string $id,
		public ?string $ref = null,
	) {
		if (trim($this->type) === '' || trim($this->id) === '') {
			throw new InvalidArgumentException('A job subject needs a type and an id.');
		}
		if ($this->ref !== null && (trim($this->ref) === '' || strlen($this->ref) > 255)) {
			throw new InvalidArgumentException('A job subject reference must be 1-255 characters.');
		}
	}

	public static function account(string $userId): self
	{
		return new self(self::ACCOUNT, $userId);
	}

	/**
	 * The same subject narrowed to one referenced object (post, target DID,
	 * …). Cancellation still uses the plain subject; the ref only makes the
	 * job findable without scanning its payload.
	 */
	public function withRef(string $ref): self
	{
		return new self($this->type, $this->id, $ref);
	}

	public static function poll(string $objectId): self
	{
		return new self(self::POLL, $objectId);
	}

	public function isAccount(): bool
	{
		return $this->type === self::ACCOUNT;
	}
}
