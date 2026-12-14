<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Api\AtprotoFeedHandler;
use AlohaSocial\Core\Api\NotificationPolicyHandler;
use AlohaSocial\Core\Api\NotificationRequestActionHandler;
use AlohaSocial\Core\Api\PdsXrpcHandler;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Notification\InMemoryConversationMuteRepository;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationPolicyRepository;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationRepository;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationSenderRepository;
use AlohaSocial\Core\Domain\Notification\NullNotificationRelationships;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Route;
use AlohaSocial\Core\Http\XrpcException;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Security\OpenSslSecretBox;
use AlohaSocial\Core\Service\Atproto\AtprotoFeedService;
use AlohaSocial\Core\Service\Notification\NotificationPolicyService;
use AlohaSocial\Core\Service\NotificationService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Multi-route handlers dispatch on the kernel-bound route name, never on
 * paths re-declared beside the contract: renaming a path in the manifest
 * must not strand a registered route behind a handler-side 404, and a
 * real path with an unknown bound name must not dispatch.
 */
final class RouteNameDispatchTest extends TestCase
{
	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(new DateTimeImmutable('2026-11-29T00:00:00Z'));
	}

	public function testXrpcDispatchFollowsBoundRouteNameNotPath(): void
	{
		[$handler, $did] = $this->pdsHandler();
		$request = (new Request('GET', '/renamed/list-repos', userId: 'alice'))
			->withAttribute('route', new Route('xrpc.sync.listRepos', 'GET', '/renamed/list-repos', PdsXrpcHandler::class));

		$response = $handler->handle($request);

		self::assertSame(200, $response->status);
		self::assertSame($did, $response->decodedBody()['repos'][0]['did']);
	}

	public function testXrpcDispatchDerivesNameFromPathWithoutBoundRoute(): void
	{
		[$handler, $did] = $this->pdsHandler();

		$response = $handler->handle(new Request('GET', '/xrpc/com.atproto.sync.listRepos', userId: 'alice'));

		self::assertSame(200, $response->status);
		self::assertSame($did, $response->decodedBody()['repos'][0]['did']);
	}

	public function testXrpcUnknownBoundNameIs404EvenAtRealPath(): void
	{
		[$handler] = $this->pdsHandler();
		$request = (new Request('GET', '/xrpc/com.atproto.sync.listRepos', userId: 'alice'))
			->withAttribute('route', new Route('xrpc.sync.doesNotExist', 'GET', '/xrpc/com.atproto.sync.listRepos', PdsXrpcHandler::class));

		try {
			$handler->handle($request);
			self::fail('Expected an unknown bound route name to 404.');
		} catch (XrpcException $exception) {
			self::assertSame(404, $exception->status);
		}
	}

	public function testFeedDispatchFollowsBoundRouteNameNotPath(): void
	{
		$handler = $this->feedHandler();
		$request = (new Request('GET', '/renamed/feeds', userId: 'alice'))
			->withAttribute('route', new Route('atproto.feeds.list', 'GET', '/renamed/feeds', AtprotoFeedHandler::class));

		try {
			$handler->handle($request);
			self::fail('Expected the service-layer refusal (no reader configured).');
		} catch (HttpException $exception) {
			// 503 = dispatch reached the list action and the service; a
			// path-based dispatch on the renamed path would 404 instead.
			self::assertSame(503, $exception->status);
			self::assertSame('atproto_not_configured', $exception->errorCode);
		}
	}

	public function testFeedUnknownBoundNameIs404EvenAtRealPath(): void
	{
		$handler = $this->feedHandler();
		$request = (new Request('GET', '/api/v1/atproto/feeds', userId: 'alice'))
			->withAttribute('route', new Route('atproto.feeds.unknown', 'GET', '/api/v1/atproto/feeds', AtprotoFeedHandler::class));

		try {
			$handler->handle($request);
			self::fail('Expected an unknown bound route name to 404.');
		} catch (HttpException $exception) {
			self::assertSame(404, $exception->status);
		}
	}

	public function testNotificationPolicyDispatchFollowsBoundRouteNameNotPath(): void
	{
		$handler = $this->notificationPolicyHandler();
		$request = (new Request('GET', '/renamed/policy', userId: 'alice'))
			->withAttribute('route', new Route('notifications.policy', 'GET', '/renamed/policy', NotificationPolicyHandler::class));

		$response = $handler->handle($request);

		self::assertSame(200, $response->status);
		self::assertArrayHasKey('policy', $response->decodedBody());
	}

	public function testNotificationRequestActionDispatchFollowsBoundRouteNameNotPath(): void
	{
		$handler = new NotificationRequestActionHandler($this->notificationService());
		$request = (new Request('POST', '/renamed/accept', userId: 'alice'))
			->withAttribute('id', 'missing-request')
			->withAttribute('route', new Route('notifications.requests.accept', 'POST', '/renamed/accept', NotificationRequestActionHandler::class));

		try {
			$handler->handle($request);
			self::fail('Expected the unknown request id to 404 from the service layer.');
		} catch (HttpException $exception) {
			// Dispatch reached acceptSender (unknown id), not the route
			// 404 a path-based dispatch would have answered here.
			self::assertSame('Notification request not found.', $exception->getMessage());
		}
	}

	public function testNotificationPolicyWithoutBoundNameIs404(): void
	{
		$handler = $this->notificationPolicyHandler();

		// Previously every non-GET method (and a bare GET) dispatched by
		// method alone; without a bound contract route there is no
		// dispatch at all.
		try {
			$handler->handle(new Request('GET', '/api/v1/notifications/policy', userId: 'alice'));
			self::fail('Expected an unbound request to 404.');
		} catch (HttpException $exception) {
			self::assertSame(404, $exception->status);
		}
	}

	/** @return array{PdsXrpcHandler, string} */
	private function pdsHandler(): array
	{
		$service = new NativePdsService(
			new ArrayConfig(['social' => [
				'atproto.pds.enabled' => 'true',
				'atproto.pds.public_url' => 'https://pds.example',
				'atproto.pds.handle_domain' => 'pds.example',
			]]),
			new InMemoryPdsRepository(),
			OpenSslSecretBox::fromBase64Key(OpenSslSecretBox::generateKey()),
			$this->clock,
			new InMemoryBlobStore(),
		);
		$did = (string) $service->createIdentity('alice')['did'];

		return [new PdsXrpcHandler($service), $did];
	}

	private function feedHandler(): AtprotoFeedHandler
	{
		$service = new AtprotoFeedService(
			null,
			null,
			new InMemoryAtprotoFeedSubscriptionRepository(),
			null,
			$this->clock,
		);

		return new AtprotoFeedHandler($service);
	}

	private function notificationPolicyHandler(): NotificationPolicyHandler
	{
		return new NotificationPolicyHandler($this->notificationService());
	}

	private function notificationService(): NotificationService
	{
		$policyService = new NotificationPolicyService(
			new InMemoryNotificationPolicyRepository(),
			new InMemoryNotificationSenderRepository(),
			new InMemoryConversationMuteRepository(),
			new NullNotificationRelationships(),
			$this->clock,
		);

		return new NotificationService(
			new InMemoryNotificationRepository(),
			$this->clock,
			policy: $policyService,
		);
	}
}
