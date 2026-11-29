<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Support;

use function filter_var;
use function function_exists;
use function idn_to_ascii;
use function in_array;
use function is_int;
use function is_string;
use function parse_url;
use function rtrim;
use function strtolower;
use function trim;

use const FILTER_VALIDATE_URL;
use const IDNA_DEFAULT;
use const INTL_IDNA_VARIANT_UTS46;

/**
 * Absolute http(s) URL checks shared by federation trust boundaries.
 *
 * {@see self::sameServer()} answers the collection-ownership question: an
 * actor's followers or following collection only counts when it lives on the
 * actor's own server — the same host and port. Scheme is not compared, matching
 * the reference behaviour; the effective port already separates http from
 * https in practice.
 */
final class HttpUrl
{
	public static function isHttpUrl(string $value): bool
	{
		if ($value === '' || trim($value) !== $value) {
			return false;
		}

		if (filter_var($value, FILTER_VALIDATE_URL) === false) {
			return false;
		}

		$scheme = parse_url($value, PHP_URL_SCHEME);
		$host = parse_url($value, PHP_URL_HOST);

		return is_string($scheme)
			&& in_array(strtolower($scheme), ['http', 'https'], true)
			&& is_string($host)
			&& $host !== '';
	}

	/**
	 * Whether two absolute URLs name the same server: equal host and equal
	 * effective port, where a missing port means the scheme default.
	 */
	public static function sameServer(string $a, string $b): bool
	{
		$left = parse_url($a);
		$right = parse_url($b);
		if (!is_array($left) || !is_array($right)) {
			return false;
		}

		$leftHost = self::host($left);
		$rightHost = self::host($right);
		if ($leftHost === null || $rightHost === null || $leftHost !== $rightHost) {
			return false;
		}

		return self::port($left) !== null && self::port($left) === self::port($right);
	}

	/**
	 * @param array<string, mixed> $parts
	 */
	private static function host(array $parts): ?string
	{
		$host = $parts['host'] ?? null;
		if (!is_string($host) || $host === '') {
			return null;
		}

		$host = strtolower(rtrim(trim($host), '.'));
		if (function_exists('idn_to_ascii')) {
			$ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
			if (is_string($ascii) && $ascii !== '') {
				$host = strtolower($ascii);
			}
		}

		return $host;
	}

	/**
	 * @param array<string, mixed> $parts
	 */
	private static function port(array $parts): ?int
	{
		$port = $parts['port'] ?? null;
		if (is_int($port)) {
			return $port;
		}

		$scheme = $parts['scheme'] ?? null;
		if (!is_string($scheme)) {
			return null;
		}

		return match (strtolower($scheme)) {
			'https' => 443,
			'http' => 80,
			default => null,
		};
	}
}
