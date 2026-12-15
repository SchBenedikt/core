<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain\Atproto\Pds;

use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsIdentity;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsBlob;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsCommit;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsError;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsEvent;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRecord;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsSchema;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Protocol\Atproto\Repository\Car;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Protocol\Atproto\Repository\DagCbor;
use AlohaSocial\Core\Protocol\Atproto\Repository\Mst;
use AlohaSocial\Core\Protocol\Atproto\Repository\RepoCommit;
use AlohaSocial\Core\Protocol\Atproto\Tid;
use AlohaSocial\Core\Security\OpenSslSecretBox;
use AlohaSocial\Core\Support\Time;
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
	/** @return array<string, array{PdsRepository, ?Connection}> */
	public static function repositories(): array
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$connection = new PdoConnection($pdo);
		PdsSchema::create($connection);

		return [
			'in-memory' => [new InMemoryPdsRepository(), null],
			'pdo' => [new PdoPdsRepository($connection), $connection],
		];
	}

	#[DataProvider('repositories')]
	public function testNamedSequencesAreMonotonicAndNumberEvents(PdsRepository $repository): void
	{
		self::assertSame(0, $repository->sequenceValue('firehose'));
		self::assertSame(0, $repository->sequenceValue('never-set'));

		$repository->raiseSequenceTo('firehose', 41);
		self::assertSame(41, $repository->sequenceValue('firehose'));

		// Raising never lowers: a destination ahead of the export wins.
		$repository->raiseSequenceTo('firehose', 7);
		self::assertSame(41, $repository->sequenceValue('firehose'));

		// Event numbering continues from the raised counter in both
		// implementations (cutover imports restore the counter after
		// replaying renumbered events).
		$stored = $repository->appendEvent(new PdsEvent(
			0,
			'did:plc:alice',
			'bafy-commit',
			'rev1',
			'',
			[],
			'',
			[],
			'2026-11-11T14:40:00Z',
		));
		self::assertSame(42, $stored->seq);
		self::assertSame(42, $repository->sequenceValue('firehose'));
	}

	#[DataProvider('repositories')]
	public function testDeleteIdentityRemovesStateAndAppendsDeletionEvent(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$this->createPost($service, 'one', 'first');

		self::assertFalse($repository->deleteIdentity('did:plc:unknown'));
		self::assertTrue($repository->deleteIdentity(
			$did,
			PdsEvent::accountDeleted(0, $did, '2026-11-11T15:00:00Z'),
		));

		self::assertNull($repository->identityByDid($did));
		self::assertSame([], $repository->keys($did));
		self::assertSame(0, $repository->countRecords($did));
		self::assertSame([], $repository->commits($did));

		// The deletion is observable on the firehose and history is kept.
		$events = $repository->eventsAfter(0, 100);
		self::assertNotEmpty($events);
		$last = $events[array_key_last($events)];
		self::assertSame($did, $last->did);
		self::assertSame('', $last->rev);
		self::assertSame('deleted', $last->sinceRev);

		self::assertFalse($repository->deleteIdentity($did));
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
	#[DataProvider('repositories')]
	public function testIdentitiesPageWalksInDidOrder(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$dids = [$did];
		foreach (['bob', 'carol'] as $user) {
			$dids[] = (string) $service->createIdentity($user)['did'];
		}
		sort($dids, SORT_STRING);

		$firstPage = $repository->identitiesPage(2, null);
		self::assertSame([$dids[0], $dids[1]], array_map(static fn (PdsIdentity $identity): string => $identity->did, $firstPage));

		$secondPage = $repository->identitiesPage(2, $dids[1]);
		self::assertSame([$dids[2]], array_map(static fn (PdsIdentity $identity): string => $identity->did, $secondPage));
		self::assertSame([], $repository->identitiesPage(2, $dids[2]));
		// An empty cursor means "from the start", as the other pages do.
		self::assertSame(
			array_map(static fn (PdsIdentity $identity): string => $identity->did, $firstPage),
			array_map(static fn (PdsIdentity $identity): string => $identity->did, $repository->identitiesPage(2, '')),
		);
	}

	#[DataProvider('repositories')]
	public function testPlcOperationSingleReads(PdsRepository $repository): void
	{
		[, $did] = $this->world($repository);

		self::assertSame(1, $repository->countPlcOperations($did));
		$genesis = $repository->latestPlcOperation($did);
		self::assertNotNull($genesis);
		self::assertSame(1, $genesis->seq);
		self::assertSame(
			$genesis->cid->toString(),
			$repository->plcOperationByCid($did, $genesis->cid->toString())?->cid->toString(),
		);
		self::assertNull($repository->plcOperationByCid($did, Cid::forData('unknown')->toString()));
		self::assertNull($repository->plcOperationByCid('did:plc:other', $genesis->cid->toString()));
		self::assertSame(0, $repository->countPlcOperations('did:plc:other'));
		self::assertNull($repository->latestPlcOperation('did:plc:other'));
	}

	#[DataProvider('repositories')]
	public function testListReposPagesInDidOrderWithoutDuplicates(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$dids = [$did];
		foreach (['bob', 'carol'] as $user) {
			$dids[] = (string) $service->createIdentity($user)['did'];
		}
		sort($dids, SORT_STRING);

		$firstPage = $service->listRepos(2);
		self::assertSame([$dids[0], $dids[1]], array_column($firstPage['repos'], 'did'));
		self::assertSame($dids[1], $firstPage['cursor'] ?? null);

		$secondPage = $service->listRepos(2, (string) $firstPage['cursor']);
		self::assertSame([$dids[2]], array_column($secondPage['repos'], 'did'));
		self::assertArrayNotHasKey('cursor', $secondPage);
	}

	private function decodeChunks(iterable $chunks): Car
	{
		return Car::decode(implode('', iterator_to_array($chunks, false)));
	}

	/** @return array{NativePdsService, string, OpenSslSecretBox, FrozenClock} */
	private function world(PdsRepository $repository, array $syncConfig = []): array
	{
		$secretBox = OpenSslSecretBox::fromBase64Key(OpenSslSecretBox::generateKey());
		$clock = new FrozenClock(new DateTimeImmutable('2026-11-29T00:00:00Z'));
		$service = new NativePdsService(
			new ArrayConfig(['social' => [
				'atproto.pds.enabled' => 'true',
				'atproto.pds.public_url' => 'https://pds.example',
				'atproto.pds.handle_domain' => 'pds.example',
				...$syncConfig,
			]]),
			$repository,
			$secretBox,
			$clock,
			new InMemoryBlobStore(),
		);

		return [$service, (string) $service->createIdentity('alice')['did'], $secretBox, $clock];
	}

	#[DataProvider('repositories')]
	public function testListMissingBlobsUsesTheLiveIndex(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$uploaded = $service->uploadBlob('alice', 'image/png', 'present-bytes');
		$presentCid = $uploaded['blob']['ref']['$link'];
		$missingCid = Cid::forBlob('missing-bytes')->toString();

		$service->createRecord('alice', [
			'collection' => 'app.test.item',
			'rkey' => 'with-files',
			'record' => [
				'$type' => 'app.test.item',
				'files' => [$this->blobRef($presentCid), $this->blobRef($missingCid)],
			],
		]);

		$missing = $service->listMissingBlobs('alice', $did);
		self::assertSame([['cid' => $missingCid, 'recordUri' => 'at://' . $did . '/app.test.item/with-files']], $missing['blobs']);
		self::assertArrayNotHasKey('cursor', $missing);

		// Rewriting the record without the missing reference (but with
		// the uploaded one) clears it from the index in the same commit.
		$service->putRecord('alice', [
			'collection' => 'app.test.item',
			'rkey' => 'with-files',
			'record' => [
				'$type' => 'app.test.item',
				'files' => [$this->blobRef($presentCid)],
			],
		]);
		self::assertSame([], $service->listMissingBlobs('alice', $did)['blobs']);

		// Deleting the last referencing record removes the reference too.
		$service->createRecord('alice', [
			'collection' => 'app.test.item',
			'rkey' => 'transient',
			'record' => [
				'$type' => 'app.test.item',
				'files' => [$this->blobRef($missingCid)],
			],
		]);
		self::assertCount(1, $service->listMissingBlobs('alice', $did)['blobs']);
		$service->deleteRecord('alice', ['collection' => 'app.test.item', 'rkey' => 'transient']);
		self::assertSame([], $service->listMissingBlobs('alice', $did)['blobs']);
	}

	#[DataProvider('repositories')]
	public function testListMissingBlobsBackfillsPreIndexRecords(PdsRepository $repository, ?Connection $connection = null): void
	{
		[$service, $did, $secretBox, $clock] = $this->world($repository);
		$missingCid = Cid::forBlob('legacy-missing-bytes')->toString();

		// Write one record the pre-index way: a direct commit with no
		// blob-reference rows, as every repository did before the index.
		$identity = $repository->identityByDid($did);
		self::assertNotNull($identity);
		$previous = $repository->commitByCid($did, $identity->head->toString());
		self::assertNotNull($previous);
		$signing = $repository->key($did, $identity->signingKeyId);
		self::assertNotNull($signing);

		$cbor = DagCbor::encode([
			'$type' => 'app.test.item',
			'files' => [[
				'$type' => 'blob',
				'ref' => Cid::forBlob('legacy-missing-bytes'),
				'mimeType' => 'image/png',
				'size' => 21,
			]],
		]);
		$recordCid = Cid::forData($cbor);
		$record = new PdsRecord(
			$did,
			'app.test.item',
			'legacy',
			$recordCid,
			$cbor,
			'2026-11-29T00:00:00Z',
			'2026-11-29T00:00:00Z',
		);
		$mst = Mst::withBlockLoader(
			$previous->dataCid,
			fn (string $cid): ?string => $repository->block($did, $cid),
		)->updated(['app.test.item/legacy' => $recordCid]);
		$rev = Tid::forRecord($clock->now(), $did . '|backfill-test');
		$commit = RepoCommit::sign($did, $rev, $previous->cid, $mst['root'], $secretBox->open($signing->sealedPrivateKey));
		$blocks = $mst['blocks'];
		$blocks[$recordCid->toString()] = $cbor;
		$blocks[$commit->cid()->toString()] = $commit->bytes();
		$storedCommit = new PdsCommit(
			$did,
			$commit->cid(),
			$identity->seq + 1,
			$rev,
			$mst['root'],
			$previous->cid,
			$signing->id,
			$commit->bytes(),
			Time::format($clock->now()),
		);
		$repository->applyCommit(
			$identity->withHead($commit->cid(), $rev, $identity->seq + 1, Time::format($clock->now())),
			$storedCommit,
			$blocks,
			[$record],
			[],
			null,
		);

		// Simulate the pre-index deployment state: no marker, no rows.
		$this->clearBlobReferenceIndex($repository, $connection, $did);
		self::assertFalse($repository->blobReferenceIndexReady($did));

		$missing = $service->listMissingBlobs('alice', $did);
		self::assertSame(
			[['cid' => $missingCid, 'recordUri' => 'at://' . $did . '/app.test.item/legacy']],
			$missing['blobs'],
		);
		self::assertTrue($repository->blobReferenceIndexReady($did), 'backfill marks the index ready');
		// Second call serves from the index with the same answer.
		self::assertSame($missing, $service->listMissingBlobs('alice', $did));
	}

	/** @return array<string, mixed> */
	private function blobRef(string $cid): array
	{
		return [
			'$type' => 'blob',
			'ref' => ['$link' => $cid],
			'mimeType' => 'image/png',
			'size' => 13,
		];
	}

	private function clearBlobReferenceIndex(PdsRepository $repository, ?Connection $connection, string $did): void
	{
		if ($connection !== null) {
			$connection->execute('DELETE FROM ' . PdsSchema::BLOB_REF_TABLE . ' WHERE did = ?', [$did]);
			$connection->execute('DELETE FROM ' . PdsSchema::META_TABLE . ' WHERE did = ?', [$did]);

			return;
		}
		$refs = new \ReflectionProperty($repository, 'blobRefs');
		$all = $refs->getValue($repository);
		unset($all[$did]);
		$refs->setValue($repository, $all);
		$meta = new \ReflectionProperty($repository, 'meta');
		$allMeta = $meta->getValue($repository);
		unset($allMeta[$did]);
		$meta->setValue($repository, $allMeta);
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
