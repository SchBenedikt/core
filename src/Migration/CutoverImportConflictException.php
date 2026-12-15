<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

use RuntimeException;

/**
 * Internal control flow for the importer: raised inside the transaction
 * runner's unit of work when the destination already holds different
 * state for an exported record, so the runner rolls the whole import
 * back. {@see CutoverImporter::importJson()} catches it and reports the
 * conflicts instead of letting it escape.
 *
 * @internal
 */
final class CutoverImportConflictException extends RuntimeException
{
	/**
	 * @param list<string> $conflicts
	 */
	public function __construct(
		public readonly array $conflicts,
	) {
		parent::__construct('Cutover import conflicts: ' . implode(' ', $conflicts));
	}
}
