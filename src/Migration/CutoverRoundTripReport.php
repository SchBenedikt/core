<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

/**
 * The outcome of an export -> validate -> re-import round trip
 * over one repository set (see {@see CutoverRunner::verifyRoundTrip()}).
 */
final readonly class CutoverRoundTripReport
{
	public function __construct(
		public CutoverExportReport $export,
		public MigrationReport $validation,
		public CutoverImportReport $import,
	) {
	}

	/**
	 * True when the export validated cleanly and re-importing it
	 * into the same repositories was accepted (everything already
	 * present skips; sections without ports stay deferred, which
	 * the import report names).
	 */
	public function passed(): bool
	{
		return $this->validation->passed() && $this->import->accepted();
	}

	public function exitCode(): int
	{
		return $this->passed() ? 0 : 1;
	}
}
