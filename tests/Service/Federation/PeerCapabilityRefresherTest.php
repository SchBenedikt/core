<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InMemoryPeerCapabilityStore;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Service\Federation\PeerCapabilityRefresher;
use AlohaSocial\Core\Service\Federation\RemoteFetcher;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\TestCase;

/**
 * The off-path NodeInfo refresh.
 *
 * The refresher is the only place that asks a peer what it runs; delivery
 * only ever reads what it stored. A failed fetch still leaves a fresh
 * "software unknown" row so the peer is not re-asked on every pass.
 */
final class PeerCapabilityRefresherTest extends TestCase
{
	private const NOW = '2026-11-11T10:00:00Z';

	private FakeHttpClient $http;

	private InMemoryPeerCapabilityStore $capabilities;

	protected function setUp(): void
	{
		$this->http = new FakeHttpClient();
		$this->capabilities = new InMemoryPeerCapabilityStore();
	}

	public function testARefreshStoresTheDeclaredSoftware(): void
	{
		$this->queueNodeInfo('PeerTube');

		$refresher = $this->refresher();

		self::assertTrue($refresher->refresh('video.example'));

		$stored = $this->capabilities->find('video.example');
		self::assertNotNull($stored);
		self::assertSame('peertube', $stored->software);
		self::assertSame(Time::format(Time::parse(self::NOW)), Time::format($stored->checkedAt));

		// The well-known document, then the linked NodeInfo document.
		self::assertCount(2, $this->http->requests);
		self::assertSame('https://video.example/.well-known/nodeinfo', $this->http->requests[0]['url']);
		self::assertSame('https://video.example/nodeinfo/2.0', $this->http->requests[1]['url']);
	}

	public function testARefreshWithoutASoftwareNameStoresAnUnknownAnswer(): void
	{
		$this->http->queueResponse(new HttpResponse(200, [], (string) json_encode([
			'links' => [[
				'rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.0',
				'href' => 'https://silent.example/nodeinfo/2.0',
			]],
		])));
		$this->http->queueResponse(new HttpResponse(200, [], (string) json_encode([
			'name' => 'silent.example',
		])));

		$refresher = $this->refresher();

		self::assertFalse($refresher->refresh('silent.example'));

		$stored = $this->capabilities->find('silent.example');
		self::assertNotNull($stored);
		self::assertNull($stored->software);
	}

	public function testAFailedFetchStillLeavesAFreshUnknownRow(): void
	{
		$this->http->queueResponse(new HttpResponse(404));

		$refresher = $this->refresher();

		self::assertFalse($refresher->refresh('gone.example'));

		$stored = $this->capabilities->find('gone.example');
		self::assertNotNull($stored);
		self::assertNull($stored->software);
	}

	public function testAnInvalidHostIsRefusedBeforeAnyFetch(): void
	{
		$refresher = $this->refresher();

		$this->expectException(\InvalidArgumentException::class);

		$refresher->refresh('not a host');
	}

	/**
	 * @throws \JsonException
	 */
	private function queueNodeInfo(string $software): void
	{
		$host = 'video.example';
		$this->http->queueResponse(new HttpResponse(200, [], (string) json_encode([
			'links' => [
				[
					'rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.0',
					'href' => 'https://' . $host . '/nodeinfo/2.0',
				],
			],
		], JSON_THROW_ON_ERROR)));
		$this->http->queueResponse(new HttpResponse(200, [], (string) json_encode([
			'name' => $host,
			'software' => ['name' => $software, 'version' => '1.0'],
		], JSON_THROW_ON_ERROR)));
	}

	private function refresher(): PeerCapabilityRefresher
	{
		return new PeerCapabilityRefresher(
			$this->capabilities,
			new RemoteFetcher(
				$this->http,
				new TestHostResolver([
					'video.example' => ['93.184.216.34'],
					'silent.example' => ['93.184.216.34'],
					'gone.example' => ['93.184.216.34'],
				]),
			),
			new FrozenClock(Time::parse(self::NOW)),
		);
	}
}
