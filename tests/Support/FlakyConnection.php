<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;

/**
 * A connection decorator that can fail exactly one write statement.
 *
 * Repositories that bundle several statements into one transaction — the
 * poll vote insert is vote row plus two counter updates — cannot be
 * exercised through the queue probe, because they never touch the job
 * queue. Wrapping their connection reproduces a mid-transaction failure:
 * the armed `execute` throws after earlier statements in the same unit of
 * work already ran, so only the transaction boundary can keep the write
 * atomic. Reads are not counted; only `execute` ordinals are.
 */
final class FlakyConnection implements Connection
{
	private int $executes = 0;

	private ?int $failAtExecute = null;

	private bool $failed = false;

	public function __construct(
		private readonly Connection $inner,
	) {
	}

	/**
	 * Counts writes from zero and arms the failure at the given 1-based
	 * execute ordinal. A null ordinal disarms the connection.
	 */
	public function armExecuteFailure(?int $failAtExecute): void
	{
		$this->executes = 0;
		$this->failAtExecute = $failAtExecute;
		$this->failed = false;
	}

	public function executes(): int
	{
		return $this->executes;
	}

	public function execute(string $sql, array $parameters = []): int
	{
		$this->executes++;

		if (!$this->failed && $this->failAtExecute !== null && $this->executes === $this->failAtExecute) {
			$this->failed = true;

			throw new DatabaseException('The injected connection failure at execute ' . $this->executes . '.');
		}

		return $this->inner->execute($sql, $parameters);
	}

	public function fetchAll(string $sql, array $parameters = []): array
	{
		return $this->inner->fetchAll($sql, $parameters);
	}

	public function fetchOne(string $sql, array $parameters = []): ?array
	{
		return $this->inner->fetchOne($sql, $parameters);
	}

	public function fetchValue(string $sql, array $parameters = []): mixed
	{
		return $this->inner->fetchValue($sql, $parameters);
	}

	public function transaction(callable $work): mixed
	{
		return $this->inner->transaction($work);
	}

	public function driver(): string
	{
		return $this->inner->driver();
	}
}
