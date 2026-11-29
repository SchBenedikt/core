<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

/**
 * Read side of the PLC directory for migration verification.
 *
 * Separate from {@see PdsDirectory} (which only submits operations) so a host
 * can provide submission without read-back; move-in completion requires both,
 * because the DID document must be re-read after the cutover operation is
 * accepted.
 */
interface PdsPlcReader
{
	/**
	 * The resolved DID document, or null when the directory does not know the
	 * DID. Implementations throw on transport failure.
	 *
	 * @return array<string, mixed>|null
	 */
	public function document(string $did): ?array;
}
