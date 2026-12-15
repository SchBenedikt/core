<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Support;

use function is_array;
use function mb_substr;
use function parse_url;
use function preg_replace;
use function preg_replace_callback;
use function strtolower;
use function trim;

/**
 * Scrubs credential-shaped material out of free-text error messages before
 * they are stored or surfaced in diagnostics.
 *
 * Truncation alone is not sanitization: an exception message can carry a
 * URL with embedded credentials or a query token, a Bearer header, or a
 * `key=value` secret. URLs keep only scheme, host and path; bearer tokens,
 * authorization/cookie values, key-shaped assignments and JWTs are
 * replaced with a stable marker. Hosts remain responsible for their own
 * log sinks, but anything the core itself persists (job last_error labels,
 * sync checkpoint errors) passes through here first so no host can leak it
 * by displaying a stored value verbatim.
 */
final class ErrorRedactor
{
	public const REDACTED = '[redacted]';

	public static function text(string $value, int $limit): string
	{
		$value = preg_replace_callback(
			'~[a-z][a-z0-9+.-]*://[^\s<>"\']+~i',
			static function (array $match): string {
				$parts = parse_url($match[0]);
				if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
					return self::REDACTED;
				}
				$path = $parts['path'] ?? '';

				return strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']) . $path;
			},
			$value,
		) ?? $value;
		$value = preg_replace(
			'/(authorization|cookie|set-cookie|x-api-key)\s*[:=]\s*[^\r\n,;]+/i',
			'$1: ' . self::REDACTED,
			$value,
		) ?? $value;
		$value = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer ' . self::REDACTED, $value) ?? $value;
		$value = preg_replace(
			'/(["\']?(?:password|passwd|secret|client_secret|access_token|refresh_token|api_key|apikey|private_key|token)["\']?\s*[:=]\s*)["\']?[^"\'\s,;&}]+/i',
			'$1' . self::REDACTED,
			$value,
		) ?? $value;
		$value = preg_replace('/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/', self::REDACTED, $value) ?? $value;

		return trim(mb_substr($value, 0, $limit));
	}
}
