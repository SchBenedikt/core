<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\TransactionRunner;

use function count;

/**
 * A {@see Connection} decorator that counts statements and rows.
 *
 * Budget tests pin query counts instead of wall-clock time, which makes them
 * deterministic on any hardware; the row tally is the observable proxy for
 * how much a statement returned (timeline SQL bounds its own scans with
 * LIMIT, so returned rows approximate scanned rows). `statements` keeps the
 * SQL of the current window so a benchmark can run EXPLAIN QUERY PLAN on
 * exactly what a feed path issued.
 */
final class CountingConnection implements Connection, TransactionRunner
{
	public int $queries = 0;

	public int $rows = 0;

	/**
	 * @var list<string>
	 */
	public array $statements = [];

	private const MAX_STATEMENTS = 500;

	public function __construct(
		private readonly Connection $inner,
	) {
	}

	public function reset(): void
	{
		$this->queries = 0;
		$this->rows = 0;
		$this->statements = [];
	}

	public function execute(string $sql, array $parameters = []): int
	{
		++$this->queries;
		$this->record($sql);
		$affected = $this->inner->execute($sql, $parameters);
		$this->rows += $affected;

		return $affected;
	}

	public function fetchAll(string $sql, array $parameters = []): array
	{
		++$this->queries;
		$this->record($sql);
		$rows = $this->inner->fetchAll($sql, $parameters);
		$this->rows += count($rows);

		return $rows;
	}

	public function fetchOne(string $sql, array $parameters = []): ?array
	{
		++$this->queries;
		$this->record($sql);
		$row = $this->inner->fetchOne($sql, $parameters);
		$this->rows += $row === null ? 0 : 1;

		return $row;
	}

	public function fetchValue(string $sql, array $parameters = []): mixed
	{
		++$this->queries;
		$this->record($sql);
		$value = $this->inner->fetchValue($sql, $parameters);
		$this->rows += $value === null ? 0 : 1;

		return $value;
	}

	public function transaction(callable $work): mixed
	{
		return $this->inner->transaction($work);
	}

	public function driver(): string
	{
		return $this->inner->driver();
	}

	private function record(string $sql): void
	{
		if (count($this->statements) < self::MAX_STATEMENTS) {
			$this->statements[] = $sql;
		}
	}
}
