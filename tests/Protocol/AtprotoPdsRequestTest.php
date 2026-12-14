<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Protocol;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Protocol\Atproto\AtprotoPdsRequest;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use PHPUnit\Framework\TestCase;

final class AtprotoPdsRequestTest extends TestCase
{
	public function testSendWithoutGuardFailsClosedBeforeAnyRequest(): void
	{
		$http = new FakeHttpClient();
		$request = new AtprotoPdsRequest($http);

		try {
			$request->send('GET', 'https://pds.example/xrpc/test', $this->account());
			self::fail('Expected the unguarded send to fail closed.');
		} catch (HttpClientException $exception) {
			self::assertStringContainsString('guarded', $exception->getMessage());
		}
		self::assertSame([], $http->requests);
	}

	public function testSendWithUnboundedClientFailsClosed(): void
	{
		$http = new class implements HttpClient {
			public function request(string $method, string $url, array $headers = [], string $body = '', int $timeoutSeconds = 10): HttpResponse
			{
				throw new HttpClientException('unbounded fake must not be called');
			}
		};
		$request = new AtprotoPdsRequest($http, null, new FederationTargetGuard());

		try {
			$request->send('GET', 'https://pds.example/xrpc/test', $this->account());
			self::fail('Expected the unbounded-client send to fail closed.');
		} catch (HttpClientException $exception) {
			self::assertStringContainsString('guarded', $exception->getMessage());
		}
	}

	public function testSendRefusesALiteralPrivateDestination(): void
	{
		$http = new FakeHttpClient();
		$request = new AtprotoPdsRequest($http, null, new FederationTargetGuard());

		try {
			$request->send('GET', 'https://127.0.0.1/xrpc/test', $this->account());
			self::fail('Expected the loopback destination to be refused.');
		} catch (HttpClientException $exception) {
			self::assertStringContainsString('not allowed', $exception->getMessage());
		}
		self::assertSame([], $http->requests);
	}

	public function testSendPinsToGuardValidatedAddressesWithABodyCap(): void
	{
		$http = new FakeHttpClient();
		$http->queueResponse(new HttpResponse(200, [], '{}'));
		$guard = new FederationTargetGuard(new TestHostResolver(['pds.example' => ['93.184.216.34']]));
		$request = new AtprotoPdsRequest($http, null, $guard);

		$response = $request->send('GET', 'https://pds.example/xrpc/test', $this->account());

		self::assertSame(200, $response->status);
		self::assertSame(['93.184.216.34'], $http->requests[0]['resolved_ips']);
		self::assertSame(AtprotoPdsRequest::MAX_RESPONSE_BYTES, $http->requests[0]['max_bytes']);
	}

	private function account(): AtprotoAccount
	{
		return new AtprotoAccount(
			'did:plc:alice',
			'alice.test',
			'https://pds.example',
			'secret-token',
		);
	}
}
