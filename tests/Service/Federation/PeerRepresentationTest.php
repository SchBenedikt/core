<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InMemoryPeerCapabilityStore;
use AlohaSocial\Core\Domain\Federation\PeerCapability;
use AlohaSocial\Core\Domain\Federation\PeerCapabilityStore;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\Federation\PeerRepresentation;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The per-inbox representation choice.
 *
 * Cached peer capability decides; a miss, a stale row or an unclassified
 * software name all fall back to the administrator's configured default.
 * The lookup is a cache read — nothing here may fetch.
 */
final class PeerRepresentationTest extends TestCase
{
	private const NOW = '2026-11-11T10:00:00Z';

	private FrozenClock $clock;

	private InMemoryPeerCapabilityStore $capabilities;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse(self::NOW));
		$this->capabilities = new InMemoryPeerCapabilityStore();
	}

	public function testAPeertubePeerGetsVideoObjects(): void
	{
		$this->capabilities->put($this->capability('video.example', 'peertube'));

		self::assertTrue($this->representation()->publishesVideoObjects('https://video.example/inbox'));
	}

	public function testAPixelfedPeerKeepsTheNote(): void
	{
		$this->capabilities->put($this->capability('pix.example', 'pixelfed'));

		self::assertFalse($this->representation()->publishesVideoObjects('https://pix.example/inbox'));
	}

	public function testAnUnknownSoftwareUsesTheConfiguredDefault(): void
	{
		$this->capabilities->put($this->capability('friendica.example', 'friendica'));

		self::assertFalse($this->representation()->publishesVideoObjects('https://friendica.example/inbox'));
		self::assertTrue(
			$this->representation(['social' => ['federation.publish_video_objects' => 'true']])
				->publishesVideoObjects('https://friendica.example/inbox'),
		);
	}

	public function testAMissingEntryUsesTheConfiguredDefault(): void
	{
		self::assertFalse($this->representation()->publishesVideoObjects('https://nobody.example/inbox'));
		self::assertTrue(
			$this->representation(['social' => ['federation.publish_video_objects' => 'true']])
				->publishesVideoObjects('https://nobody.example/inbox'),
		);
	}

	public function testAStaleEntryFallsBackToTheDefault(): void
	{
		$this->capabilities->put(new PeerCapability(
			host: 'video.example',
			software: 'peertube',
			checkedAt: Time::parse(self::NOW)->modify('-' . (PeerCapabilityStore::TTL_SECONDS + 1) . ' seconds'),
		));

		self::assertFalse($this->representation()->publishesVideoObjects('https://video.example/inbox'));
		self::assertTrue(
			$this->representation(['social' => ['federation.publish_video_objects' => 'true']])
				->publishesVideoObjects('https://video.example/inbox'),
		);
	}

	public function testASoftwarelessFreshEntryUsesTheDefault(): void
	{
		$this->capabilities->put($this->capability('silent.example', null));

		self::assertFalse($this->representation()->publishesVideoObjects('https://silent.example/inbox'));
		self::assertTrue(
			$this->representation(['social' => ['federation.publish_video_objects' => 'true']])
				->publishesVideoObjects('https://silent.example/inbox'),
		);
	}

	public function testAnInboxWithoutAHostUsesTheDefault(): void
	{
		self::assertFalse($this->representation()->publishesVideoObjects('not a url'));
		self::assertTrue(
			$this->representation(['social' => ['federation.publish_video_objects' => 'true']])
				->publishesVideoObjects('not a url'),
		);
	}

	public function testTheInboxHostIgnoresCaseAndPort(): void
	{
		$this->capabilities->put($this->capability('video.example', 'peertube'));

		self::assertTrue($this->representation()->publishesVideoObjects('https://VIDEO.example:443/inbox'));
	}

	public function testWithoutAStoreEverythingUsesTheDefault(): void
	{
		$representation = new PeerRepresentation(null, new ArrayConfig(), $this->clock);

		self::assertFalse($representation->publishesVideoObjects('https://video.example/inbox'));
	}

	private function capability(string $host, ?string $software): PeerCapability
	{
		return new PeerCapability($host, $software, $this->clock->now());
	}

	/**
	 * @param array<string, array<string, string>> $values
	 */
	private function representation(array $values = []): PeerRepresentation
	{
		return new PeerRepresentation(
			$this->capabilities,
			new ArrayConfig($values),
			$this->clock,
		);
	}
}
