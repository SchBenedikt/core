<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use DateTimeImmutable;
use InvalidArgumentException;

use function is_string;
use function mb_strlen;
use function mb_strtolower;
use function parse_url;
use function preg_match;
use function trim;

/**
 * What one remote host last said about itself, from its NodeInfo document.
 *
 * The capability cache exists so delivery can pick a per-peer object
 * representation without a discovery call on the publish path: a row is
 * written by an explicit refresh and read, never fetched, when a post is
 * queued. `software` is the normalized `software.name` value, or null when
 * the document did not say — a fetched "unknown" is still a fresh answer and
 * must not be re-asked on every publish.
 */
final readonly class PeerCapability
{
	public const MAX_HOST_LENGTH = 255;

	public const MAX_SOFTWARE_LENGTH = 64;

	public readonly string $host;

	public readonly ?string $software;

	public function __construct(
		string $host,
		?string $software,
		public readonly DateTimeImmutable $checkedAt,
	) {
		$this->host = self::normalizeHost($host);

		if ($software !== null) {
			$software = mb_strtolower(trim($software));
			if ($software === '' || mb_strlen($software) > self::MAX_SOFTWARE_LENGTH
				|| preg_match('/^[a-z0-9][a-z0-9._-]*$/D', $software) !== 1
			) {
				throw new InvalidArgumentException('A peer software name is not valid.');
			}

			$this->software = $software;
		} else {
			$this->software = null;
		}
	}

	/**
	 * The cache key form of a host: lowercase, no port, no trailing dot.
	 *
	 * Inbox URLs may carry a port or mixed case; the capability belongs to
	 * the server, not to one spelling of its address.
	 */
	public static function normalizeHost(string $host): string
	{
		$host = mb_strtolower(trim($host));
		if ($host === '' || mb_strlen($host) > self::MAX_HOST_LENGTH
			|| preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $host) !== 1
		) {
			throw new InvalidArgumentException('A peer capability needs a valid host.');
		}

		return $host;
	}

	/**
	 * The host of an absolute http(s) URL in cache-key form, or null.
	 */
	public static function hostOfUrl(string $url): ?string
	{
		$host = parse_url($url, PHP_URL_HOST);
		if (!is_string($host) || trim($host) === '') {
			return null;
		}

		try {
			return self::normalizeHost($host);
		} catch (InvalidArgumentException) {
			return null;
		}
	}
}
