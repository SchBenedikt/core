<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Migration;

use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountStatus;
use AlohaSocial\Core\Domain\Atproto\AtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoInboundSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublication;
use AlohaSocial\Core\Domain\Atproto\AtprotoRemoteAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoSyncCheckpoint;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationSchema;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsBlob;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcOperation;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsSchema;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Domain\Federation\ActivityLog;
use AlohaSocial\Core\Domain\Federation\AccountMove;
use AlohaSocial\Core\Domain\Federation\AccountMoveDirection;
use AlohaSocial\Core\Domain\Federation\AccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\AccountMoveSchema;
use AlohaSocial\Core\Domain\Federation\AccountMoveState;
use AlohaSocial\Core\Domain\Federation\InMemoryAccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\PdoAccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileField;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileWriter;
use AlohaSocial\Core\Domain\Moderation\HeldPost;
use AlohaSocial\Core\Domain\Moderation\HeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\HeldPostSchema;
use AlohaSocial\Core\Domain\Moderation\HeldPostStatus;
use AlohaSocial\Core\Domain\Moderation\InMemoryHeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\InMemoryModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\InMemoryReportRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationActionSchema;
use AlohaSocial\Core\Domain\Moderation\ModerationDecision;
use AlohaSocial\Core\Domain\Moderation\PdoHeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\PdoModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\PdoReportRepository;
use AlohaSocial\Core\Domain\Moderation\Report;
use AlohaSocial\Core\Domain\Moderation\ReportReason;
use AlohaSocial\Core\Domain\Moderation\ReportRepository;
use AlohaSocial\Core\Domain\Moderation\ReportSchema;
use AlohaSocial\Core\Domain\Moderation\ReportStatus;
use AlohaSocial\Core\Domain\Moderation\ReportTargetType;
use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\BlockSchema;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\Mute;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Federation\MuteSchema;
use AlohaSocial\Core\Domain\Federation\PdoBlockRepository;
use AlohaSocial\Core\Domain\Federation\PdoMuteRepository;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationRepository;
use AlohaSocial\Core\Domain\Notification\Notification;
use AlohaSocial\Core\Domain\Notification\NotificationPolicyAction;
use AlohaSocial\Core\Domain\Notification\NotificationRecordStatus;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Notification\NotificationSchema;
use AlohaSocial\Core\Domain\Notification\NotificationSenderCategory;
use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Domain\Notification\PdoNotificationRepository;
use AlohaSocial\Core\Domain\Scheduling\InMemoryScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\PdoScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPost;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostSchema;
use AlohaSocial\Core\Domain\Recommendation\InMemoryRecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\PdoRecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationFeedback;
use AlohaSocial\Core\Domain\Recommendation\RecommendationFeedbackKind;
use AlohaSocial\Core\Domain\Recommendation\RecommendationPreference;
use AlohaSocial\Core\Domain\Recommendation\RecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSchema;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSignalKind;
use AlohaSocial\Core\Domain\Collection\InMemoryMediaCollectionRepository;
use AlohaSocial\Core\Domain\Collection\MediaCollection;
use AlohaSocial\Core\Domain\Collection\MediaCollectionItem;
use AlohaSocial\Core\Domain\Collection\MediaCollectionRepository;
use AlohaSocial\Core\Domain\Collection\MediaCollectionSchema;
use AlohaSocial\Core\Domain\Collection\PdoMediaCollectionRepository;
use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterKeyword;
use AlohaSocial\Core\Domain\Filter\FilterRule;
use AlohaSocial\Core\Domain\Filter\FilterRuleRepository;
use AlohaSocial\Core\Domain\Filter\FilterSchema;
use AlohaSocial\Core\Domain\Filter\InMemoryFilterRuleRepository;
use AlohaSocial\Core\Domain\Filter\PdoFilterRuleRepository;
use AlohaSocial\Core\Domain\Story\InMemoryStoryRepository;
use AlohaSocial\Core\Domain\Story\PdoStoryRepository;
use AlohaSocial\Core\Domain\Story\Story;
use AlohaSocial\Core\Domain\Story\StoryReply;
use AlohaSocial\Core\Domain\Story\StoryRepository;
use AlohaSocial\Core\Domain\Story\StorySchema;
use AlohaSocial\Core\Domain\Timeline\AccountList;
use AlohaSocial\Core\Domain\Timeline\AccountListRepository;
use AlohaSocial\Core\Domain\Timeline\AccountListSchema;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagRepository;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagSchema;
use AlohaSocial\Core\Domain\Timeline\InMemoryAccountListRepository;
use AlohaSocial\Core\Domain\Timeline\InMemoryFollowedHashtagRepository;
use AlohaSocial\Core\Domain\Timeline\ListRepliesPolicy;
use AlohaSocial\Core\Domain\Timeline\PdoAccountListRepository;
use AlohaSocial\Core\Domain\Timeline\PdoFollowedHashtagRepository;
use AlohaSocial\Core\Domain\Federation\ActivityLogSchema;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowerSchema;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\InMemoryActivityLog;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Interaction\InMemoryReactionRepository;
use AlohaSocial\Core\Domain\Interaction\PdoReactionRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionSchema;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaProcessingState;
use AlohaSocial\Core\Domain\Media\AttachmentSchema;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Media\PdoAttachmentRepository;
use AlohaSocial\Core\Domain\Federation\PdoActivityLog;
use AlohaSocial\Core\Domain\Federation\PdoFollowerRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Domain\Post\Bookmark;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\BookmarkSchema;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\BoostSchema;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\FavouriteSchema;
use AlohaSocial\Core\Domain\Post\InMemoryBookmarkRepository;
use AlohaSocial\Core\Domain\Post\InMemoryBoostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryFavouriteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRevisionRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\PdoBookmarkRepository;
use AlohaSocial\Core\Domain\Post\PdoBoostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostPinRepository;
use AlohaSocial\Core\Domain\Post\PdoPostPinRepository;
use AlohaSocial\Core\Domain\Post\PostPin;
use AlohaSocial\Core\Domain\Post\PostPinRepository;
use AlohaSocial\Core\Domain\Post\PostPinSchema;
use AlohaSocial\Core\Domain\Post\PdoFavouriteRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRevisionRepository;
use AlohaSocial\Core\Domain\Post\PostRevision;
use AlohaSocial\Core\Domain\Post\PostRevisionRepository;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Domain\Post\QuoteState;
use AlohaSocial\Core\Domain\Post\PollSchema;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\ImportableJobQueue;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use AlohaSocial\Core\Migration\CutoverImportReport;
use AlohaSocial\Core\Migration\CutoverImporter;
use AlohaSocial\Core\Migration\CutoverValidator;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Protocol\Atproto\Repository\DagCbor;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function base64_encode;
use function json_encode;
use function str_repeat;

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

	/** @return array<string, array{PdsRepository, ?Connection, PostRepository, FollowerRepository, FollowingRepository, ActivityLog, JobQueue}> */
	public static function socialWorlds(): array
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$connection = new PdoConnection($pdo);
		PdsSchema::create($connection);
		PostSchema::create($connection);
		PollSchema::create($connection);
		FollowerSchema::create($connection);
		FollowingSchema::create($connection);
		ActivityLogSchema::create($connection);
		JobSchema::create($connection);
		$clock = new FrozenClock(new DateTimeImmutable('2026-11-11T10:00:00Z'));

		return [
			'in-memory' => [
				new InMemoryPdsRepository(),
				null,
				new InMemoryPostRepository(),
				new InMemoryFollowerRepository(),
				new InMemoryFollowingRepository(),
				new InMemoryActivityLog(),
				new InMemoryJobQueue($clock, new SequenceIdGenerator('job-')),
			],
			'pdo' => [
				new PdoPdsRepository($connection),
				$connection,
				new PdoPostRepository($connection),
				new PdoFollowerRepository($connection),
				new PdoFollowingRepository($connection),
				new PdoActivityLog($connection),
				new PdoJobQueue($connection, $clock, new SequenceIdGenerator('job-')),
			],
		];
	}

	#[DataProvider('socialWorlds')]
	public function testSocialV1SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue): void
	{
		$importer = $this->socialImporter($pds, $connection, $posts, $followers, $following, $activityLog, $queue);
		$dataset = $this->socialDataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		foreach (['posts', 'followers', 'following', 'activity_log', 'queue'] as $section) {
			self::assertSame(1, $report->imported[$section] ?? null, $section);
		}
		$post = $posts->find('post-1');
		self::assertNotNull($post);
		self::assertSame('Hello from the old instance', $post->content);
		self::assertNotNull($followers->findByActor('alice', 'https://remote.example/users/bob'));
		$edge = $following->find('alice', 'https://remote.example/users/bob');
		self::assertNotNull($edge);
		self::assertSame('https://social.example/api/v1/following/follow-1/follow', $edge->followActivityId);
		self::assertFalse($activityLog->claim('https://remote.example/activities/1', new DateTimeImmutable('2026-11-11T12:00:00Z')));
		self::assertSame(1, $queue->pendingCount());
		$reserved = $queue->reserve(1, new DateTimeImmutable('2026-11-11T10:00:00Z'));
		self::assertCount(1, $reserved);
		self::assertSame('job-1', $reserved[0]->id);

		// Re-import: every social row is already-present and skipped.
		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		foreach (['posts', 'followers', 'following', 'activity_log', 'queue'] as $section) {
			self::assertSame(0, $second->imported[$section] ?? null, $section);
			self::assertSame(1, $second->skipped[$section] ?? null, $section);
		}
	}

	public function testSocialSectionsStayDeferredWithoutPorts(): void
	{
		$repository = new InMemoryPdsRepository();

		$report = $this->importer($repository, null)->importJson($this->encode($this->socialDataset()));

		self::assertTrue($report->accepted());
		foreach (['posts', 'followers', 'following', 'activity_log', 'queue'] as $section) {
			self::assertContains($section, $report->deferredSections, $section);
		}
	}

	#[DataProvider('socialWorlds')]
	public function testAQueueRowWithoutAPayloadStaysDeferred(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue): void
	{
		$dataset = $this->socialDataset();
		unset($dataset['queue'][0]['payload']);
		$importer = $this->socialImporter($pds, $connection, $posts, $followers, $following, $activityLog, $queue);

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted());
		self::assertContains('queue', $report->deferredSections);
		self::assertSame(0, $queue->pendingCount());
		self::assertNotNull($posts->find('post-1'));
	}

	public function testAConflictingPostRollsBackTheWholeImportWithARunner(): void
	{
		[, $connection, $posts] = self::socialWorlds()['pdo'];
		assert($connection instanceof Connection);
		$pds = new PdoPdsRepository($connection);
		$posts->insert(new Post('post-1', 'alice', 'pre-existing different content', Visibility::Public, Time::parse('2026-11-11T09:00:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts);

		$report = $importer->importJson($this->encode($this->socialDataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertSame('pre-existing different content', $posts->find('post-1')?->content);
		self::assertNull($pds->plcOperationByCid('did:plc:alice', $this->plcCid()));
		self::assertSame(0, $pds->sequenceValue('firehose'));
	}

	public function testAConflictingPostIsReportedWithoutARunner(): void
	{
		$posts = new InMemoryPostRepository();
		$posts->insert(new Post('post-1', 'alice', 'pre-existing different content', Visibility::Public, Time::parse('2026-11-11T09:00:00Z')));
		$followers = new InMemoryFollowerRepository();
		$repository = new InMemoryPdsRepository();
		$importer = new CutoverImporter(new CutoverValidator(), $repository, null, $posts, $followers);

		$report = $importer->importJson($this->encode($this->socialDataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotEmpty($report->conflicts);
		self::assertNotNull($followers->findByActor('alice', 'https://remote.example/users/bob'));
	}

	private function socialImporter(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue): CutoverImporter
	{
		return new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue);
	}

	/**
	 * The base dataset extended with the v1 social sections (following
	 * the validator's v1 field shapes) and a full queue payload.
	 *
	 * @return array<string, mixed>
	 */
	private function socialDataset(): array
	{
		$dataset = $this->dataset();
		$dataset['version'] = 21;
		$dataset['followers'] = [[
			'legacy_id' => 'follower-1',
			'id' => 'follower-1',
			'local_user_id' => 'alice',
			'actor_id' => 'https://remote.example/users/bob',
			'inbox_url' => 'https://remote.example/users/bob/inbox',
			'followed_at' => '2026-11-11T10:00:00Z',
		]];
		$dataset['following'] = [[
			'legacy_id' => 'follow-1',
			'id' => 'follow-1',
			'local_user_id' => 'alice',
			'actor_id' => 'https://remote.example/users/bob',
			'inbox_url' => 'https://remote.example/users/bob/inbox',
			'followed_at' => '2026-11-11T10:00:00Z',
			'follow_id' => 'https://social.example/api/v1/following/follow-1/follow',
			'undo_id' => 'https://social.example/api/v1/following/follow-1/follow/undo',
		]];
		$dataset['queue'] = [[
			'id' => 'job-1',
			'type' => 'federation.deliver',
			'activity_type' => 'Create',
			'activity_id' => 'https://social.example/api/v1/posts/post-1/activity',
			'inbox' => 'https://remote.example/users/bob/inbox',
			'key_id' => 'https://social.example/@alice#main-key',
			'available_at' => '2026-11-11T10:00:00Z',
			'attempts' => 0,
			'dead_at' => null,
			'payload' => ['activity' => ['id' => 'https://social.example/api/v1/posts/post-1/activity', 'type' => 'Create'], 'inbox' => 'https://remote.example/users/bob/inbox', 'key_id' => 'https://social.example/@alice#main-key'],
		]];
		$dataset['activity_log'] = [[
			'activity_id' => 'https://remote.example/activities/1',
			'seen_at' => '2026-11-11T10:00:00Z',
		]];
		$dataset['counts']['followers'] = 1;
		$dataset['counts']['following'] = 1;
		$dataset['counts']['queue'] = 1;
		$dataset['counts']['activity_log'] = 1;

		return $dataset;
	}

	/** @return array<string, array{PdsRepository, ?Connection, PostRepository, FollowerRepository, FollowingRepository, ActivityLog, JobQueue, PostRevisionRepository, AttachmentRepository, ReactionRepository, FavouriteRepository, BoostRepository, BookmarkRepository, PostPinRepository, BlockRepository, MuteRepository, AccountListRepository, FollowedHashtagRepository, NotificationRepository, ScheduledPostRepository, StoryRepository, MediaCollectionRepository, FilterRuleRepository, AccountMoveRepository, ReportRepository, ModerationActionRepository, HeldPostRepository, LocalActorProfileProvider, LocalActorProfileWriter, RecommendationRepository, AtprotoPublicationRepository, AtprotoInboundRepository}> */
	public static function v2Worlds(): array
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$connection = new PdoConnection($pdo);
		PdsSchema::create($connection);
		PostSchema::create($connection);
		PollSchema::create($connection);
		FollowerSchema::create($connection);
		FollowingSchema::create($connection);
		ActivityLogSchema::create($connection);
		JobSchema::create($connection);
		AttachmentSchema::create($connection);
		ReactionSchema::create($connection);
		FavouriteSchema::create($connection);
		BoostSchema::create($connection);
		BookmarkSchema::create($connection);
		PostPinSchema::create($connection);
		BlockSchema::create($connection);
		MuteSchema::create($connection);
		AccountListSchema::create($connection);
		FollowedHashtagSchema::create($connection);
		NotificationSchema::create($connection);
		ScheduledPostSchema::create($connection);
		RecommendationSchema::create($connection);
		AtprotoPublicationSchema::create($connection);
		AtprotoInboundSchema::create($connection);
		StorySchema::create($connection);
		MediaCollectionSchema::create($connection);
		FilterSchema::create($connection);
		AccountMoveSchema::create($connection);
		ReportSchema::create($connection);
		ModerationActionSchema::create($connection);
		HeldPostSchema::create($connection);
		$clock = new FrozenClock(new DateTimeImmutable('2026-11-11T10:00:00Z'));
		// Profile storage is host-owned (no core PDO store); both datasets
		// use an in-memory store for the provider/writer pair.
		$profileStoreInMemory = new InMemoryLocalActorProfileProvider();
		$profileStorePdo = new InMemoryLocalActorProfileProvider();

		return [
			'in-memory' => [
				new InMemoryPdsRepository(),
				null,
				new InMemoryPostRepository(),
				new InMemoryFollowerRepository(),
				new InMemoryFollowingRepository(),
				new InMemoryActivityLog(),
				new InMemoryJobQueue($clock, new SequenceIdGenerator('job-')),
				new InMemoryPostRevisionRepository(),
				new InMemoryAttachmentRepository(),
				new InMemoryReactionRepository(),
				new InMemoryFavouriteRepository(),
				new InMemoryBoostRepository(),
				new InMemoryBookmarkRepository(),
				new InMemoryPostPinRepository(),
				new InMemoryBlockRepository(),
				new InMemoryMuteRepository(),
				new InMemoryAccountListRepository(),
				new InMemoryFollowedHashtagRepository(),
				new InMemoryNotificationRepository(),
				new InMemoryScheduledPostRepository(),
				new InMemoryStoryRepository(),
				new InMemoryMediaCollectionRepository(),
				new InMemoryFilterRuleRepository(),
				new InMemoryAccountMoveRepository(),
				new InMemoryReportRepository(),
				new InMemoryModerationActionRepository(),
				new InMemoryHeldPostRepository(),
				$profileStoreInMemory,
				$profileStoreInMemory,
				new InMemoryRecommendationRepository(),
				new InMemoryAtprotoPublicationRepository(),
				new InMemoryAtprotoInboundRepository(),
			],
			'pdo' => [
				new PdoPdsRepository($connection),
				$connection,
				new PdoPostRepository($connection),
				new PdoFollowerRepository($connection),
				new PdoFollowingRepository($connection),
				new PdoActivityLog($connection),
				new PdoJobQueue($connection, $clock, new SequenceIdGenerator('job-')),
				new PdoPostRevisionRepository($connection),
				new PdoAttachmentRepository($connection),
				new PdoReactionRepository($connection),
				new PdoFavouriteRepository($connection),
				new PdoBoostRepository($connection),
				new PdoBookmarkRepository($connection),
				new PdoPostPinRepository($connection),
				new PdoBlockRepository($connection),
				new PdoMuteRepository($connection),
				new PdoAccountListRepository($connection),
				new PdoFollowedHashtagRepository($connection),
				new PdoNotificationRepository($connection),
				new PdoScheduledPostRepository($connection),
				new PdoStoryRepository($connection),
				new PdoMediaCollectionRepository($connection),
				new PdoFilterRuleRepository($connection),
				new PdoAccountMoveRepository($connection),
				new PdoReportRepository($connection),
				new PdoModerationActionRepository($connection),
				new PdoHeldPostRepository($connection),
				$profileStorePdo,
				$profileStorePdo,
				new PdoRecommendationRepository($connection),
				new PdoAtprotoPublicationRepository($connection),
				new PdoAtprotoInboundRepository($connection),
			],
		];
	}

	#[DataProvider('v2Worlds')]
	public function testV2SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites): void
	{
		$importer = $this->v2Importer($pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites);
		$dataset = $this->v2Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['revisions'] ?? null);
		self::assertSame(1, $report->imported['media'] ?? null);
		self::assertSame(2, $report->imported['reactions'] ?? null);
		self::assertSame(1, $report->imported['quotes'] ?? null);
		self::assertSame(1, $report->imported['favourites'] ?? null);

		$post = $posts->find('post-1');
		self::assertNotNull($post);
		self::assertSame('https://remote.example/notes/9', $post->quotedObjectId);
		self::assertSame(QuoteState::Accepted, $post->quoteState);
		$storedRevisions = $revisions->forPost('post-1');
		self::assertCount(1, $storedRevisions);
		self::assertSame('en', $storedRevisions[0]->language);
		$attachment = $media->find('att-1');
		self::assertNotNull($attachment);
		self::assertSame('alice', $attachment->ownerId);
		self::assertSame(800, $attachment->width);
		$counts = $reactions->countsForPosts(['post-1']);
		self::assertSame(1, $counts['post-1']['likes'] ?? null);
		self::assertSame(1, $counts['post-1']['emojis']["\u{2764}\u{FE0F}"] ?? null);
		self::assertTrue($favourites->exists('alice', 'post-1'));

		// Re-import skips every v2 row.
		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['revisions'] ?? null);
		self::assertSame(1, $second->skipped['media'] ?? null);
		self::assertSame(2, $second->skipped['reactions'] ?? null);
		self::assertSame(1, $second->skipped['quotes'] ?? null);
		self::assertSame(1, $second->skipped['favourites'] ?? null);
	}

	public function testV2SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v2Dataset()));

		self::assertTrue($report->accepted());
		foreach (['revisions', 'media', 'reactions', 'quotes', 'favourites'] as $section) {
			self::assertContains($section, $report->deferredSections, $section);
		}
	}

	public function testAConflictingRevisionRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$revisions->add(new PostRevision('post-1', 1, 'pre-existing different revision', null, Visibility::Public, [], Time::parse('2026-11-11T10:30:00Z')));
		$importer = $this->v2Importer($pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites);

		$report = $importer->importJson($this->encode($this->v2Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertSame('pre-existing different revision', $revisions->forPost('post-1')[0]->content);
		self::assertNull($posts->find('post-1'));
		self::assertNull($media->find('att-1'));
	}

	public function testAConflictingRevisionIsReportedWithoutARunner(): void
	{
		$posts = new InMemoryPostRepository();
		$revisions = new InMemoryPostRevisionRepository();
		$revisions->add(new PostRevision('post-1', 1, 'pre-existing different revision', null, Visibility::Public, [], Time::parse('2026-11-11T10:30:00Z')));
		$media = new InMemoryAttachmentRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, $posts, null, null, null, null, $revisions, $media);

		$report = $importer->importJson($this->encode($this->v2Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotEmpty($report->conflicts);
		self::assertNotNull($media->find('att-1'));
	}

	private function v2Importer(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites): CutoverImporter
	{
		return new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites);
	}

	/**
	 * The social dataset extended with the v2 sections (revisions,
	 * media, reactions, quotes, favourites) at format v22.
	 *
	 * @return array<string, mixed>
	 */
	private function v2Dataset(): array
	{
		$dataset = $this->socialDataset();
		$dataset['version'] = 22;
		$dataset['revisions'] = [[
			'post_id' => 'post-1',
			'revision' => 1,
			'content' => 'Hello from the old instance',
			'content_warning' => null,
			'edited_at' => '2026-11-11T10:30:00Z',
			'visibility' => 'public',
			'attachment_ids' => ['att-1'],
			'language' => 'en',
		]];
		$dataset['media'] = [[
			'attachment_id' => 'att-1',
			'post_id' => 'post-1',
			'storage_key' => 'attachments/att-1.webp',
			'mime_type' => 'image/webp',
			'alt_text' => 'A sunset over the harbour',
			'byte_size' => 1024,
			'checksum_sha256' => str_repeat('a', 64),
			'owner_id' => 'alice',
			'thumbnail_key' => 'media/att-1/thumbnail.webp',
			'width' => 800,
			'height' => 600,
			'created_at' => '2026-11-11T10:05:00Z',
		]];
		$dataset['reactions'] = [
			[
				'activity_id' => 'https://remote.example/activities/like-1',
				'actor_id' => 'https://remote.example/users/bob',
				'object_id' => 'https://social.example/api/v1/posts/post-1',
				'kind' => 'like',
				'emoji' => null,
				'created_at' => '2026-11-11T12:00:00Z',
			],
			[
				'activity_id' => 'https://remote.example/activities/emoji-1',
				'actor_id' => 'https://remote.example/users/carol',
				'object_id' => 'https://social.example/api/v1/posts/post-1',
				'kind' => 'emoji',
				'emoji' => "\u{2764}\u{FE0F}",
				'created_at' => '2026-11-11T12:05:00Z',
			],
		];
		$dataset['quotes'] = [[
			'post_id' => 'post-1',
			'quoted_url' => 'https://remote.example/notes/9',
			'authorization' => null,
			'state' => 'accepted',
		]];
		$dataset['favourites'] = [[
			'user_id' => 'alice',
			'post_id' => 'post-1',
			'created_at' => '2026-11-11T13:00:00Z',
		]];
		$dataset['counts']['revisions'] = 1;
		$dataset['counts']['media'] = 1;
		$dataset['counts']['reactions'] = 2;
		$dataset['counts']['quotes'] = 1;
		$dataset['counts']['favourites'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV3SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks);
		$dataset = $this->v3Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['boosts'] ?? null);
		self::assertSame(1, $report->imported['bookmarks'] ?? null);
		self::assertSame(1, $boosts->countForPost('post-1'));
		self::assertNotNull($boosts->findByUserAndPost('alice', 'post-1'));
		self::assertNotNull($bookmarks->find('alice', 'post-1'));

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['boosts'] ?? null);
		self::assertSame(1, $second->skipped['bookmarks'] ?? null);
		self::assertSame(1, $boosts->countForPost('post-1'));
	}

	public function testV3SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v3Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('boosts', $report->deferredSections);
		self::assertContains('bookmarks', $report->deferredSections);
	}

	public function testAConflictingBoostRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$boosts->insert(new Boost('https://social.example/api/v1/boosts/other', 'alice', 'post-1', Time::parse('2026-11-11T12:14:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks);

		$report = $importer->importJson($this->encode($this->v3Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame(1, $boosts->countForPost('post-1'));
	}

	public function testAConflictingBookmarkIsReportedWithoutARunner(): void
	{
		$bookmarks = new InMemoryBookmarkRepository();
		$bookmarks->insert(new Bookmark('alice', 'post-1', Time::parse('2026-11-11T09:00:00Z')));
		$boosts = new InMemoryBoostRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, $boosts, $bookmarks);

		$report = $importer->importJson($this->encode($this->v3Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertSame(1, $boosts->countForPost('post-1'));
	}

	/**
	 * The v2 dataset extended with boosts and bookmarks.
	 *
	 * @return array<string, mixed>
	 */
	private function v3Dataset(): array
	{
		$dataset = $this->v2Dataset();
		$dataset['boosts'] = [[
			'id' => 'https://social.example/api/v1/boosts/boost-1',
			'user_id' => 'alice',
			'post_id' => 'post-1',
			'created_at' => '2026-11-11T12:15:00Z',
		]];
		$dataset['bookmarks'] = [[
			'user_id' => 'alice',
			'post_id' => 'post-1',
			'created_at' => '2026-11-11T12:20:00Z',
		]];
		$dataset['counts']['boosts'] = 1;
		$dataset['counts']['bookmarks'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV4SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins);
		$dataset = $this->v4Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['polls'] ?? null);
		self::assertSame(1, $report->imported['post_pins'] ?? null);
		$post = $posts->find('post-1');
		self::assertNotNull($post);
		self::assertNotNull($post->poll);
		self::assertSame(4, $post->poll->votesCount);
		self::assertSame(4, $post->poll->votersCount);
		self::assertSame('Yes', $post->poll->options[0]->title);
		self::assertSame(3, $post->poll->options[0]->votesCount);
		$pins = $postPins->forOwner('alice');
		self::assertCount(1, $pins);
		self::assertSame(1, $pins[0]->position);

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['polls'] ?? null);
		self::assertSame(1, $second->skipped['post_pins'] ?? null);
	}

	public function testV4SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v4Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('polls', $report->deferredSections);
		self::assertContains('post_pins', $report->deferredSections);
	}

	public function testAConflictingPinRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$postPins->insert(new PostPin('alice', 'post-1', 2, Time::parse('2026-11-11T12:24:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins);

		$report = $importer->importJson($this->encode($this->v4Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertCount(1, $postPins->forOwner('alice'));
	}

	public function testAPinPositionClashIsReportedWithoutARunner(): void
	{
		$postPins = new InMemoryPostPinRepository();
		$postPins->insert(new PostPin('alice', 'other-post', 1, Time::parse('2026-11-11T12:24:00Z')));
		$posts = new InMemoryPostRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, $posts, null, null, null, null, null, null, null, null, null, null, $postPins);

		$report = $importer->importJson($this->encode($this->v4Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotEmpty($report->conflicts);
		self::assertNotNull($posts->find('post-1')?->poll);
	}

	/**
	 * The v3 dataset extended with a poll on post-1 and one pin.
	 *
	 * @return array<string, mixed>
	 */
	private function v4Dataset(): array
	{
		$dataset = $this->v3Dataset();
		$dataset['polls'] = [[
			'post_id' => 'post-1',
			'options' => [
				['title' => 'Yes', 'votes_count' => 3],
				['title' => 'No', 'votes_count' => 1],
			],
			'multiple' => false,
			'hide_totals' => false,
			'expires_at' => '2026-11-18T10:00:00Z',
			'votes_count' => 4,
			'voters_count' => 4,
		]];
		$dataset['post_pins'] = [[
			'user_id' => 'alice',
			'post_id' => 'post-1',
			'position' => 1,
			'pinned_at' => '2026-11-11T12:25:00Z',
		]];
		$dataset['counts']['polls'] = 1;
		$dataset['counts']['post_pins'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV5SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes);
		$dataset = $this->v5Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['blocks'] ?? null);
		self::assertSame(1, $report->imported['mutes'] ?? null);
		self::assertNotNull($blocks->findByActor('alice', 'https://remote.example/users/bob'));
		$mute = $mutes->find('alice', 'https://remote.example/users/carol');
		self::assertNotNull($mute);
		self::assertTrue($mute->notifications);
		self::assertNotNull($mute->expiresAt);

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['blocks'] ?? null);
		self::assertSame(1, $second->skipped['mutes'] ?? null);
	}

	public function testV5SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v5Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('blocks', $report->deferredSections);
		self::assertContains('mutes', $report->deferredSections);
	}

	public function testAConflictingBlockRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$blocks->insert(new Block('block-other', 'alice', 'https://remote.example/users/bob', Time::parse('2026-11-11T12:29:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes);

		$report = $importer->importJson($this->encode($this->v5Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame(1, $blocks->count('alice'));
	}

	public function testAConflictingMuteIsReportedWithoutARunner(): void
	{
		$mutes = new InMemoryMuteRepository();
		$mutes->save(new Mute('alice', 'https://remote.example/users/carol', false, Time::parse('2026-11-11T12:35:00Z')));
		$blocks = new InMemoryBlockRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, $blocks, $mutes);

		$report = $importer->importJson($this->encode($this->v5Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($blocks->findByActor('alice', 'https://remote.example/users/bob'));
		self::assertFalse($mutes->find('alice', 'https://remote.example/users/carol')?->notifications);
	}

	/**
	 * The v4 dataset extended with one block and one mute.
	 *
	 * @return array<string, mixed>
	 */
	private function v5Dataset(): array
	{
		$dataset = $this->v4Dataset();
		$dataset['blocks'] = [[
			'id' => 'block-1',
			'local_user_id' => 'alice',
			'actor_id' => 'https://remote.example/users/bob',
			'blocked_at' => '2026-11-11T12:30:00Z',
		]];
		$dataset['mutes'] = [[
			'user_id' => 'alice',
			'actor_id' => 'https://remote.example/users/carol',
			'notifications' => true,
			'created_at' => '2026-11-11T12:35:00Z',
			'expires_at' => '2026-12-11T12:35:00Z',
		]];
		$dataset['counts']['blocks'] = 1;
		$dataset['counts']['mutes'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV6SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags);
		$dataset = $this->v6Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['account_lists'] ?? null);
		self::assertSame(1, $report->imported['account_list_members'] ?? null);
		self::assertSame(1, $report->imported['followed_hashtags'] ?? null);
		self::assertNotNull($accountLists->find('alice', 'list-1'));
		self::assertSame(['https://remote.example/users/bob'], $accountLists->memberIds('alice', 'list-1'));
		self::assertSame(['indieweb'], $followedHashtags->tags('alice'));

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['account_lists'] ?? null);
		self::assertSame(1, $second->skipped['account_list_members'] ?? null);
		self::assertSame(1, $second->skipped['followed_hashtags'] ?? null);
	}

	public function testV6SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v6Dataset()));

		self::assertTrue($report->accepted());
		foreach (['account_lists', 'account_list_members', 'followed_hashtags'] as $section) {
			self::assertContains($section, $report->deferredSections, $section);
		}
	}

	public function testAConflictingListRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$now = Time::parse('2026-11-11T12:40:00Z');
		$accountLists->insert(new AccountList('list-1', 'alice', 'A different title', ListRepliesPolicy::Followed, false, $now, $now));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags);

		$report = $importer->importJson($this->encode($this->v6Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame('A different title', $accountLists->find('alice', 'list-1')?->title);
	}

	public function testAConflictingHashtagTimeIsReportedWithoutARunner(): void
	{
		$followedHashtags = new InMemoryFollowedHashtagRepository();
		$followedHashtags->follow('alice', 'indieweb', Time::parse('2026-11-01T09:00:00Z'));
		$accountLists = new InMemoryAccountListRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, $accountLists, $followedHashtags);

		$report = $importer->importJson($this->encode($this->v6Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($accountLists->find('alice', 'list-1'));
		self::assertSame(['https://remote.example/users/bob'], $accountLists->memberIds('alice', 'list-1'));
	}

	/**
	 * The v5 dataset extended with one list (one member) and one
	 * followed hashtag.
	 *
	 * @return array<string, mixed>
	 */
	private function v6Dataset(): array
	{
		$dataset = $this->v5Dataset();
		$dataset['account_lists'] = [[
			'id' => 'list-1',
			'user_id' => 'alice',
			'title' => 'Python devs',
			'replies_policy' => 'followed',
			'exclusive' => false,
			'created_at' => '2026-11-11T12:40:00Z',
			'updated_at' => '2026-11-11T12:45:00Z',
		]];
		$dataset['account_list_members'] = [[
			'list_id' => 'list-1',
			'account_id' => 'https://remote.example/users/bob',
			'created_at' => '2026-11-11T12:50:00Z',
		]];
		$dataset['followed_hashtags'] = [[
			'user_id' => 'alice',
			'hashtag' => 'indieweb',
			'created_at' => '2026-11-11T12:55:00Z',
		]];
		$dataset['counts']['account_lists'] = 1;
		$dataset['counts']['account_list_members'] = 1;
		$dataset['counts']['followed_hashtags'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV7SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications);
		$dataset = $this->v7Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['notifications'] ?? null);
		$stored = $notifications->find('notif-1');
		self::assertNotNull($stored);
		self::assertSame(NotificationType::Mention, $stored->type);
		self::assertSame(NotificationRecordStatus::Visible, $stored->effectiveStatus());
		self::assertSame(NotificationSenderCategory::Follower, $stored->policyCategory);
		self::assertSame(NotificationPolicyAction::Allow, $stored->policyAction);

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['notifications'] ?? null);
	}

	public function testV7SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v7Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('notifications', $report->deferredSections);
	}

	public function testAConflictingNotificationRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$notifications->insert(new Notification('notif-1', 'alice', 'https://remote.example/users/mallory', NotificationType::Mention, 'post-1', Time::parse('2026-11-11T13:00:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications);

		$report = $importer->importJson($this->encode($this->v7Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame('https://remote.example/users/mallory', $notifications->find('notif-1')?->actorId);
	}

	public function testAConflictingNotificationIsReportedWithoutARunner(): void
	{
		$notifications = new InMemoryNotificationRepository();
		$notifications->insert(new Notification('notif-1', 'alice', 'https://remote.example/users/bob', NotificationType::Follow, null, Time::parse('2026-11-11T13:00:00Z')));
		$blocks = new InMemoryBlockRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, $blocks, null, null, null, $notifications);

		$report = $importer->importJson($this->encode($this->v7Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($blocks->findByActor('alice', 'https://remote.example/users/bob'));
		self::assertSame(NotificationType::Follow, $notifications->find('notif-1')?->type);
	}

	/**
	 * The v6 dataset extended with one notification.
	 *
	 * @return array<string, mixed>
	 */
	private function v7Dataset(): array
	{
		$dataset = $this->v6Dataset();
		$dataset['notifications'] = [[
			'id' => 'notif-1',
			'recipient_id' => 'alice',
			'actor_id' => 'https://remote.example/users/bob',
			'type' => 'mention',
			'post_id' => 'post-1',
			'created_at' => '2026-11-11T13:00:00Z',
			'read_at' => null,
			'status' => 'visible',
			'conversation_id' => null,
			'policy_category' => 'follower',
			'policy_action' => 'allow',
		]];
		$dataset['counts']['notifications'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV8SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts);
		$dataset = $this->v8Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['scheduled_posts'] ?? null);
		$stored = $scheduledPosts->find('schedule-1');
		self::assertNotNull($stored);
		self::assertSame('post-2', $stored->postId);
		self::assertNotNull($stored->poll);
		self::assertSame(86400, $stored->poll->expiresInSeconds);
		self::assertSame('Yes', $stored->poll->options[0]->title);

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['scheduled_posts'] ?? null);
	}

	public function testV8SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v8Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('scheduled_posts', $report->deferredSections);
	}

	public function testAConflictingScheduledPostRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$scheduledPosts->insert(new ScheduledPost('schedule-1', 'alice', 'post-2', 'A different scheduled text', Visibility::Public, Time::parse('2026-11-12T10:00:00Z'), Time::parse('2026-11-11T13:05:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts);

		$report = $importer->importJson($this->encode($this->v8Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame('A different scheduled text', $scheduledPosts->find('schedule-1')?->content);
	}

	public function testAConflictingScheduledPostIsReportedWithoutARunner(): void
	{
		$scheduledPosts = new InMemoryScheduledPostRepository();
		$scheduledPosts->insert(new ScheduledPost('schedule-1', 'alice', 'post-2', 'Scheduled hello', Visibility::Public, Time::parse('2026-11-13T10:00:00Z'), Time::parse('2026-11-11T13:05:00Z')));
		$notifications = new InMemoryNotificationRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, $notifications, $scheduledPosts);

		$report = $importer->importJson($this->encode($this->v8Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($notifications->find('notif-1'));
		self::assertSame('2026-11-13T10:00:00Z', Time::format($scheduledPosts->find('schedule-1')->scheduledAt));
	}

	/**
	 * The v7 dataset extended with one scheduled post (with a
	 * relative poll spec).
	 *
	 * @return array<string, mixed>
	 */
	private function v8Dataset(): array
	{
		$dataset = $this->v7Dataset();
		$dataset['scheduled_posts'] = [[
			'id' => 'schedule-1',
			'author_id' => 'alice',
			'post_id' => 'post-2',
			'content' => 'Scheduled hello',
			'content_warning' => null,
			'language' => null,
			'visibility' => 'public',
			'attachment_ids' => ['att-1'],
			'recipient_ids' => [],
			'in_reply_to_id' => null,
			'scheduled_at' => '2026-11-12T10:00:00Z',
			'created_at' => '2026-11-11T13:05:00Z',
			'state' => 'scheduled',
			'published_at' => null,
			'failure_reason' => null,
			'lease_until' => null,
			'poll' => ['options' => ['Yes', 'No'], 'multiple' => false, 'hide_totals' => false, 'expires_in' => 86400, 'expires_at' => null],
		]];
		$dataset['counts']['scheduled_posts'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV9SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts, StoryRepository $stories): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories);
		$dataset = $this->v9Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		foreach (['stories', 'story_views', 'story_reactions', 'story_replies'] as $section) {
			self::assertSame(1, $report->imported[$section] ?? null, $section);
		}
		self::assertNotNull($stories->find('story-1'));
		self::assertCount(1, $stories->viewers('story-1'));
		self::assertCount(1, $stories->reactions('story-1'));
		self::assertCount(1, $stories->replies('story-1', 10));

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		foreach (['stories', 'story_views', 'story_reactions', 'story_replies'] as $section) {
			self::assertSame(1, $second->skipped[$section] ?? null, $section);
		}
		self::assertCount(1, $stories->replies('story-1', 10));
	}

	public function testV9SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v9Dataset()));

		self::assertTrue($report->accepted());
		foreach (['stories', 'story_views', 'story_reactions', 'story_replies'] as $section) {
			self::assertContains($section, $report->deferredSections, $section);
		}
	}

	public function testAConflictingStoryRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$stories->insert(new Story('story-1', 'alice', true, 'https://social.example/stories/story-1', 'A different caption', Time::parse('2026-11-11T13:10:00Z'), Time::parse('2026-11-12T13:10:00Z'), attachmentId: 'att-1'));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories);

		$report = $importer->importJson($this->encode($this->v9Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame('A different caption', $stories->find('story-1')?->caption);
	}

	public function testAConflictingStoryReplyIsReportedWithoutARunner(): void
	{
		$stories = new InMemoryStoryRepository();
		$stories->saveReply(new StoryReply('reply-1', 'story-1', 'https://remote.example/users/bob', 'A different reply', Time::parse('2026-11-11T13:22:00Z')));
		$notifications = new InMemoryNotificationRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, $notifications, null, $stories);

		$report = $importer->importJson($this->encode($this->v9Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($notifications->find('notif-1'));
		self::assertSame('A different reply', $stories->replies('story-1', 10)[0]->content);
	}

	/**
	 * The v8 dataset extended with one story and its view,
	 * reaction and reply.
	 *
	 * @return array<string, mixed>
	 */
	private function v9Dataset(): array
	{
		$dataset = $this->v8Dataset();
		$dataset['stories'] = [[
			'id' => 'story-1',
			'owner_id' => 'alice',
			'local' => true,
			'object_id' => 'https://social.example/stories/story-1',
			'caption' => 'Harbour at dusk',
			'published_at' => '2026-11-11T13:10:00Z',
			'expires_at' => '2026-11-12T13:10:00Z',
			'deleted_at' => null,
			'attachment_id' => 'att-1',
			'remote_media_url' => null,
		]];
		$dataset['story_views'] = [[
			'story_id' => 'story-1',
			'viewer_id' => 'https://remote.example/users/bob',
			'viewed_at' => '2026-11-11T13:20:00Z',
		]];
		$dataset['story_reactions'] = [[
			'story_id' => 'story-1',
			'user_id' => 'https://remote.example/users/bob',
			'emoji' => "\u{2764}\u{FE0F}",
			'created_at' => '2026-11-11T13:21:00Z',
		]];
		$dataset['story_replies'] = [[
			'id' => 'reply-1',
			'story_id' => 'story-1',
			'author_id' => 'https://remote.example/users/bob',
			'content' => 'Beautiful light',
			'created_at' => '2026-11-11T13:22:00Z',
		]];
		$dataset['counts']['stories'] = 1;
		$dataset['counts']['story_views'] = 1;
		$dataset['counts']['story_reactions'] = 1;
		$dataset['counts']['story_replies'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV10SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts, StoryRepository $stories, MediaCollectionRepository $mediaCollections): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections);
		$dataset = $this->v10Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['media_collections'] ?? null);
		self::assertSame(1, $report->imported['media_collection_items'] ?? null);
		self::assertNotNull($mediaCollections->find('collection-1'));
		self::assertSame(1, $mediaCollections->countItems('collection-1'));
		self::assertSame('post-1', $mediaCollections->items('collection-1', 10, 0)[0]->postId);

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['media_collections'] ?? null);
		self::assertSame(1, $second->skipped['media_collection_items'] ?? null);
	}

	public function testV10SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v10Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('media_collections', $report->deferredSections);
		self::assertContains('media_collection_items', $report->deferredSections);
	}

	public function testAConflictingMediaCollectionRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$now = Time::parse('2026-11-11T13:30:00Z');
		$mediaCollections->insert(new MediaCollection('collection-1', 'alice', 'A different title', 'Sunset series', Visibility::Followers, $now, $now));
		$updated = Time::parse('2026-11-11T13:31:00Z');
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections);

		$report = $importer->importJson($this->encode($this->v10Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame('A different title', $mediaCollections->find('collection-1')?->title);
		self::assertSame(0, $mediaCollections->countItems('collection-1'));
		self::assertNotNull($updated);
	}

	public function testAPositionClashIsReportedWithoutARunner(): void
	{
		$mediaCollections = new InMemoryMediaCollectionRepository();
		$now = Time::parse('2026-11-11T13:30:00Z');
		$mediaCollections->insert(new MediaCollection('collection-1', 'alice', 'Harbour shots', 'Sunset series', Visibility::Followers, $now, Time::parse('2026-11-11T13:31:00Z')));
		$mediaCollections->addItem(new MediaCollectionItem('collection-1', 'other-post', 1, Time::parse('2026-11-11T13:31:00Z')));
		$stories = new InMemoryStoryRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, $stories, $mediaCollections);

		$report = $importer->importJson($this->encode($this->v10Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($stories->find('story-1'));
		self::assertSame(1, $mediaCollections->countItems('collection-1'));
	}

	/**
	 * The v9 dataset extended with one media collection and its
	 * single item.
	 *
	 * @return array<string, mixed>
	 */
	private function v10Dataset(): array
	{
		$dataset = $this->v9Dataset();
		$dataset['posts'][0]['attachment_ids'] = ['att-1'];
		$dataset['media_collections'] = [[
			'id' => 'collection-1',
			'owner_id' => 'alice',
			'title' => 'Harbour shots',
			'description' => 'Sunset series',
			'audience' => 'followers',
			'created_at' => '2026-11-11T13:30:00Z',
			'updated_at' => '2026-11-11T13:31:00Z',
		]];
		$dataset['media_collection_items'] = [[
			'collection_id' => 'collection-1',
			'post_id' => 'post-1',
			'position' => 1,
			'added_at' => '2026-11-11T13:32:00Z',
		]];
		$dataset['counts']['media_collections'] = 1;
		$dataset['counts']['media_collection_items'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV11SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts, StoryRepository $stories, MediaCollectionRepository $mediaCollections, FilterRuleRepository $filterRules): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules);
		$dataset = $this->v11Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['keyword_filters'] ?? null);
		$stored = $filterRules->find('filter-1');
		self::assertNotNull($stored);
		self::assertSame(FilterAction::Hide, $stored->action);
		self::assertSame([FilterContext::Home, FilterContext::Public], $stored->contexts);
		self::assertSame('spoiler', $stored->keywords[0]->text);
		self::assertTrue($stored->keywords[0]->wholeWord);

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['keyword_filters'] ?? null);
	}

	public function testV11SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v11Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('keyword_filters', $report->deferredSections);
	}

	public function testAConflictingFilterRuleRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$filterRules->insert(new FilterRule('filter-1', 'alice', 'A different name', FilterAction::Hide, [FilterContext::Home], [new FilterKeyword('spoiler', true)], Time::parse('2026-11-11T13:40:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules);

		$report = $importer->importJson($this->encode($this->v11Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame('A different name', $filterRules->find('filter-1')?->name);
	}

	public function testAConflictingFilterRuleIsReportedWithoutARunner(): void
	{
		$filterRules = new InMemoryFilterRuleRepository();
		$filterRules->insert(new FilterRule('filter-1', 'alice', 'Spoilers', FilterAction::Warn, [FilterContext::Home, FilterContext::Public], [new FilterKeyword('spoiler', true), new FilterKeyword('ending', false)], Time::parse('2026-11-11T13:40:00Z')));
		$mediaCollections = new InMemoryMediaCollectionRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, $mediaCollections, $filterRules);

		$report = $importer->importJson($this->encode($this->v11Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($mediaCollections->find('collection-1'));
		self::assertSame(FilterAction::Warn, $filterRules->find('filter-1')?->action);
	}

	/**
	 * The v10 dataset extended with one keyword filter.
	 *
	 * @return array<string, mixed>
	 */
	private function v11Dataset(): array
	{
		$dataset = $this->v10Dataset();
		$dataset['keyword_filters'] = [[
			'id' => 'filter-1',
			'user_id' => 'alice',
			'name' => 'Spoilers',
			'action' => 'hide',
			'contexts' => ['home', 'public'],
			'keywords' => [
				['text' => 'spoiler', 'whole_word' => true],
				['text' => 'ending', 'whole_word' => false],
			],
			'created_at' => '2026-11-11T13:40:00Z',
			'expires_at' => null,
		]];
		$dataset['counts']['keyword_filters'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV12SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts, StoryRepository $stories, MediaCollectionRepository $mediaCollections, FilterRuleRepository $filterRules, AccountMoveRepository $accountMoves): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves);
		$dataset = $this->v12Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['account_moves'] ?? null);
		$stored = $accountMoves->find('https://remote.example/activities/move-1');
		self::assertNotNull($stored);
		self::assertSame(AccountMoveState::Pending, $stored->state);
		self::assertSame(['follower-1'], $stored->processedFollowerIds);

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['account_moves'] ?? null);
	}

	public function testV12SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v12Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('account_moves', $report->deferredSections);
	}

	public function testAConflictingAccountMoveRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$accountMoves->insert(new AccountMove('https://remote.example/activities/move-1', 'https://remote.example/users/bob', 'https://remote.example/users/bob-new', 'https://remote.example/users/bob-new/inbox', AccountMoveDirection::Inbound, AccountMoveState::Completed, [], ['follower-1'], Time::parse('2026-11-11T13:45:00Z'), Time::parse('2026-11-11T13:46:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves);

		$report = $importer->importJson($this->encode($this->v12Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame(AccountMoveState::Completed, $accountMoves->find('https://remote.example/activities/move-1')?->state);
	}

	public function testAConflictingAccountMoveIsReportedWithoutARunner(): void
	{
		$accountMoves = new InMemoryAccountMoveRepository();
		$accountMoves->insert(new AccountMove('https://remote.example/activities/move-1', 'https://remote.example/users/bob', 'https://remote.example/users/someone-else', 'https://remote.example/users/bob-new/inbox', AccountMoveDirection::Inbound, AccountMoveState::Pending, [], ['follower-1'], Time::parse('2026-11-11T13:45:00Z'), Time::parse('2026-11-11T13:46:00Z')));
		$filterRules = new InMemoryFilterRuleRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, $filterRules, $accountMoves);

		$report = $importer->importJson($this->encode($this->v12Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($filterRules->find('filter-1'));
		self::assertSame('https://remote.example/users/someone-else', $accountMoves->find('https://remote.example/activities/move-1')?->targetActorId);
	}

	/**
	 * The v11 dataset extended with one inbound account move.
	 *
	 * @return array<string, mixed>
	 */
	private function v12Dataset(): array
	{
		$dataset = $this->v11Dataset();
		$dataset['account_moves'] = [[
			'event_id' => 'https://remote.example/activities/move-1',
			'origin_actor' => 'https://remote.example/users/bob',
			'target_actor' => 'https://remote.example/users/bob-new',
			'target_inbox' => 'https://remote.example/users/bob-new/inbox',
			'direction' => 'inbound',
			'state' => 'pending',
			'processed_outgoing_ids' => [],
			'processed_follower_ids' => ['follower-1'],
			'created_at' => '2026-11-11T13:45:00Z',
			'updated_at' => '2026-11-11T13:46:00Z',
		]];
		$dataset['counts']['account_moves'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV13SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts, StoryRepository $stories, MediaCollectionRepository $mediaCollections, FilterRuleRepository $filterRules, AccountMoveRepository $accountMoves, ReportRepository $reports, ModerationActionRepository $moderationActions, HeldPostRepository $heldPosts): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts);
		$dataset = $this->v13Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		foreach (['reports', 'moderation_actions', 'held_posts'] as $section) {
			self::assertSame(1, $report->imported[$section] ?? null, $section);
		}
		$storedReport = $reports->find('report-1');
		self::assertNotNull($storedReport);
		self::assertSame(ModerationDecision::SilenceActor, $storedReport->decision);
		self::assertNotNull($moderationActions->find('action-1'));
		self::assertNotNull($heldPosts->find('held-1'));

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		foreach (['reports', 'moderation_actions', 'held_posts'] as $section) {
			self::assertSame(1, $second->skipped[$section] ?? null, $section);
		}
	}

	public function testV13SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v13Dataset()));

		self::assertTrue($report->accepted());
		foreach (['reports', 'moderation_actions', 'held_posts'] as $section) {
			self::assertContains($section, $report->deferredSections, $section);
		}
	}

	public function testAConflictingReportRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$reports->insert(new Report('report-1', 'https://remote.example/users/bob', ReportTargetType::Post, 'post-1', ReportReason::Spam, 'Reposts the same link hourly', ['https://remote.example/evidence/1'], ReportStatus::Resolved, ModerationDecision::SilenceActor, 'alice', 'A different resolution', Time::parse('2026-11-11T14:00:00Z'), Time::parse('2026-11-11T14:05:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts);

		$report = $importer->importJson($this->encode($this->v13Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame('A different resolution', $reports->find('report-1')?->resolution);
	}

	public function testAConflictingHeldPostIsReportedWithoutARunner(): void
	{
		$heldPosts = new InMemoryHeldPostRepository();
		$heldPosts->insert(new HeldPost('held-1', 'alice', ['content' => 'Hello held world'], 'a different reason', HeldPostStatus::Pending, null, Time::parse('2026-11-11T14:10:00Z')));
		$accountMoves = new InMemoryAccountMoveRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, $accountMoves, null, null, $heldPosts);

		$report = $importer->importJson($this->encode($this->v13Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($accountMoves->find('https://remote.example/activities/move-1'));
		self::assertSame('a different reason', $heldPosts->find('held-1')?->reason);
	}

	/**
	 * The v12 dataset extended with one report, one moderation
	 * action and one held post.
	 *
	 * @return array<string, mixed>
	 */
	private function v13Dataset(): array
	{
		$dataset = $this->v12Dataset();
		$dataset['reports'] = [[
			'id' => 'report-1',
			'reporter_id' => 'https://remote.example/users/bob',
			'target_type' => 'post',
			'target_id' => 'post-1',
			'reason' => 'spam',
			'comment' => 'Reposts the same link hourly',
			'evidence' => ['https://remote.example/evidence/1'],
			'status' => 'resolved',
			'decision' => 'silence_actor',
			'moderator_id' => 'alice',
			'resolution' => 'Silenced for 30 days',
			'created_at' => '2026-11-11T14:00:00Z',
			'updated_at' => '2026-11-11T14:05:00Z',
		]];
		$dataset['moderation_actions'] = [[
			'id' => 'action-1',
			'kind' => 'silence_actor',
			'target' => 'https://remote.example/users/bob',
			'report_id' => 'report-1',
			'moderator_id' => 'alice',
			'note' => null,
			'created_at' => '2026-11-11T14:05:00Z',
			'reversed_at' => null,
			'reversed_by' => null,
			'reversal_note' => null,
			'public_comment' => null,
		]];
		$dataset['held_posts'] = [[
			'id' => 'held-1',
			'author_id' => 'alice',
			'reason' => 'new account link',
			'status' => 'pending',
			'post_id' => null,
			'created_at' => '2026-11-11T14:10:00Z',
			'reviewed_by' => null,
			'reviewed_at' => null,
			'review_note' => null,
			'draft' => ['content' => 'Hello held world'],
		]];
		$dataset['counts']['reports'] = 1;
		$dataset['counts']['moderation_actions'] = 1;
		$dataset['counts']['held_posts'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV14SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts, StoryRepository $stories, MediaCollectionRepository $mediaCollections, FilterRuleRepository $filterRules, AccountMoveRepository $accountMoves, ReportRepository $reports, ModerationActionRepository $moderationActions, HeldPostRepository $heldPosts, LocalActorProfileProvider $profileProvider, LocalActorProfileWriter $profileWriter): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter);
		$dataset = $this->v14Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['profile_metadata'] ?? null);
		$stored = $profileProvider->profile('alice');
		self::assertNotNull($stored);
		self::assertSame('Alice Example', $stored->displayName);
		self::assertSame('Website', $stored->fields[0]->name);
		self::assertTrue($stored->fields[0]->verified);

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['profile_metadata'] ?? null);
	}

	public function testV14SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v14Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('profile_metadata', $report->deferredSections);
	}

	public function testAConflictingProfileRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$profileWriter->save(new LocalActorProfile('alice', 'A Different Name', 'Writes about harbour light.', 'https://social.example/avatars/alice.png', null, [], [new LocalActorProfileField('Website', 'https://alice.example', true)], false, false, Time::parse('2026-11-11T14:15:00Z'), Time::parse('2026-11-01T09:00:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter);

		$report = $importer->importJson($this->encode($this->v14Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame('A Different Name', $profileProvider->profile('alice')?->displayName);
	}

	public function testAConflictingProfileIsReportedWithoutARunner(): void
	{
		$profileStore = new InMemoryLocalActorProfileProvider();
		$profileStore->save(new LocalActorProfile('alice', 'Alice Example', 'A different summary.', null, null, [], [], false, false, Time::parse('2026-11-11T14:15:00Z')));
		$heldPosts = new InMemoryHeldPostRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, $heldPosts, $profileStore, $profileStore);

		$report = $importer->importJson($this->encode($this->v14Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($heldPosts->find('held-1'));
		self::assertSame('A different summary.', $profileStore->profile('alice')?->summary);
	}

	/**
	 * The v13 dataset extended with alice's profile metadata.
	 *
	 * @return array<string, mixed>
	 */
	private function v14Dataset(): array
	{
		$dataset = $this->v13Dataset();
		$dataset['profile_metadata'] = [[
			'user_id' => 'alice',
			'display_name' => 'Alice Example',
			'summary' => 'Writes about harbour light.',
			'avatar' => 'https://social.example/avatars/alice.png',
			'header' => null,
			'attachments' => [],
			'fields' => [
				['name' => 'Website', 'value' => 'https://alice.example', 'verified' => true],
			],
			'locked' => false,
			'hide_collections' => false,
			'updated_at' => '2026-11-11T14:15:00Z',
			'created_at' => '2026-11-01T09:00:00Z',
		]];
		$dataset['counts']['profile_metadata'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV15SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts, StoryRepository $stories, MediaCollectionRepository $mediaCollections, FilterRuleRepository $filterRules, AccountMoveRepository $accountMoves, ReportRepository $reports, ModerationActionRepository $moderationActions, HeldPostRepository $heldPosts, LocalActorProfileProvider $profileProvider, LocalActorProfileWriter $profileWriter): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter);
		$dataset = $this->v15Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['media_processing'] ?? null);
		$stored = $media->find('att-1');
		self::assertNotNull($stored);
		self::assertSame(MediaProcessingState::Failed, $stored->processingState);
		self::assertSame(2, $stored->processingAttempts);
		self::assertSame('transcode exploded', $stored->processingError);

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['media_processing'] ?? null);
	}

	public function testV15SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v15Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('media_processing', $report->deferredSections);
	}

	public function testAMediaConflictRollsBackProcessingWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$media->insert(new Attachment('att-1', 'alice', 'attachments/other.webp', 'media/att-1/thumbnail.webp', 'image/webp', 800, 600, 1024, 'A sunset over the harbour', Time::parse('2026-11-11T10:05:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter);

		$report = $importer->importJson($this->encode($this->v15Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame(MediaProcessingState::Ready, $media->find('att-1')?->processingState);
	}

	public function testAMediaConflictLeavesProcessingAppliedWithoutARunner(): void
	{
		$media = new InMemoryAttachmentRepository();
		$media->insert(new Attachment('att-1', 'alice', 'attachments/other.webp', 'media/att-1/thumbnail.webp', 'image/webp', 800, 600, 1024, 'A sunset over the harbour', Time::parse('2026-11-11T10:05:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, $media);

		$report = $importer->importJson($this->encode($this->v15Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertSame(MediaProcessingState::Failed, $media->find('att-1')?->processingState);
	}

	/**
	 * The v14 dataset extended with the exported processing state
	 * of att-1 (failed after two attempts).
	 *
	 * @return array<string, mixed>
	 */
	private function v15Dataset(): array
	{
		$dataset = $this->v14Dataset();
		$dataset['media_processing'] = [[
			'attachment_id' => 'att-1',
			'state' => 'failed',
			'attempts' => 2,
			'error' => 'transcode exploded',
		]];
		$dataset['counts']['media_processing'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV16SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts, StoryRepository $stories, MediaCollectionRepository $mediaCollections, FilterRuleRepository $filterRules, AccountMoveRepository $accountMoves, ReportRepository $reports, ModerationActionRepository $moderationActions, HeldPostRepository $heldPosts, LocalActorProfileProvider $profileProvider, LocalActorProfileWriter $profileWriter, RecommendationRepository $recommendations): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter, $recommendations);
		$dataset = $this->v16Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		foreach (['recommendation_preferences', 'recommendation_feedback', 'recommendation_signals'] as $section) {
			self::assertSame(1, $report->imported[$section] ?? null, $section);
		}
		$preference = $recommendations->preference('alice');
		self::assertNotNull($preference);
		self::assertTrue($preference->behavioralConsent);
		self::assertSame(['indieweb'], $preference->interests);
		self::assertSame(RecommendationFeedbackKind::Hide, $recommendations->feedback('alice', 'https://social.example/api/v1/posts/post-1')?->kind);
		self::assertSame(1, $recommendations->signalCount('alice'));

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		foreach (['recommendation_preferences', 'recommendation_feedback', 'recommendation_signals'] as $section) {
			self::assertSame(1, $second->skipped[$section] ?? null, $section);
		}
		self::assertSame(1, $recommendations->signalCount('alice'));
	}

	public function testV16SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v16Dataset()));

		self::assertTrue($report->accepted());
		foreach (['recommendation_preferences', 'recommendation_feedback', 'recommendation_signals'] as $section) {
			self::assertContains($section, $report->deferredSections, $section);
		}
	}

	public function testAConflictingPreferenceRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter, $recommendations] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$recommendations->savePreference(new RecommendationPreference('alice', false, true, ['indieweb'], ['en'], Time::parse('2026-11-11T14:20:00Z')));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter, $recommendations);

		$report = $importer->importJson($this->encode($this->v16Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertFalse($recommendations->preference('alice')?->enabled);
	}

	public function testAConflictingFeedbackIsReportedWithoutARunner(): void
	{
		$recommendations = new InMemoryRecommendationRepository();
		$recommendations->saveFeedback(new RecommendationFeedback('alice', 'https://social.example/api/v1/posts/post-1', RecommendationFeedbackKind::Less, Time::parse('2026-11-11T14:21:00Z')));
		$heldPosts = new InMemoryHeldPostRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, $heldPosts, null, null, $recommendations);

		$report = $importer->importJson($this->encode($this->v16Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($heldPosts->find('held-1'));
		self::assertSame(RecommendationFeedbackKind::Less, $recommendations->feedback('alice', 'https://social.example/api/v1/posts/post-1')?->kind);
	}

	/**
	 * The v15 dataset extended with alice's recommendation
	 * preference, one feedback and one consented signal.
	 *
	 * @return array<string, mixed>
	 */
	private function v16Dataset(): array
	{
		$dataset = $this->v15Dataset();
		$dataset['recommendation_preferences'] = [[
			'user_id' => 'alice',
			'enabled' => true,
			'behavioral_consent' => true,
			'interests' => ['indieweb'],
			'languages' => ['en'],
			'updated_at' => '2026-11-11T14:20:00Z',
		]];
		$dataset['recommendation_feedback'] = [[
			'user_id' => 'alice',
			'candidate_id' => 'https://social.example/api/v1/posts/post-1',
			'action' => 'hide',
			'created_at' => '2026-11-11T14:21:00Z',
		]];
		$dataset['recommendation_signals'] = [[
			'id' => 'signal-1',
			'user_id' => 'alice',
			'kind' => 'like',
			'candidate_id' => 'https://social.example/api/v1/posts/post-1',
			'created_at' => '2026-11-11T14:22:00Z',
		]];
		$dataset['counts']['recommendation_preferences'] = 1;
		$dataset['counts']['recommendation_feedback'] = 1;
		$dataset['counts']['recommendation_signals'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV17SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts, StoryRepository $stories, MediaCollectionRepository $mediaCollections, FilterRuleRepository $filterRules, AccountMoveRepository $accountMoves, ReportRepository $reports, ModerationActionRepository $moderationActions, HeldPostRepository $heldPosts, LocalActorProfileProvider $profileProvider, LocalActorProfileWriter $profileWriter, RecommendationRepository $recommendations, AtprotoPublicationRepository $atprotoPublications): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter, $recommendations, $atprotoPublications);
		$dataset = $this->v17Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		self::assertSame(1, $report->imported['atproto_publications'] ?? null);
		$stored = $atprotoPublications->findForPost('alice', 'post-1', 'did:plc:alice');
		self::assertNotNull($stored);
		self::assertSame('3kxyzabc123', $stored->rkey);
		self::assertSame('bafy-test-cid', $stored->cid);

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		self::assertSame(1, $second->skipped['atproto_publications'] ?? null);
	}

	public function testV17SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v17Dataset()));

		self::assertTrue($report->accepted());
		self::assertContains('atproto_publications', $report->deferredSections);
	}

	public function testAConflictingPublicationRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter, $recommendations, $atprotoPublications] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$atprotoPublications->insert(new AtprotoPublication('alice', 'post-1', '3kxyzabc123', 'at://did:plc:alice/app.bsky.feed.post/3kxyzabc123', Time::parse('2026-11-11T14:30:00Z'), pdsUrl: 'https://pds.example', cid: 'bafy-other-cid'));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter, $recommendations, $atprotoPublications);

		$report = $importer->importJson($this->encode($this->v17Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame('bafy-other-cid', $atprotoPublications->findForPost('alice', 'post-1', 'did:plc:alice')?->cid);
	}

	public function testAConflictingPublicationIsReportedWithoutARunner(): void
	{
		$atprotoPublications = new InMemoryAtprotoPublicationRepository();
		$atprotoPublications->insert(new AtprotoPublication('alice', 'post-1', '3kother9999', 'at://did:plc:alice/app.bsky.feed.post/3kother9999', Time::parse('2026-11-11T14:30:00Z'), pdsUrl: 'https://pds.example'));
		$recommendations = new InMemoryRecommendationRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, $recommendations, $atprotoPublications);

		$report = $importer->importJson($this->encode($this->v17Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertSame(1, $recommendations->signalCount('alice'));
		self::assertSame('3kother9999', $atprotoPublications->findForPost('alice', 'post-1', 'did:plc:alice')?->rkey);
	}

	/**
	 * The v16 dataset extended with alice's ATProto publication
	 * of post-1.
	 *
	 * @return array<string, mixed>
	 */
	private function v17Dataset(): array
	{
		$dataset = $this->v16Dataset();
		$dataset['atproto_publications'] = [[
			'local_user_id' => 'alice',
			'post_id' => 'post-1',
			'account_did' => 'did:plc:alice',
			'rkey' => '3kxyzabc123',
			'uri' => 'at://did:plc:alice/app.bsky.feed.post/3kxyzabc123',
			'cid' => 'bafy-test-cid',
			'pds_url' => 'https://pds.example',
			'published_at' => '2026-11-11T14:30:00Z',
		]];
		$dataset['counts']['atproto_publications'] = 1;

		return $dataset;
	}

	#[DataProvider('v2Worlds')]
	public function testV18SectionsImportThroughTheirPorts(PdsRepository $pds, ?Connection $connection, PostRepository $posts, FollowerRepository $followers, FollowingRepository $following, ActivityLog $activityLog, JobQueue $queue, PostRevisionRepository $revisions, AttachmentRepository $media, ReactionRepository $reactions, FavouriteRepository $favourites, BoostRepository $boosts, BookmarkRepository $bookmarks, PostPinRepository $postPins, BlockRepository $blocks, MuteRepository $mutes, AccountListRepository $accountLists, FollowedHashtagRepository $followedHashtags, NotificationRepository $notifications, ScheduledPostRepository $scheduledPosts, StoryRepository $stories, MediaCollectionRepository $mediaCollections, FilterRuleRepository $filterRules, AccountMoveRepository $accountMoves, ReportRepository $reports, ModerationActionRepository $moderationActions, HeldPostRepository $heldPosts, LocalActorProfileProvider $profileProvider, LocalActorProfileWriter $profileWriter, RecommendationRepository $recommendations, AtprotoPublicationRepository $atprotoPublications, AtprotoInboundRepository $atprotoInbound): void
	{
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter, $recommendations, $atprotoPublications, $atprotoInbound);
		$dataset = $this->v18Dataset();

		$report = $importer->importJson($this->encode($dataset));

		self::assertTrue($report->accepted(), json_encode($report->conflicts));
		foreach (['atproto_sync_checkpoints', 'atproto_remote_records', 'atproto_remote_accounts'] as $section) {
			self::assertSame(1, $report->imported[$section] ?? null, $section);
		}
		$checkpoint = $atprotoInbound->checkpoint('relay');
		self::assertNotNull($checkpoint);
		self::assertSame(42, $checkpoint->lastSequence);
		self::assertNotNull($atprotoInbound->record('relay', 'at://did:plc:bob/app.bsky.feed.post/3kxyzremote1'));
		self::assertNotNull($atprotoInbound->account('relay', 'did:plc:bob'));

		$second = $importer->importJson($this->encode($dataset));
		self::assertTrue($second->accepted());
		foreach (['atproto_sync_checkpoints', 'atproto_remote_records', 'atproto_remote_accounts'] as $section) {
			self::assertSame(1, $second->skipped[$section] ?? null, $section);
		}
	}

	public function testV18SectionsStayDeferredWithoutPorts(): void
	{
		$report = $this->importer(new InMemoryPdsRepository(), null)->importJson($this->encode($this->v18Dataset()));

		self::assertTrue($report->accepted());
		foreach (['atproto_sync_checkpoints', 'atproto_remote_records', 'atproto_remote_accounts'] as $section) {
			self::assertContains($section, $report->deferredSections, $section);
		}
	}

	public function testAConflictingCheckpointRollsBackWithARunner(): void
	{
		[$pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter, $recommendations, $atprotoPublications, $atprotoInbound] = self::v2Worlds()['pdo'];
		assert($connection instanceof Connection);
		$atprotoInbound->saveCheckpoint(new AtprotoSyncCheckpoint('relay', 'other-cursor', 1, Time::parse('2026-11-11T14:35:00Z'), Time::parse('2026-11-11T14:36:00Z'), null, false, false));
		$importer = new CutoverImporter(new CutoverValidator(), $pds, $connection, $posts, $followers, $following, $activityLog, $queue, $revisions, $media, $reactions, $favourites, $boosts, $bookmarks, $postPins, $blocks, $mutes, $accountLists, $followedHashtags, $notifications, $scheduledPosts, $stories, $mediaCollections, $filterRules, $accountMoves, $reports, $moderationActions, $heldPosts, $profileProvider, $profileWriter, $recommendations, $atprotoPublications, $atprotoInbound);

		$report = $importer->importJson($this->encode($this->v18Dataset()));

		self::assertFalse($report->accepted());
		self::assertTrue($report->rolledBack);
		self::assertNull($posts->find('post-1'));
		self::assertSame('other-cursor', $atprotoInbound->checkpoint('relay')?->cursor);
	}

	public function testAConflictingRemoteAccountIsReportedWithoutARunner(): void
	{
		$atprotoInbound = new InMemoryAtprotoInboundRepository();
		$atprotoInbound->saveAccount(new AtprotoRemoteAccount('relay', 'did:plc:bob', 'robert.example', AtprotoAccountStatus::Active, true, Time::parse('2026-11-11T14:34:00Z')));
		$atprotoPublications = new InMemoryAtprotoPublicationRepository();
		$importer = new CutoverImporter(new CutoverValidator(), new InMemoryPdsRepository(), null, new InMemoryPostRepository(), null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, $atprotoPublications, $atprotoInbound);

		$report = $importer->importJson($this->encode($this->v18Dataset()));

		self::assertFalse($report->accepted());
		self::assertSame(CutoverImportReport::STATUS_CONFLICT, $report->status());
		self::assertNotNull($atprotoPublications->findForPost('alice', 'post-1', 'did:plc:alice'));
		self::assertSame('robert.example', $atprotoInbound->account('relay', 'did:plc:bob')?->handle);
	}

	/**
	 * The v17 dataset extended with bob's inbound sync state:
	 * one checkpoint, one remote record, one remote account.
	 *
	 * @return array<string, mixed>
	 */
	private function v18Dataset(): array
	{
		$dataset = $this->v17Dataset();
		$dataset['atproto_sync_checkpoints'] = [[
			'source' => 'relay',
			'cursor' => '3abc-cursor',
			'last_sequence' => 42,
			'last_event_at' => '2026-11-11T14:35:00Z',
			'last_attempt_at' => '2026-11-11T14:36:00Z',
			'last_error' => null,
			'stale' => false,
			'reconcile_required' => false,
		]];
		$dataset['atproto_remote_records'] = [[
			'source' => 'relay',
			'did' => 'did:plc:bob',
			'collection' => 'app.bsky.feed.post',
			'rkey' => '3kxyzremote1',
			'uri' => 'at://did:plc:bob/app.bsky.feed.post/3kxyzremote1',
			'cid' => 'bafy-remote-cid',
			'rev' => 'rev1',
			'sequence' => 7,
			'record' => ['text' => 'hi from bob'],
			'deleted' => false,
			'published_at' => '2026-11-11T14:32:00Z',
			'received_at' => '2026-11-11T14:33:00Z',
			'updated_at' => '2026-11-11T14:33:00Z',
			'labels' => [],
		]];
		$dataset['atproto_remote_accounts'] = [[
			'source' => 'relay',
			'did' => 'did:plc:bob',
			'handle' => 'bob.example',
			'status' => 'active',
			'active' => true,
			'updated_at' => '2026-11-11T14:34:00Z',
		]];
		$dataset['counts']['atproto_sync_checkpoints'] = 1;
		$dataset['counts']['atproto_remote_records'] = 1;
		$dataset['counts']['atproto_remote_accounts'] = 1;

		return $dataset;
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
