<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

/**
 * A tiny deterministic generator for seeded test sequences.
 *
 * Property-style suites replay the same operation stream on every run; a
 * plain LCG keeps that stream identical across processes without pulling in
 * a random extension or a fixture file. The seed is reported with every
 * failure so a replay names the exact stream that broke.
 */
final class SeededRandom
{
	private int $state;

	public function __construct(private readonly int $seed)
	{
		// The zero state is a fixed point of the recurrence; move it.
		$this->state = $seed === 0 ? 0x9E3779B9 : $seed;
	}

	public function seed(): int
	{
		return $this->seed;
	}

	/**
	 * An integer in [0, $max). $max must be positive.
	 */
	public function next(int $max): int
	{
		// Numerical Recipes LCG; the modulus is 2^31 so the sequence is
		// stable on every platform PHP runs on.
		$this->state = ($this->state * 1103515245 + 12345) % 2147483648;

		return $this->state % $max;
	}

	public function chance(int $percent): bool
	{
		return $this->next(100) < $percent;
	}
}
