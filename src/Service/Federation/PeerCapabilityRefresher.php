<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\PeerCapability;
use AlohaSocial\Core\Domain\Federation\PeerCapabilityStore;
use AlohaSocial\Core\Platform\Clock\Clock;
use JsonException;

use function is_array;
use function is_string;
use function json_decode;
use function mb_strtolower;
use function str_starts_with;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Refreshes one host's entry in the peer-capability cache from its NodeInfo.
 *
 * This is the only place that asks a peer what it runs, and it is never on
 * the publish path: a host schedules it (cron, worker, or after an inbox
 * interaction) and delivery only ever reads what was stored. A fetch or
 * parse failure is still recorded as a fresh "software unknown" row, so a
 * dead or NodeInfo-less peer is not re-asked on every pass — the row simply
 * expires back to the configured default's care after the TTL.
 */
final class PeerCapabilityRefresher
{
	private const TIMEOUT_SECONDS = 5;

	private const MAX_BYTES = 131_072;

	private const MAX_REDIRECTS = 2;

	private const WELL_KNOWN = '/.well-known/nodeinfo';

	public function __construct(
		private readonly PeerCapabilityStore $capabilities,
		private readonly RemoteFetcher $fetcher,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Fetches `https://{host}/.well-known/nodeinfo`, follows its schema link
	 * and stores the declared `software.name`. Returns false when nothing
	 * could be learned; the miss is still cached.
	 */
	public function refresh(string $host, string $scheme = 'https'): bool
	{
		$host = PeerCapability::normalizeHost($host);
		$base = $scheme . '://' . $host;

		$software = $this->softwareName($base);

		try {
			$this->capabilities->put(new PeerCapability(
				host: $host,
				software: $software,
				checkedAt: $this->clock->now(),
			));
		} catch (\InvalidArgumentException) {
			// A software name outside the normalized alphabet is not worth a
			// row; the next refresh tries again.
			return false;
		}

		return $software !== null;
	}

	/**
	 * The declared software name, or null when the peer does not say or the
	 * fetch fails. The well-known document only links to the versioned
	 * NodeInfo; the software name lives in that document.
	 */
	private function softwareName(string $base): ?string
	{
		try {
			$index = json_decode(
				$this->fetcher->fetch(
					$base . self::WELL_KNOWN,
					'application/json',
					self::TIMEOUT_SECONDS,
					self::MAX_BYTES,
					self::MAX_REDIRECTS,
				)->body,
				true,
				64,
				JSON_THROW_ON_ERROR,
			);
		} catch (RemoteFetchException | JsonException) {
			return null;
		}

		if (!is_array($index) || !is_array($index['links'] ?? null)) {
			return null;
		}

		// Any schema version carries the same software block; the last same-
		// host link wins, matching how servers order their link sets.
		$document = null;
		foreach ($index['links'] as $link) {
			$href = is_array($link) ? ($link['href'] ?? null) : null;
			if (is_string($href) && str_starts_with($href, $base . '/')) {
				$document = $href;
			}
		}

		if ($document === null) {
			return null;
		}

		try {
			$nodeinfo = json_decode(
				$this->fetcher->fetch(
					$document,
					'application/json',
					self::TIMEOUT_SECONDS,
					self::MAX_BYTES,
					self::MAX_REDIRECTS,
				)->body,
				true,
				64,
				JSON_THROW_ON_ERROR,
			);
		} catch (RemoteFetchException | JsonException) {
			return null;
		}

		$name = is_array($nodeinfo) ? ($nodeinfo['software']['name'] ?? null) : null;
		if (!is_string($name)) {
			return null;
		}

		$name = mb_strtolower(trim($name));

		return $name === '' ? null : $name;
	}
}
