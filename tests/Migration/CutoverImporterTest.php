<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Migration;

use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsBlob;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcOperation;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsSchema;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Migration\CutoverImportReport;
use AlohaSocial\Core\Migration\CutoverImporter;
use AlohaSocial\Core\Migration\CutoverValidator;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Protocol\Atproto\Repository\DagCbor;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function base64_encode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * The importer is validate-first and restartable: a failing export
 * writes nothing, a re-run skips what is already identical, and a
 * destination conflict either reports partial progress (no
 * transaction runner) or rolls the whole run back (with one).
 */
final class CutoverImporterTest extends TestCase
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
	public function testImportRecreatesIdentityAndWritesPlcOperationsAndBlobs(PdsRepository $repository, ?Connection $connection): void
	{
		$importer = $this->importer($repository, $connection);

		$report = $importer->importJson($this->exportJson());

		self::assertTrue($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_IMPORTED, $report->status());
		self::assertSame(1, $report->imported['atproto_pds_plc_operations'] ?? null);
		self::assertSame(1, $report->imported['atproto_pds_blobs'] ?? null);
		self::assertSame(1, $report->imported['atproto_pds_identities'] ?? null);
		self::assertSame(2, $report->imported['atproto_pds_keys'] ?? null);
		self::assertSame(1, $report->imported['atproto_pds_commits'] ?? null);
		self::assertSame(1, $report->imported['atproto_pds_blocks'] ?? null);
		self::assertNotContains('atproto_pds_identities', $report->deferredSections);
		self::assertNotNull($repository->identityByDid('did:plc:alice'));
		self::assertCount(2, $repository->keys('did:plc:alice'));

		$operation = $repository->plcOperationByCid('did:plc:alice', $this->plcCid());
		self::assertNotNull($operation);
		self::assertSame(1, $operation->seq);
		self::assertNotNull($repository->blob('did:plc:alice', $this->blobCid()));
	}

	#[DataProvider('repositories')]
	public function testReimportIsIdempotent(PdsRepository $repository, ?Connection $connection): void
	{
		$importer = $this->importer($repository, $connection);

		$importer->importJson($this->exportJson());
		$second = $importer->importJson($this->exportJson());

		self::assertTrue($second->accepted());
		self::assertSame(0, $second->imported['atproto_pds_plc_operations'] ?? null);
		self::assertSame(1, $second->skipped['atproto_pds_plc_operations'] ?? null);
		self::assertSame(0, $second->imported['atproto_pds_blobs'] ?? null);
		self::assertSame(1, $second->skipped['atproto_pds_blobs'] ?? null);
		self::assertSame(1, $second->skipped['atproto_pds_identities'] ?? null);
		self::assertSame(2, $second->skipped['atproto_pds_keys'] ?? null);
		self::assertNotNull($repository->identityByDid('did:plc:alice'));
		self::assertCount(1, $repository->plcOperations('did:plc:alice'));
		self::assertSame(1, $repository->countBlobs('did:plc:alice'));
	}

	#[DataProvider('repositories')]
	public function testAnIdentityWithoutAGenesisCommitStaysDeferred(PdsRepository $repository, ?Connection $connection): void
	{
		$dataset = $this->dataset();
		unset($dataset['atproto_pds_commits'], $dataset['atproto_pds_blocks'], $dataset['counts']['atproto_pds_commits'], $dataset['counts']['atproto_pds_blocks']);

		$report = $this->importer($repository, $connection)->importJson($this->encode($dataset));

		self::assertTrue($report->accepted());
		self::assertContains('atproto_pds_identities', $report->deferredSections);
		self::assertContains('atproto_pds_keys', $report->deferredSections);
		self::assertNull($repository->identityByDid('did:plc:alice'));
		// Single-record sections are unaffected by the deferral.
		self::assertNotNull($repository->blob('did:plc:alice', $this->blobCid()));
	}

	#[DataProvider('repositories')]
	public function testAnInvalidExportIsRejectedWithoutWrites(PdsRepository $repository, ?Connection $connection): void
	{
		$dataset = $this->dataset();
		$dataset['atproto_pds_blobs'][0]['cid'] = 'not-a-cid';

		$report = $this->importer($repository, $connection)->importJson($this->encode($dataset));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_REJECTED, $report->status());
		self::assertNull($repository->plcOperationByCid('did:plc:alice', $this->plcCid()));
		self::assertSame(0, $repository->countBlobs('did:plc:alice'));
	}

	public function testAConflictingPlcSequenceIsReportedWithoutARunner(): void
	{
		$repository = new InMemoryPdsRepository();
		$repository->putPlcOperation(new PdsPlcOperation(
			'did:plc:alice',
			Cid::fromString($this->plcCid()),
			99,
			$this->plcBytes(),
			'2026-11-11T14:39:00Z',
		));

		$report = $this->importer($repository, null)->importJson($this->exportJson());

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotEmpty($report->conflicts);
		// Without a transaction runner the non-conflicting blob import
		// stands; a re-run after fixing the export converges.
		self::assertNotNull($repository->blob('did:plc:alice', $this->blobCid()));
	}

	public function testAConflictingPlcSequenceRollsBackWithARunner(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$connection = new PdoConnection($pdo);
		PdsSchema::create($connection);
		$repository = new PdoPdsRepository($connection);
		$repository->putPlcOperation(new PdsPlcOperation(
			'did:plc:alice',
			Cid::fromString($this->plcCid()),
			99,
			$this->plcBytes(),
			'2026-11-11T14:39:00Z',
		));

		$report = $this->importer($repository, $connection)->importJson($this->exportJson());

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertSame(CutoverImportReport::STATUS_ROLLED_BACK, $report->status());
		self::assertNull($repository->blob('did:plc:alice', $this->blobCid()));
		self::assertCount(1, $repository->plcOperations('did:plc:alice'));
		self::assertSame(0, $repository->sequenceValue('firehose'));
	}

	#[DataProvider('repositories')]
	public function testReplayAppliesPostGenesisCommitsInOrder(PdsRepository $repository, ?Connection $connection): void
	{
		$dataset = $this->replayDataset();
		$finalCommitCid = $dataset['atproto_pds_commits'][2]['cid'];

		$report = $this->importer($repository, $connection)->importJson($this->encode($dataset));

		self::assertTrue($report->accepted());
		self::assertSame(3, $report->imported['atproto_pds_commits'] ?? null);
		self::assertSame(2, $report->imported['atproto_pds_records'] ?? null);
		self::assertNotContains('atproto_pds_commits', $report->deferredSections);
		self::assertNotContains('atproto_pds_events', $report->deferredSections);
		self::assertSame(1, $report->imported['atproto_pds_sequences'] ?? null);
		self::assertSame(5, $repository->sequenceValue('firehose'));
		self::assertSame(1, $report->imported['atproto_pds_blob_refs'] ?? null);
		$references = $repository->blobReferencePage('did:plc:alice', 10, null);
		self::assertCount(1, $references);
		self::assertSame($this->blobCid(), $references[0]->cid);
		self::assertSame('at://did:plc:alice/app.bsky.feed.post/3kbbb', $references[0]->recordUri);
		self::assertTrue($repository->blobReferenceIndexReady('did:plc:alice'));

		$identity = $repository->identityByDid('did:plc:alice');
		self::assertNotNull($identity);
		self::assertSame($finalCommitCid, $identity->head?->toString());
		self::assertSame('rev3', $identity->headRev);
		self::assertCount(3, $repository->commits('did:plc:alice'));
		self::assertNotNull($repository->record('did:plc:alice', 'app.bsky.feed.post', '3kbbb'));
		self::assertNull($repository->record('did:plc:alice', 'app.bsky.feed.post', '3kaaa'));

		// Re-import converges: every commit is already applied.
		$second = $this->importer($repository, $connection)->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(0, $second->imported['atproto_pds_commits'] ?? null);
		self::assertSame(3, $second->skipped['atproto_pds_commits'] ?? null);
		self::assertSame(1, $second->skipped['atproto_pds_sequences'] ?? null);
		self::assertSame(1, $second->skipped['atproto_pds_blob_refs'] ?? null);
		self::assertSame(0, $second->imported['atproto_pds_blob_refs'] ?? null);
		self::assertCount(3, $repository->commits('did:plc:alice'));
	}

	#[DataProvider('repositories')]
	public function testAMissingCommitEventStopsTheReplay(PdsRepository $repository, ?Connection $connection): void
	{
		$dataset = $this->replayDataset();
		unset($dataset['atproto_pds_events'], $dataset['counts']['atproto_pds_events']);

		$report = $this->importer($repository, $connection)->importJson($this->encode($dataset));

		self::assertTrue($report->accepted());
		self::assertContains('atproto_pds_commits', $report->deferredSections);
		$identity = $repository->identityByDid('did:plc:alice');
		self::assertNotNull($identity);
		self::assertSame($dataset['atproto_pds_commits'][0]['cid'], $identity->head?->toString());
		self::assertCount(1, $repository->commits('did:plc:alice'));
		self::assertNull($repository->record('did:plc:alice', 'app.bsky.feed.post', '3kbbb'));
		self::assertContains('atproto_pds_blob_refs', $report->deferredSections);
		self::assertFalse($repository->blobReferenceIndexReady('did:plc:alice'));
	}

	/**
	 * The genesis dataset extended with two post-genesis commits: the
	 * first creates record A, the second deletes A and creates B.
	 * Final record state is B only; both record blocks are exported.
	 *
	 * @return array<string, mixed>
	 */
	private function replayDataset(): array
	{
		$dataset = $this->dataset();
		$genesisCid = $dataset['atproto_pds_commits'][0]['cid'];
		$recordABytes = DagCbor::encode(['$type' => 'app.bsky.feed.post', 'text' => 'first', 'createdAt' => '2026-11-11T14:45:00Z']);
		$recordACid = Cid::forData($recordABytes)->toString();
		$recordBBytes = DagCbor::encode(['$type' => 'app.bsky.feed.post', 'text' => 'second', 'createdAt' => '2026-11-11T14:46:00Z']);
		$recordBCid = Cid::forData($recordBBytes)->toString();
		$data2Cid = Cid::forData('data-blocks-2')->toString();
		$commit2Bytes = DagCbor::encode(['did' => 'did:plc:alice', 'version' => 3, 'prev' => $genesisCid, 'rev' => 'rev2', 'data' => $data2Cid]);
		$commit2Cid = Cid::forData($commit2Bytes)->toString();
		$data3Cid = Cid::forData('data-blocks-3')->toString();
		$commit3Bytes = DagCbor::encode(['did' => 'did:plc:alice', 'version' => 3, 'prev' => $commit2Cid, 'rev' => 'rev3', 'data' => $data3Cid]);
		$commit3Cid = Cid::forData($commit3Bytes)->toString();

		$dataset['atproto_pds_identities'][0]['head_cid'] = $commit3Cid;
		$dataset['atproto_pds_identities'][0]['head_rev'] = 'rev3';
		$dataset['atproto_pds_identities'][0]['seq'] = 2;
		$dataset['atproto_pds_commits'][] = [
			'did' => 'did:plc:alice',
			'cid' => $commit2Cid,
			'seq' => 1,
			'rev' => 'rev2',
			'data_cid' => $data2Cid,
			'prev_cid' => $genesisCid,
			'signing_key_id' => 'key-1',
			'commit_cbor' => base64_encode($commit2Bytes),
			'created_at' => '2026-11-11T14:45:00Z',
		];
		$dataset['atproto_pds_commits'][] = [
			'did' => 'did:plc:alice',
			'cid' => $commit3Cid,
			'seq' => 2,
			'rev' => 'rev3',
			'data_cid' => $data3Cid,
			'prev_cid' => $commit2Cid,
			'signing_key_id' => 'key-1',
			'commit_cbor' => base64_encode($commit3Bytes),
			'created_at' => '2026-11-11T14:46:00Z',
		];
		$dataset['atproto_pds_blocks'][] = ['did' => 'did:plc:alice', 'cid' => $recordACid, 'block_cbor' => base64_encode($recordABytes)];
		$dataset['atproto_pds_blocks'][] = ['did' => 'did:plc:alice', 'cid' => $recordBCid, 'block_cbor' => base64_encode($recordBBytes)];
		$dataset['atproto_pds_records'] = [[
			'did' => 'did:plc:alice',
			'collection' => 'app.bsky.feed.post',
			'rkey' => '3kbbb',
			'cid' => $recordBCid,
			'record_cbor' => base64_encode($recordBBytes),
			'created_at' => '2026-11-11T14:46:00Z',
			'updated_at' => '2026-11-11T14:46:00Z',
		]];
		$dataset['atproto_pds_events'] = [
			[
				'seq' => 2,
				'did' => 'did:plc:alice',
				'commit_cid' => $commit2Cid,
				'rev' => 'rev2',
				'since_rev' => 'rev1',
				'ops' => [['action' => 'create', 'path' => 'app.bsky.feed.post/3kaaa', 'cid' => $recordACid]],
				'blocks' => base64_encode('car-2'),
				'blobs' => [],
				'created_at' => '2026-11-11T14:45:00Z',
			],
			[
				'seq' => 3,
				'did' => 'did:plc:alice',
				'commit_cid' => $commit3Cid,
				'rev' => 'rev3',
				'since_rev' => 'rev2',
				'ops' => [
					['action' => 'delete', 'path' => 'app.bsky.feed.post/3kaaa'],
					['action' => 'create', 'path' => 'app.bsky.feed.post/3kbbb', 'cid' => $recordBCid],
				],
				'blocks' => base64_encode('car-3'),
				'blobs' => [],
				'created_at' => '2026-11-11T14:46:00Z',
			],
		];
		$dataset['atproto_pds_blob_refs'] = [[
			'did' => 'did:plc:alice',
			'cid' => $this->blobCid(),
			'collection' => 'app.bsky.feed.post',
			'rkey' => '3kbbb',
			'record_uri' => 'at://did:plc:alice/app.bsky.feed.post/3kbbb',
			'record_cid' => $recordBCid,
		]];
		$dataset['counts']['atproto_pds_blob_refs'] = 1;
		$dataset['counts']['atproto_pds_commits'] = 3;
		$dataset['counts']['atproto_pds_blocks'] = 3;
		$dataset['counts']['atproto_pds_records'] = 1;
		$dataset['counts']['atproto_pds_events'] = 2;

		return $dataset;
	}

	#[DataProvider('repositories')]
	public function testADeletionEventTearsDownTheImportedIdentity(PdsRepository $repository, ?Connection $connection): void
	{
		$dataset = $this->replayDataset();
		$dataset['atproto_pds_events'][] = [
			'seq' => 4,
			'did' => 'did:plc:alice',
			'commit_cid' => '',
			'rev' => '',
			'since_rev' => 'deleted',
			'ops' => [],
			'blocks' => '',
			'blobs' => [],
			'created_at' => '2026-11-11T14:47:00Z',
		];
		$dataset['counts']['atproto_pds_events'] = 3;

		$report = $this->importer($repository, $connection)->importJson($this->encode($dataset));

		self::assertTrue($report->accepted());
		self::assertSame(3, $report->imported['atproto_pds_events'] ?? null);
		self::assertNull($repository->identityByDid('did:plc:alice'));
		self::assertSame([], $repository->keys('did:plc:alice'));
		self::assertSame(0, $repository->countRecords('did:plc:alice'));
		self::assertSame([], $repository->commits('did:plc:alice'));
		self::assertNull($repository->blob('did:plc:alice', $this->blobCid()));
		// PLC directory history survives the teardown, like the events.
		self::assertCount(1, $repository->plcOperations('did:plc:alice'));
		$events = $repository->eventsAfter(0, 100);
		$last = $events[array_key_last($events)];
		self::assertSame('', $last->rev);
		self::assertSame('deleted', $last->sinceRev);

		// A re-import replays the same lifecycle and converges to the
		// same final state: no identity, PLC history intact.
		$second = $this->importer($repository, $connection)->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertNull($repository->identityByDid('did:plc:alice'));
		self::assertCount(1, $repository->plcOperations('did:plc:alice'));
	}

	#[DataProvider('repositories')]
	public function testADeletionIsDeferredWhenTheCommitReplayStopped(PdsRepository $repository, ?Connection $connection): void
	{
		$dataset = $this->replayDataset();
		$dataset['atproto_pds_events'] = [[
			'seq' => 4,
			'did' => 'did:plc:alice',
			'commit_cid' => '',
			'rev' => '',
			'since_rev' => 'deleted',
			'ops' => [],
			'blocks' => '',
			'blobs' => [],
			'created_at' => '2026-11-11T14:47:00Z',
		]];
		$dataset['counts']['atproto_pds_events'] = 1;

		$report = $this->importer($repository, $connection)->importJson($this->encode($dataset));

		self::assertTrue($report->accepted());
		self::assertContains('atproto_pds_events', $report->deferredSections);
		self::assertNotNull($repository->identityByDid('did:plc:alice'));
	}

	private function importer(PdsRepository $repository, ?Connection $connection): CutoverImporter
	{
		return new CutoverImporter(new CutoverValidator(), $repository, $connection);
	}

	private function plcBytes(): string
	{
		return DagCbor::encode(['did' => 'did:plc:alice', 'seq' => 1]);
	}

	private function plcCid(): string
	{
		return Cid::forData($this->plcBytes())->toString();
	}

	private function blobCid(): string
	{
		return Cid::forData('blob-bytes')->toString();
	}

	private function exportJson(): string
	{
		return $this->encode($this->dataset());
	}

	/**
	 * @param array<string, mixed> $dataset
	 */
	private function encode(array $dataset): string
	{
		return json_encode($dataset, JSON_THROW_ON_ERROR);
	}

	/**
	 * A minimal but fully valid v20 export: the v1 identity slice plus
	 * the PDS sections this importer slice owns, including a complete
	 * genesis (identity head, keys, genesis commit, one block) so the
	 * identity fast-path recreates the repository. Records and later
	 * commits are omitted as optional sections.
	 *
	 * @return array<string, mixed>
	 */
	private function dataset(): array
	{
		$blobCid = $this->blobCid();
		$plcCid = $this->plcCid();
		$dataCid = Cid::forData('data-blocks')->toString();
		$commitBytes = DagCbor::encode(['did' => 'did:plc:alice', 'version' => 3, 'prev' => null, 'rev' => 'rev1', 'data' => $dataCid]);
		$commitCid = Cid::forData($commitBytes)->toString();
		$blockBytes = DagCbor::encode(['block' => 'genesis-data']);
		$blockCid = Cid::forData($blockBytes)->toString();

		return [
			'format' => CutoverValidator::FORMAT,
			'version' => 20,
			'instance_url' => 'https://social.example',
			'accounts' => [[
				'legacy_user_id' => 'alice',
				'local_user_id' => 'alice',
				'actor_url' => 'https://social.example/@alice',
				'key_id' => 'https://social.example/@alice#main-key',
			]],
			'posts' => [[
				'legacy_id' => 'post-1',
				'id' => 'post-1',
				'author_id' => 'alice',
				'content' => 'Hello from the old instance',
				'content_warning' => null,
				'visibility' => 'public',
				'published_at' => '2026-11-11T10:00:00Z',
				'deleted_at' => null,
				'note_url' => 'https://social.example/api/v1/posts/post-1',
				'create_id' => 'https://social.example/api/v1/posts/post-1/activity',
				'delete_id' => 'https://social.example/api/v1/posts/post-1/delete',
			]],
			'followers' => [],
			'following' => [],
			'queue' => [],
			'activity_log' => [],
			'atproto_pds_identities' => [[
				'local_user_id' => 'alice',
				'did' => 'did:plc:alice',
				'handle' => 'alice.example',
				'signing_key_id' => 'key-1',
				'rotation_key_id' => 'key-2',
				'head_cid' => $commitCid,
				'head_rev' => 'rev1',
				'seq' => 0,
				'created_at' => '2026-11-11T14:40:00Z',
				'updated_at' => '2026-11-11T14:41:00Z',
			]],
			'atproto_pds_keys' => [
				[
					'id' => 'key-1',
					'local_user_id' => 'alice',
					'did' => 'did:plc:alice',
					'role' => 'signing',
					'sealed_private_key' => 'sealed:key-1',
					'public_key' => '-----BEGIN PUBLIC KEY-----rest',
					'public_key_multibase' => 'zDnaKey1',
					'active' => true,
					'created_at' => '2026-11-11T14:40:00Z',
					'retired_at' => null,
				],
				[
					'id' => 'key-2',
					'local_user_id' => 'alice',
					'did' => 'did:plc:alice',
					'role' => 'rotation',
					'sealed_private_key' => 'sealed:key-2',
					'public_key' => '-----BEGIN PUBLIC KEY-----rest',
					'public_key_multibase' => 'zDnaKey2',
					'active' => true,
					'created_at' => '2026-11-11T14:40:00Z',
					'retired_at' => null,
				],
			],
			'atproto_pds_commits' => [[
				'did' => 'did:plc:alice',
				'cid' => $commitCid,
				'seq' => 0,
				'rev' => 'rev1',
				'data_cid' => $dataCid,
				'prev_cid' => null,
				'signing_key_id' => 'key-1',
				'commit_cbor' => base64_encode($commitBytes),
				'created_at' => '2026-11-11T14:42:00Z',
			]],
			'atproto_pds_blocks' => [[
				'did' => 'did:plc:alice',
				'cid' => $blockCid,
				'block_cbor' => base64_encode($blockBytes),
			]],
			'atproto_pds_blobs' => [[
				'did' => 'did:plc:alice',
				'cid' => $blobCid,
				'mime_type' => 'image/png',
				'size' => 42,
				'created_at' => '2026-11-11T14:43:00Z',
			]],
			'atproto_pds_plc_operations' => [[
				'did' => 'did:plc:alice',
				'cid' => $plcCid,
				'seq' => 1,
				'operation_cbor' => base64_encode($this->plcBytes()),
				'created_at' => '2026-11-11T14:39:00Z',
			]],
			'atproto_pds_sequences' => [[
				'name' => 'firehose',
				'value' => 5,
			]],
			'counts' => [
				'accounts' => 1,
				'posts' => 1,
				'followers' => 0,
				'following' => 0,
				'queue' => 0,
				'activity_log' => 0,
				'atproto_pds_identities' => 1,
				'atproto_pds_keys' => 2,
				'atproto_pds_commits' => 1,
				'atproto_pds_blocks' => 1,
				'atproto_pds_blobs' => 1,
				'atproto_pds_plc_operations' => 1,
				'atproto_pds_sequences' => 1,
			],
		];
	}
}
