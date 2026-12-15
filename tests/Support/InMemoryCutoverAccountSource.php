<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Migration\CutoverAccountSource;

/**
 * Fixed-row {@see CutoverAccountSource} for contract tests and demos.
 *
 * @implements CutoverAccountSource
 */
final class InMemoryCutoverAccountSource implements CutoverAccountSource
{
	/**
	 * @param list<array{legacy_user_id: string, local_user_id: string, actor_url: string, key_id: string}> $rows
	 */
	public function __construct(
		private readonly array $rows,
	) {
	}

	public function accountRows(): array
	{
		return $this->rows;
	}

	public function localUserIds(): array
	{
		return array_map(static fn (array $row): string => $row['local_user_id'], $this->rows);
	}
}
