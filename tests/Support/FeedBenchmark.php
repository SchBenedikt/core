<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\PdoActivityLog;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use PDO;

use function array_map;
use function rawurlencode;

/**
 * Wires the feed benchmark fixture: a seeded SQLite database behind the
 * production `Application::forHost` assembly, with a {@see CountingConnection}
 * so every measured request reports its exact query and row cost.
 *
 * Shared by `bin/benchmark-feed` (measurement) and the PHPUnit budget test
 * (the CI gate) so both exercise identical code paths.
 */
final class FeedBenchmark
{
	/**
	 * @param array<string, mixed> $options forwarded to {@see FeedCorpus::seed}
	 *
	 * @return array{pdo: PDO, database: PdoConnection, counting: CountingConnection, app: Application, corpus: FeedCorpusSummary}
	 */
	public static function build(array $options = []): array
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$database = TestDatabase::create($pdo);
		$counting = new CountingConnection($database);

		$corpus = FeedCorpus::seed($counting, options: $options);
		$counting->reset();

		$clock = new FrozenClock(Time::parse('2026-11-02T00:00:00Z'));
		$actors = RemoteActors::fetcher(...array_map(
			static fn (string $actorId): RemoteActor => RemoteActors::actor(
				$actorId,
				$actorId . '/inbox',
			),
			$corpus->followedActors,
		));

		$app = Application::forHost(
			config: new ArrayConfig([
				'social' => [
					'instance.url' => 'https://localhost:8080',
					'instance.name' => 'Aloha Social',
					'mastodon.api' => 'false',
					'atproto.publish' => 'false',
				],
			]),
			database: $counting,
			httpClient: new FakeHttpClient(),
			signingKey: RsaKeyPair::generate(),
			localActors: new InMemoryActorDirectory($corpus->localActors),
			queue: new PdoJobQueue($counting, $clock, new RandomIdGenerator()),
			activityLog: new PdoActivityLog($counting),
			actorResolver: new InMemoryActorResolver(),
			blobStore: new InMemoryBlobStore(),
			clock: $clock,
			hostResolver: new TestHostResolver([
				'localhost' => ['127.0.0.1'],
			]),
			remoteActors: $actors,
		);

		return [
			'pdo' => $pdo,
			'database' => $database,
			'counting' => $counting,
			'app' => $app,
			'corpus' => $corpus,
		];
	}

	/**
	 * The feed paths every benchmark run measures, in report order.
	 *
	 * @return array<string, callable(FeedCorpusSummary): Request>
	 */
	public static function paths(): array
	{
		return [
			'home' => static fn (FeedCorpusSummary $corpus): Request => new Request(
				method: 'GET',
				path: '/api/v1/timelines/home',
				query: ['limit' => '20'],
				userId: $corpus->reader,
				scopes: ['read'],
			),
			'public' => static fn (FeedCorpusSummary $corpus): Request => new Request(
				method: 'GET',
				path: '/api/v1/timelines/public',
				query: ['limit' => '20'],
				userId: $corpus->reader,
				scopes: ['read'],
			),
			'tag' => static fn (FeedCorpusSummary $corpus): Request => new Request(
				method: 'GET',
				path: '/api/v1/timelines/tag/' . ($corpus->followedTags[0] ?? 'devops'),
				query: ['limit' => '20'],
				userId: $corpus->reader,
				scopes: ['read'],
			),
			'followed-tags' => static fn (FeedCorpusSummary $corpus): Request => new Request(
				method: 'GET',
				path: '/api/v1/timelines/followed_tags',
				query: ['limit' => '20'],
				userId: $corpus->reader,
				scopes: ['read'],
			),
			'remote-post' => static fn (FeedCorpusSummary $corpus): Request => new Request(
				method: 'GET',
				path: '/api/v1/remote-posts/' . rawurlencode((string) $corpus->remotePostObjectId),
				userId: $corpus->reader,
				scopes: ['read'],
			),
		];
	}

	/**
	 * Issues one request and returns the response with the query/row counters
	 * captured around it.
	 *
	 * @return array{response: Response, queries: int, rows: int}
	 */
	public static function measure(Application $app, CountingConnection $counting, Request $request): array
	{
		$counting->reset();
		$response = $app->handle($request);

		return [
			'response' => $response,
			'queries' => $counting->queries,
			'rows' => $counting->rows,
		];
	}
}
