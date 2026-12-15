<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

/**
 * The result of one cutover export run: the neutral dataset plus
 * the sections that were omitted because the port set cannot
 * enumerate them. Omission is explicit so an operator never
 * mistakes a partial export for a complete cutover.
 */
final readonly class CutoverExportReport
{
	/**
	 * @param array<string, mixed> $dataset the v22 export document
	 * @param list<string> $omittedSections sections with no enumerable read side (or no port)
	 */
	public function __construct(
		public array $dataset,
		public array $omittedSections = [],
	) {
	}

	/**
	 * @return array<string, int> declared row counts per section
	 */
	public function counts(): array
	{
		$counts = [];
		foreach (($this->dataset['counts'] ?? []) as $section => $count) {
			if (is_string($section) && is_int($count)) {
				$counts[$section] = $count;
			}
		}

		return $counts;
	}
}
