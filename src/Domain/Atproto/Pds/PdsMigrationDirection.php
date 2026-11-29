<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

/**
 * Which side of an AT Protocol account move a migration checkpoint drives.
 *
 * `MoveIn` provisions the DID here, imports the repository CAR, transfers the
 * referenced blobs and publishes the PLC operation that re-points the DID
 * document. `MoveOut` only prepares and verifies the export package; it never
 * deletes or deactivates the repository.
 */
enum PdsMigrationDirection: string
{
	case MoveIn = 'move_in';
	case MoveOut = 'move_out';
}
