<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain\Atproto\Pds;

use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsBlob;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsError;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsSchema;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\Atproto\Repository\Car;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Protocol\Atproto\Repository\Mst;
use AlohaSocial\Core\Protocol\Atproto\Repository\RepoCommit;
use AlohaSocial\Core\Security\OpenSslSecretBox;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The export-facing reads the CAR paths use: single blocks, commit
 * lookups by CID/rev and blob pages, plus snapshot pinning of exports.
 * Both implementations must agree — these reads exist so a getRepo or
 * listBlobs request never materializes the whole repository, and a
 * pinned export never observes a concurrent write.
 */
final class PdsRepositoryExportPagingTest extends TestCase
{
	/** @return array<string, array{PdsRepository}> */
	public static function repositories(): array
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$connection = new PdoConnection($pdo);
		PdsSchema::create($connection);

		return [
			'in-memory' => [new InMemoryPdsRepository()],
			'pdo' => [new PdoPdsRepository($connection)],
		];
	}

	#[DataProvider('repositories')]
	public function testFullExportIsPinnedAgainstConcurrentWrites(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$this->createPost($service, 'one', 'first');
		$this->createPost($service, 'two', 'second');

		$pinnedHead = $service->getLatestCommit($did)['cid'];
		$keysAtPin = array_keys($repository->records($did));
		sort($keysAtPin, SORT_STRING);

		// Start the export, consume only the header, then write while
		// the stream is suspended mid-flight.
		$collected = '';
		$concurrentCid = '';
		foreach ($service->getRepoChunks($did) as $chunk) {
			$collected .= $chunk;
			if ($concurrentCid === '') {
				$concurrentCid = $this->createPost($service, 'three', 'concurrent');
			}
		}

		$car = Car::decode($collected);
		self::assertSame($pinnedHead, $car->root->toString(), 'the CAR roots at the pinned head');
		self::assertArrayNotHasKey($concurrentCid, $car->blocks, 'the concurrent record block must not leak into the snapshot');
		$commit = RepoCommit::decode($car->blocks[$car->root->toString()]);
		$mstKeys = array_keys((new Mst($commit->data, $car->blocks))->all());
		sort($mstKeys, SORT_STRING);
		self::assertSame($keysAtPin, $mstKeys, 'the snapshot tree is exactly the pinned record set');
		self::assertNull($repository->block($did, Cid::forData('not stored')->toString()));
	}

	#[DataProvider('repositories')]
	public function testDiffExportIsPinnedAgainstConcurrentWrites(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$this->createPost($service, 'one', 'first');
		$revAtOne = $service->getLatestCommit($did)['rev'];
		$twoCid = $this->createPost($service, 'two', 'second');

		$pinnedHead = $service->getLatestCommit($did)['cid'];

		$collected = '';
		$concurrentCid = '';
		foreach ($service->getRepoChunks($did, $revAtOne) as $chunk) {
			$collected .= $chunk;
			if ($concurrentCid === '') {
				$concurrentCid = $this->createPost($service, 'three', 'concurrent');
			}
		}

		$car = Car::decode($collected);
		self::assertSame($pinnedHead, $car->root->toString());
		self::assertArrayHasKey($twoCid, $car->blocks, 'the diff carries the pre-pin change');
		self::assertArrayNotHasKey($concurrentCid, $car->blocks, 'the concurrent record block must not leak into the diff');
	}

	#[DataProvider('repositories')]
	public function testCommitLookupsByCidAndRev(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$this->createPost($service, 'one', 'first');
		$this->createPost($service, 'two', 'second');

		$commits = $repository->commits($did);
		self::assertCount(3, $commits, 'genesis plus two record commits');

		$first = $commits[0];
		$last = $commits[2];
		self::assertSame($last->cid->toString(), $repository->commitByCid($did, $last->cid->toString())?->cid->toString());
		self::assertSame($first->rev, $repository->commitByRev($did, $first->rev)?->rev);
		self::assertSame($last->rev, $repository->commitByRev($did, $last->rev)?->rev);
		self::assertNull($repository->commitByCid($did, Cid::forData('unknown')->toString()));
		self::assertNull($repository->commitByRev($did, 'no-such-rev'));
		self::assertNull($repository->commitByCid('did:plc:other', $last->cid->toString()));
	}

	#[DataProvider('repositories')]
	public function testBlobsPageWalksInCidOrder(PdsRepository $repository): void
	{
		[, $did] = $this->world($repository);
		$cids = [];
		foreach (['blob-c', 'blob-a', 'blob-b'] as $label) {
			$cid = Cid::forData($label)->toString();
			$cids[] = $cid;
			$repository->putBlob(new PdsBlob($did, $cid, 'image/png', 42, '2026-11-29T00:00:00Z'));
		}
		sort($cids, SORT_STRING);

		$firstPage = $repository->blobsPage($did, 2, null);
		self::assertSame($cids[0], $firstPage[0]->cid);
		self::assertSame($cids[1], $firstPage[1]->cid);

		$secondPage = $repository->blobsPage($did, 2, $cids[1]);
		self::assertSame([$cids[2]], array_map(static fn (PdsBlob $blob): string => $blob->cid, $secondPage));
		self::assertSame([], $repository->blobsPage($did, 2, $cids[2]));
		// An empty cursor means "from the start", as listBlobs always did.
		self::assertSame(
			array_map(static fn (PdsBlob $blob): string => $blob->cid, $firstPage),
			array_map(static fn (PdsBlob $blob): string => $blob->cid, $repository->blobsPage($did, 2, '')),
		);
	}

	#[DataProvider('repositories')]
	public function testGetRepoChunksConcatenateToTheStringExport(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$this->createPost($service, 'one', 'first');
		$this->createPost($service, 'two', 'second');

		$chunks = iterator_to_array($service->getRepoChunks($did));
		self::assertGreaterThan(1, count($chunks), 'header plus at least one block chunk');
		self::assertSame($service->getRepo($did), implode('', $chunks));
	}

	#[DataProvider('repositories')]
	public function testGetRepoChunksValidatesEagerly(PdsRepository $repository): void
	{
		[$service] = $this->world($repository);

		// The call itself must fail (not the first iteration): handlers
		// rely on eager validation to answer with an error status
		// before any byte is streamed.
		$this->expectException(PdsError::class);
		$service->getRepoChunks('did:plc:does-not-exist');
	}

	#[DataProvider('repositories')]
	public function testGetRepoTempStreamIsBoundedAndRewound(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$this->createPost($service, 'one', 'first');

		$stream = $service->getRepoTempStream($did);
		try {
			self::assertSame(0, ftell($stream), 'temp stream is rewound for the caller');
			self::assertSame($service->getRepo($did), stream_get_contents($stream));
		} finally {
			fclose($stream);
		}

		$limited = $service->getRepoTempStream($did, null, 1_000_000);
		fclose($limited);

		try {
			$service->getRepoTempStream($did, null, 10);
			self::fail('a 10-byte limit must refuse this export');
		} catch (InvalidArgumentException $exception) {
			self::assertStringContainsString('exceeds the size limit', $exception->getMessage());
		}
	}

	#[DataProvider('repositories')]
	public function testDiffWithinBudgetsOmitsUnchangedRecords(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$oneCid = $this->createPost($service, 'one', 'first');
		$revAtOne = $service->getLatestCommit($did)['rev'];
		$twoCid = $this->createPost($service, 'two', 'second');

		$car = $this->decodeChunks($service->getRepoChunks($did, $revAtOne));

		self::assertArrayHasKey($twoCid, $car->blocks);
		self::assertArrayNotHasKey($oneCid, $car->blocks, 'unchanged record blocks stay out of a diff');
	}

	#[DataProvider('repositories')]
	public function testDiffFallsBackToFullExportWhenAncestorBudgetExceeded(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository, ['atproto.sync.diff_ancestor_steps' => '2']);
		$oneCid = $this->createPost($service, 'one', 'first');
		$revAtOne = $service->getLatestCommit($did)['rev'];
		for ($index = 0; $index < 5; ++$index) {
			$this->createPost($service, 'later-' . $index, 'later ' . $index);
		}

		$car = $this->decodeChunks($service->getRepoChunks($did, $revAtOne));

		self::assertSame($service->getLatestCommit($did)['cid'], $car->root->toString());
		self::assertArrayHasKey($oneCid, $car->blocks, 'budget fallback exports the full repository');
	}

	#[DataProvider('repositories')]
	public function testDiffFallsBackWhenDeadlineBudgetIsZero(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository, ['atproto.sync.diff_deadline_ms' => '0']);
		$oneCid = $this->createPost($service, 'one', 'first');
		$revAtOne = $service->getLatestCommit($did)['rev'];
		$this->createPost($service, 'two', 'second');

		$car = $this->decodeChunks($service->getRepoChunks($did, $revAtOne));

		self::assertArrayHasKey($oneCid, $car->blocks, 'zero deadline budget falls back to a full export');
	}

	#[DataProvider('repositories')]
	public function testDiffFallsBackWhenOldCidBudgetExceeded(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository, ['atproto.sync.diff_old_cids' => '1']);
		$oneCid = $this->createPost($service, 'one', 'first');
		$this->createPost($service, 'two', 'second');
		$revAtTwo = $service->getLatestCommit($did)['rev'];
		$this->createPost($service, 'three', 'third');

		$car = $this->decodeChunks($service->getRepoChunks($did, $revAtTwo));

		self::assertArrayHasKey($oneCid, $car->blocks, 'old-CID budget fallback exports the full repository');
	}

	#[DataProvider('repositories')]
	public function testDiffFallsBackWhenBlockLoadBudgetExceeded(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository, ['atproto.sync.diff_block_loads' => '2']);
		$oneCid = $this->createPost($service, 'one', 'first');
		$revAtOne = $service->getLatestCommit($did)['rev'];
		$this->createPost($service, 'two', 'second');
		$this->createPost($service, 'three', 'third');

		$car = $this->decodeChunks($service->getRepoChunks($did, $revAtOne));

		self::assertArrayHasKey($oneCid, $car->blocks, 'block-load budget fallback exports the full repository');
	}

	/** @param iterable<string> $chunks */
	private function decodeChunks(iterable $chunks): Car
	{
		return Car::decode(implode('', iterator_to_array($chunks, false)));
	}

	/** @return array{NativePdsService, string} */
	private function world(PdsRepository $repository, array $syncConfig = []): array
	{
		$service = new NativePdsService(
			new ArrayConfig(['social' => [
				'atproto.pds.enabled' => 'true',
				'atproto.pds.public_url' => 'https://pds.example',
				'atproto.pds.handle_domain' => 'pds.example',
				...$syncConfig,
			]]),
			$repository,
			OpenSslSecretBox::fromBase64Key(OpenSslSecretBox::generateKey()),
			new FrozenClock(new DateTimeImmutable('2026-11-29T00:00:00Z')),
		);

		return [$service, (string) $service->createIdentity('alice')['did']];
	}

	private function createPost(NativePdsService $service, string $rkey, string $text): string
	{
		$result = $service->createRecord('alice', [
			'collection' => 'app.bsky.feed.post',
			'rkey' => $rkey,
			'record' => [
				'$type' => 'app.bsky.feed.post',
				'text' => $text,
				'createdAt' => '2026-11-29T00:00:00Z',
			],
		]);

		return (string) $result['cid'];
	}
}
