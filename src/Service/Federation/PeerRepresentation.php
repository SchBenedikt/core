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
use AlohaSocial\Core\Platform\Config\Config;

/**
 * Decides how one inbox's copy of a post is serialized, from cached peer
 * capability only.
 *
 * A peer that identifies as PeerTube gets the `Video` object shape; Pixelfed
 * and everyone else get the `Note` with its media attachment. A peer whose
 * software is unknown, unclassified or whose NodeInfo answer is stale falls
 * back to the administrator's `social/federation.publish_video_objects`
 * setting — the explicit default for "we do not know better".
 *
 * The lookup is a cache read: publishing never triggers a NodeInfo request.
 * Refreshing the cache is {@see PeerCapabilityRefresher}'s job, scheduled by
 * the host off the publish path.
 */
final class PeerRepresentation
{
	public const CONFIG_APP = 'social';

	public const CONFIG_PUBLISH_VIDEO_OBJECTS = 'federation.publish_video_objects';

	private const PEERTUBE = 'peertube';

	private const PIXELFED = 'pixelfed';

	public function __construct(
		private readonly ?PeerCapabilityStore $capabilities,
		private readonly Config $config,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Whether the inbox's server should receive a `Video` object for a
	 * video-only post. Always false for an inbox that names no host.
	 */
	public function publishesVideoObjects(string $inboxUrl): bool
	{
		$host = PeerCapability::hostOfUrl($inboxUrl);
		if ($host === null) {
			return $this->defaultRepresentation();
		}

		$capability = $this->capabilities?->find($host);
		$software = $capability !== null && $this->isFresh($capability)
			? $capability->software
			: null;

		return match ($software) {
			self::PEERTUBE => true,
			self::PIXELFED => false,
			default => $this->defaultRepresentation(),
		};
	}

	/**
	 * The administrator's default for peers the cache cannot classify.
	 */
	private function defaultRepresentation(): bool
	{
		return $this->config->getBool(
			self::CONFIG_APP,
			self::CONFIG_PUBLISH_VIDEO_OBJECTS,
			false,
		);
	}

	private function isFresh(PeerCapability $capability): bool
	{
		$age = $this->clock->now()->getTimestamp() - $capability->checkedAt->getTimestamp();

		return $age >= 0 && $age < PeerCapabilityStore::TTL_SECONDS;
	}
}
