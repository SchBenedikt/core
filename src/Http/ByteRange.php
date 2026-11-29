<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Http;

use function is_string;
use function max;
use function min;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

/**
 * Parses a single `Range: bytes=` request header per RFC 9110.
 *
 * Multi-range requests and malformed headers are ignored (the full `200`
 * answer stands); a well-formed but unsatisfiable range reports `416` so the
 * caller can answer `416` with `Content-Range: bytes *` and the total size.
 */
final class ByteRange
{
	public const STATUS_OK = 200;

	public const STATUS_PARTIAL = 206;

	public const STATUS_UNSATISFIABLE = 416;

	/**
	 * @return array{0: int, 1: int, 2: int, 3: string|null}
	 *         [status, offset, length, Content-Range]
	 */
	public static function parse(mixed $header, int $size): array
	{
		if (!is_string($header)) {
			return [self::STATUS_OK, 0, max(0, $size), null];
		}

		$header = trim($header);
		if (!str_starts_with(strtolower($header), 'bytes=')) {
			return [self::STATUS_OK, 0, max(0, $size), null];
		}

		$spec = trim(substr($header, 6));
		if ($spec === '' || str_contains($spec, ',')) {
			return [self::STATUS_OK, 0, max(0, $size), null];
		}

		if (preg_match('/^(\d*)-(\d*)$/', $spec, $matches) !== 1 || ($matches[1] === '' && $matches[2] === '')) {
			return [self::STATUS_OK, 0, max(0, $size), null];
		}

		if ($matches[1] === '') {
			$suffix = (int) $matches[2];
			if ($suffix < 1) {
				return [self::STATUS_UNSATISFIABLE, 0, 0, null];
			}
			$offset = max(0, $size - $suffix);
			$length = $size - $offset;
		} else {
			$start = (int) $matches[1];
			$end = $matches[2] === '' ? $size - 1 : min((int) $matches[2], $size - 1);
			if ($start >= $size || $start > $end) {
				return [self::STATUS_UNSATISFIABLE, 0, 0, null];
			}
			$offset = $start;
			$length = $end - $start + 1;
		}

		return [
			self::STATUS_PARTIAL,
			$offset,
			$length,
			'bytes ' . $offset . '-' . ($offset + $length - 1) . '/' . $size,
		];
	}
}
