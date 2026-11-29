<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Atproto\Pds\PdsDirectory;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcOperation;
use RuntimeException;

/**
 * A PLC directory that records every submitted operation in order.
 *
 * Tests assert on {@see $submitted} to prove operation sequencing — for
 * example that a move-in publishes exactly the staged, rotation-signed
 * operation and nothing else.
 */
final class FakePdsDirectory implements PdsDirectory
{
	/** @var list<PdsPlcOperation> */
	public array $submitted = [];

	public bool $fail = false;

	public function submit(PdsPlcOperation $operation): void
	{
		$this->submitted[] = $operation;
		if ($this->fail) {
			throw new RuntimeException('PLC directory unavailable.');
		}
	}
}
