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
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Security\OpenSslSecretBox;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The export-facing reads the CAR paths page through: single blocks,
 * block pages, commit lookups by CID/rev and blob pages. Both
 * implementations must agree — the paged reads exist so a getRepo or
 * listBlobs request never materializes the whole repository.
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
	public function testBlocksPageWalksEveryBlockExactlyOnce(PdsRepository $repository): void
	{
		[$service, $did] = $this->world($repository);
		$this->createPost($service, 'one', 'first');
		$this->createPost($service, 'two', 'second');
		$this->createPost($service, 'three', 'third');

		$expected = array_keys($repository->blocks($did));
		sort($expected, SORT_STRING);
		self::assertNotEmpty($expected);

		$walked = [];
		$cursor = null;
		$pages = 0;
		while (true) {
			$page = $repository->blocksPage($did, 2, $cursor);
			if ($page === []) {
				break;
			}
			++$pages;
			self::assertLessThanOrEqual(2, count($page));
			foreach ($page as $cid => $bytes) {
				$walked[] = $cid;
				self::assertSame($bytes, $repository->block($did, $cid));
				$cursor = $cid;
			}
		}

		self::assertSame($expected, $walked, 'pages cover every block once, in CID order');
		self::assertGreaterThan(1, $pages, 'the walk really paged');
		self::assertNull($repository->block($did, Cid::forData('not stored')->toString()));
		self::assertNull($repository->block('did:plc:other', $expected[0]));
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

	/** @return array{NativePdsService, string} */
	private function world(PdsRepository $repository): array
	{
		$service = new NativePdsService(
			new ArrayConfig(['social' => [
				'atproto.pds.enabled' => 'true',
				'atproto.pds.public_url' => 'https://pds.example',
				'atproto.pds.handle_domain' => 'pds.example',
			]]),
			$repository,
			OpenSslSecretBox::fromBase64Key(OpenSslSecretBox::generateKey()),
			new FrozenClock(new DateTimeImmutable('2026-11-29T00:00:00Z')),
		);

		return [$service, (string) $service->createIdentity('alice')['did']];
	}

	private function createPost(NativePdsService $service, string $rkey, string $text): void
	{
		$service->createRecord('alice', [
			'collection' => 'app.bsky.feed.post',
			'rkey' => $rkey,
			'record' => [
				'$type' => 'app.bsky.feed.post',
				'text' => $text,
				'createdAt' => '2026-11-29T00:00:00Z',
			],
		]);
	}
}
