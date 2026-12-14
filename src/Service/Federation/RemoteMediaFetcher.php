<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Platform\Clock\MonotonicClock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Network\HostResolver;

use function max;
use function min;

/**
 * Fetches one remote media object with the federation guard rails.
 *
 * URL, DNS, address, redirect and body-limit checks live in RemoteFetcher and
 * are shared with thread/context fetching. This class only supplies the media
 * switch, per-kind media limits and the stable `remote_media_*` reasons.
 *
 * The byte bound follows the advertised kind: an image stays at the image
 * limit while video and audio get their own ceilings, so a peer cannot make
 * the importer buffer an unbounded payload for a format that would be
 * rejected anyway.
 */
final class RemoteMediaFetcher
{
	public const CONFIG_APP = 'social';

	public const CONFIG_ENABLED = 'media.remote_fetch';

	public const CONFIG_MAX_BYTES = 'media.remote_max_bytes';

	public const CONFIG_TIMEOUT_SECONDS = 'media.remote_timeout_seconds';

	public const CONFIG_MAX_REDIRECTS = 'media.remote_max_redirects';

	public const DEFAULT_TIMEOUT_SECONDS = 10;

	public const MAX_TIMEOUT_SECONDS = 30;

	public const DEFAULT_MAX_REDIRECTS = 3;

	public const MAX_REDIRECTS = 5;

	/**
	 * Every format the guarded import accepts. The response still has to
	 * probe as one of them before it is stored; this header only tells the
	 * peer what we can consume.
	 */
	private const ACCEPT = 'image/jpeg, image/png, image/webp, image/gif,'
		. ' video/mp4, video/webm, audio/mpeg, audio/mp4, audio/ogg, audio/wav';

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
	 * @param MediaKind|null $kind the advertised kind, which selects the byte
	 *                             bound; null keeps the image bound
	 * @param string|null    $etag          a stored `ETag` for a conditional fetch
	 * @param string|null    $lastModified  a stored `Last-Modified` validator
	 * @param int|null       $timeoutSeconds optional caller-imposed deadline cap in
	 *                                       seconds (clamped to the configured ceiling);
	 *                                       the import budget uses it so a multi-attachment
	 *                                       post cannot outlive its job reservation
	 *
	 * @throws RemoteMediaException with a stable reason
	 */
	public function fetch(
		string $url,
		?MediaKind $kind = null,
		?string $etag = null,
		?string $lastModified = null,
		?int $timeoutSeconds = null,
	): RemoteMediaResult {
		if (!$this->enabled()) {
			throw new RemoteMediaException(
				'remote_media_disabled',
				'Remote media fetching is disabled.',
			);
		}

		$timeout = $this->timeoutSeconds();
		if ($timeoutSeconds !== null) {
			$timeout = max(1, min($timeout, $timeoutSeconds));
		}

		try {
			$result = $this->fetcher->fetch(
				$url,
				self::ACCEPT,
				$timeout,
				$this->maxBytes($kind ?? MediaKind::Image),
				$this->maxRedirects(),
				$etag,
				$lastModified,
			);
		} catch (RemoteFetchException $exception) {
			throw new RemoteMediaException(
				'remote_media_' . $exception->reason,
				$exception->getMessage(),
			);
		}

		return new RemoteMediaResult(
			$result->body,
			$result->contentType,
			$result->etag,
			$result->lastModified,
			$result->notModified,
		);
	}

	private function maxBytes(MediaKind $kind): int
	{
		$configured = $this->config->getInt(
			self::CONFIG_APP,
			self::CONFIG_MAX_BYTES,
			$kind->maxBytes(),
		);

		return max(1, min($kind->maxBytes(), $configured));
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
