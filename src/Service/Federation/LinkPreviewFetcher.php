<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Platform\Clock\MonotonicClock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Network\HostResolver;

use function max;
use function min;

/**
 * Fetches one remote HTML document for link preview metadata.
 *
 * URL, DNS, address, redirect and body-limit checks live in RemoteFetcher and
 * are shared with media and thread fetching. This class only supplies the
 * preview switch, tighter document limits and the stable
 * `link_preview_*` reasons.
 */
final class LinkPreviewFetcher
{
	public const CONFIG_APP = 'social';

	public const CONFIG_ENABLED = 'link_preview.enabled';

	public const CONFIG_MAX_BYTES = 'link_preview.max_bytes';

	public const CONFIG_TIMEOUT_SECONDS = 'link_preview.timeout_seconds';

	public const CONFIG_MAX_REDIRECTS = 'link_preview.max_redirects';

	public const DEFAULT_MAX_BYTES = 262_144;

	public const MAX_BYTES = 1_048_576;

	public const DEFAULT_TIMEOUT_SECONDS = 10;

	public const MAX_TIMEOUT_SECONDS = 30;

	public const DEFAULT_MAX_REDIRECTS = 3;

	public const MAX_REDIRECTS = 5;

	private const ACCEPT = 'text/html,application/xhtml+xml';

	private readonly RemoteFetcher $fetcher;

	public function __construct(
		BoundedHttpClient $http,
		HostResolver $resolver,
		private readonly Config $config,
		?MonotonicClock $monotonicClock = null,
	) {
		$this->fetcher = $monotonicClock !== null
			? new RemoteFetcher($http, $resolver, $monotonicClock)
			: new RemoteFetcher($http, $resolver);
	}

	public function enabled(): bool
	{
		return $this->config->getBool(self::CONFIG_APP, self::CONFIG_ENABLED, true);
	}

	/**
	 * @throws RemoteFetchException with a stable `link_preview_*` reason
	 */
	public function fetch(string $url): RemoteFetchResult
	{
		if (!$this->enabled()) {
			throw new RemoteFetchException(
				'link_preview_disabled',
				'Link preview fetching is disabled.',
			);
		}

		try {
			return $this->fetcher->fetch(
				$url,
				self::ACCEPT,
				$this->timeoutSeconds(),
				$this->maxBytes(),
				$this->maxRedirects(),
			);
		} catch (RemoteFetchException $exception) {
			throw new RemoteFetchException(
				'link_preview_' . $exception->reason,
				$exception->getMessage(),
			);
		}
	}

	private function maxBytes(): int
	{
		$configured = $this->config->getInt(
			self::CONFIG_APP,
			self::CONFIG_MAX_BYTES,
			self::DEFAULT_MAX_BYTES,
		);

		return max(1, min(self::MAX_BYTES, $configured));
	}

	private function timeoutSeconds(): int
	{
		$configured = $this->config->getInt(
			self::CONFIG_APP,
			self::CONFIG_TIMEOUT_SECONDS,
			self::DEFAULT_TIMEOUT_SECONDS,
		);

		return max(1, min(self::MAX_TIMEOUT_SECONDS, $configured));
	}

	private function maxRedirects(): int
	{
		$configured = $this->config->getInt(
			self::CONFIG_APP,
			self::CONFIG_MAX_REDIRECTS,
			self::DEFAULT_MAX_REDIRECTS,
		);

		return max(0, min(self::MAX_REDIRECTS, $configured));
	}
}
