<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Platform\Clock\MonotonicClock;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Service\Federation\RemoteFetcher;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\MutableMonotonicClock;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\TestCase;

use function array_map;

final class RemoteFetcherTest extends TestCase
{
	public function testTheDeadlineCapsEveryRedirectHopAndRefusesTheHopAfterExpiry(): void
	{
		$clock = new MutableMonotonicClock();
		$http = new FakeHttpClient();
		$http->queueResponseFactory(static function (string $method, string $url, array $headers, string $body) use ($clock): HttpResponse {
			$clock->advance(6.0);

			return new HttpResponse(302, ['location' => '/second']);
		});
		$http->queueResponseFactory(static function (string $method, string $url, array $headers, string $body) use ($clock): HttpResponse {
			$clock->advance(6.0);

			return new HttpResponse(302, ['location' => '/third']);
		});
		$http->queueResponse(new HttpResponse(200, ['content-type' => 'text/html'], 'done'));

		try {
			$this->fetcher($http, $clock)->fetch(
				'https://remote.example/start',
				'text/html',
				10,
				1_048_576,
				5,
			);
			self::fail('The fetch should have exceeded its overall time budget.');
		} catch (RemoteFetchException $exception) {
			self::assertSame('timeout', $exception->reason);
			self::assertSame(
				'The remote document fetch exceeded its overall time budget.',
				$exception->getMessage(),
			);
		}

		self::assertSame(
			[10, 4],
			array_map(static fn (array $request): int => $request['timeout'], $http->requests),
		);
		self::assertCount(2, $http->requests);
	}

	public function testFastRedirectsKeepTheConfiguredPerHopTimeout(): void
	{
		$clock = new MutableMonotonicClock();
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(302, ['location' => '/second']));
		$http->queueResponse(new HttpResponse(302, ['location' => '/third']));
		$http->queueResponse(new HttpResponse(200, ['content-type' => 'text/html'], 'done'));

		$result = $this->fetcher($http, $clock)->fetch(
			'https://remote.example/start',
			'text/html',
			10,
			1_048_576,
			5,
		);

		self::assertSame('done', $result->body);
		self::assertSame(
			[10, 10, 10],
			array_map(static fn (array $request): int => $request['timeout'], $http->requests),
		);
		self::assertCount(3, $http->requests);
	}

	public function testNonRedirectHttpErrorsKeepTheirReason(): void
	{
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(404));

		try {
			$this->fetcher($http, new MutableMonotonicClock())->fetch(
				'https://remote.example/missing',
				'text/html',
				10,
				1_048_576,
				5,
			);
			self::fail('The fetch should have failed.');
		} catch (RemoteFetchException $exception) {
			self::assertSame('http_error', $exception->reason);
		}

		self::assertCount(1, $http->requests);
	}

	private function fetcher(FakeHttpClient $http, MonotonicClock $clock): RemoteFetcher
	{
		return new RemoteFetcher(
			$http,
			new TestHostResolver([
				'remote.example' => ['93.184.216.34'],
			]),
			$clock,
		);
	}
}
