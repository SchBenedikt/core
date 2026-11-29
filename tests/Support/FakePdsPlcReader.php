<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcReader;

/**
 * A PLC directory read port that answers from a fixture map.
 *
 * Tests stage the DID document the directory "currently" resolves; leaving a
 * DID out simulates the propagation lag a real move-in verify must tolerate.
 */
final class FakePdsPlcReader implements PdsPlcReader
{
	/**
	 * @var array<string, array<string, mixed>|null>
	 */
	public array $documents = [];

	public function document(string $did): ?array
	{
		return $this->documents[$did] ?? null;
	}
}
