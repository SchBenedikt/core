<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

/**
 * The immutable result of one cutover import run.
 *
 * `rejected` means validation failed and nothing was written.
 * `conflict` means validation passed but the destination already
 * held different state for a record the export carries; without a
 * transaction runner the remaining records were still imported and
 * a re-run after fixing the export converges, with a runner the
 * whole import rolled back (`rolled_back`). `imported` counts are
 * the rows actually written by this run; `skipped` counts rows the
 * destination already held byte-identically (idempotent re-runs).
 * `deferredSections` names export sections this importer slice does
 * not write yet — they are reported, never silently dropped.
 */
final readonly class CutoverImportReport
{
	public const STATUS_IMPORTED = 'imported';

	public const STATUS_REJECTED = 'rejected';

	public const STATUS_CONFLICT = 'conflict';

	public const STATUS_ROLLED_BACK = 'rolled_back';

	/**
	 * @param array<string, int> $imported section => rows written by this run
	 * @param array<string, int> $skipped section => rows already present identically
	 * @param list<string> $conflicts
	 * @param list<string> $deferredSections
	 */
	public function __construct(
		public MigrationReport $validation,
		public array $imported = [],
		public array $skipped = [],
		public array $conflicts = [],
		public array $deferredSections = [],
		public bool $rolledBack = false,
	) {
	}

	public static function rejected(MigrationReport $validation): self
	{
		return new self($validation);
	}

	public function accepted(): bool
	{
		return $this->validation->passed() && $this->conflicts === [] && !$this->rolledBack;
	}

	/**
	 * @return self::STATUS_*
	 */
	public function status(): string
	{
		if ($this->rolledBack) {
			return self::STATUS_ROLLED_BACK;
		}
		if (!$this->validation->passed()) {
			return self::STATUS_REJECTED;
		}
		if ($this->conflicts !== []) {
			return self::STATUS_CONFLICT;
		}

		return self::STATUS_IMPORTED;
	}

	public function exitCode(): int
	{
		return $this->accepted() ? 0 : 1;
	}
}
