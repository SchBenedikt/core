<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Migration;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccountStatus;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublication;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoRemoteAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoRemoteRecord;
use AlohaSocial\Core\Domain\Atproto\AtprotoSyncCheckpoint;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsBlob;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsCommit;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsEvent;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsIdentity;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsKey;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcOperation;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRecord;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsSchema;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Collection\InMemoryMediaCollectionRepository;
use AlohaSocial\Core\Domain\Collection\MediaCollection;
use AlohaSocial\Core\Domain\Collection\MediaCollectionItem;
use AlohaSocial\Core\Domain\Collection\MediaCollectionRepository;
use AlohaSocial\Core\Domain\Collection\MediaCollectionSchema;
use AlohaSocial\Core\Domain\Collection\PdoMediaCollectionRepository;
use AlohaSocial\Core\Domain\Federation\ActivityLogSchema;
use AlohaSocial\Core\Domain\Federation\AccountMove;
use AlohaSocial\Core\Domain\Federation\AccountMoveDirection;
use AlohaSocial\Core\Domain\Federation\AccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\AccountMoveSchema;
use AlohaSocial\Core\Domain\Federation\AccountMoveState;
use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\InMemoryActivityLog;
use AlohaSocial\Core\Domain\Federation\PdoActivityLog;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Domain\Federation\InMemoryAccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePollRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePollRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\RemotePoll;
use AlohaSocial\Core\Domain\Federation\RemotePollOption;
use AlohaSocial\Core\Domain\Federation\RemotePollRepository;
use AlohaSocial\Core\Domain\Federation\RemotePollSchema;
use AlohaSocial\Core\Domain\Federation\RemotePollVote;
use AlohaSocial\Core\Domain\Federation\RemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePostSchema;
use AlohaSocial\Core\Domain\Federation\PdoAccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\BlockSchema;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowerSchema;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileField;
use AlohaSocial\Core\Domain\Federation\Mute;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Federation\MuteSchema;
use AlohaSocial\Core\Domain\Federation\PdoBlockRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowerRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Domain\Federation\PdoMuteRepository;
use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterKeyword;
use AlohaSocial\Core\Domain\Filter\FilterRule;
use AlohaSocial\Core\Domain\Filter\FilterRuleRepository;
use AlohaSocial\Core\Domain\Filter\FilterSchema;
use AlohaSocial\Core\Domain\Filter\InMemoryFilterRuleRepository;
use AlohaSocial\Core\Domain\Filter\PdoFilterRuleRepository;
use AlohaSocial\Core\Domain\Interaction\InMemoryReactionRepository;
use AlohaSocial\Core\Domain\Interaction\PdoReactionRepository;
use AlohaSocial\Core\Domain\Interaction\Reaction;
use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionSchema;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\AttachmentSchema;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaProcessingState;
use AlohaSocial\Core\Domain\Media\PdoAttachmentRepository;
use AlohaSocial\Core\Domain\Moderation\HeldPost;
use AlohaSocial\Core\Domain\Moderation\HeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\HeldPostSchema;
use AlohaSocial\Core\Domain\Moderation\HeldPostStatus;
use AlohaSocial\Core\Domain\Moderation\InMemoryHeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\InMemoryModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\InMemoryReportRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationAction;
use AlohaSocial\Core\Domain\Moderation\ModerationActionKind;
use AlohaSocial\Core\Domain\Moderation\ModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationActionSchema;
use AlohaSocial\Core\Domain\Moderation\PdoHeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\PdoModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\PdoReportRepository;
use AlohaSocial\Core\Domain\Moderation\Report;
use AlohaSocial\Core\Domain\Moderation\ReportReason;
use AlohaSocial\Core\Domain\Moderation\ReportRepository;
use AlohaSocial\Core\Domain\Moderation\ReportSchema;
use AlohaSocial\Core\Domain\Moderation\ReportStatus;
use AlohaSocial\Core\Domain\Moderation\ReportTargetType;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationRepository;
use AlohaSocial\Core\Domain\Notification\Notification;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Notification\NotificationSchema;
use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Domain\Notification\PdoNotificationRepository;
use AlohaSocial\Core\Domain\Post\Bookmark;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\BookmarkSchema;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\BoostSchema;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\FavouriteSchema;
use AlohaSocial\Core\Domain\Post\InMemoryBookmarkRepository;
use AlohaSocial\Core\Domain\Post\InMemoryBoostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryFavouriteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostPinRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRevisionRepository;
use AlohaSocial\Core\Domain\Post\PdoBookmarkRepository;
use AlohaSocial\Core\Domain\Post\PdoBoostRepository;
use AlohaSocial\Core\Domain\Post\PdoFavouriteRepository;
use AlohaSocial\Core\Domain\Post\PdoPostPinRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRevisionRepository;
use AlohaSocial\Core\Domain\Post\Poll;
use AlohaSocial\Core\Domain\Post\PollOption;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostPin;
use AlohaSocial\Core\Domain\Post\PostPinRepository;
use AlohaSocial\Core\Domain\Post\PostPinSchema;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\PostRevision;
use AlohaSocial\Core\Domain\Post\PostRevisionRepository;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Domain\Post\PollSchema;
use AlohaSocial\Core\Domain\Post\QuoteState;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Recommendation\InMemoryRecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\PdoRecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationFeedback;
use AlohaSocial\Core\Domain\Recommendation\RecommendationFeedbackKind;
use AlohaSocial\Core\Domain\Recommendation\RecommendationPreference;
use AlohaSocial\Core\Domain\Recommendation\RecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSchema;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSignal;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSignalKind;
use AlohaSocial\Core\Domain\Scheduling\InMemoryScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\PdoScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPoll;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPost;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostSchema;
use AlohaSocial\Core\Domain\Story\InMemoryStoryRepository;
use AlohaSocial\Core\Domain\Story\PdoStoryRepository;
use AlohaSocial\Core\Domain\Story\Story;
use AlohaSocial\Core\Domain\Story\StoryReaction;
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
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Jobs\PdoJobQueue;
use AlohaSocial\Core\Migration\CutoverExporter;
use AlohaSocial\Core\Migration\CutoverImporter;
use AlohaSocial\Core\Migration\CutoverValidator;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Protocol\Atproto\Repository\DagCbor;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Round-trip proof for the exporter: seed a world through the
 * ports, export it, validate the export, import it into a fresh
 * world and compare the state that matters. Sections without an
 * enumeration port (queue, activity log, moves, remote records)
 * must be named as omitted, never silently dropped.
 */
final class CutoverExporterTest extends TestCase
{
	/**
	 * @return array<string, array{0: bool}>
	 */
	public static function worlds(): array
	{
		return ['in-memory' => [false], 'pdo' => [true]];
	}

	#[DataProvider('worlds')]
	public function testExportValidatesAndRoundTrips(bool $pdo): void
	{
		$source = $this->world($pdo);
		$this->seed($source);
		$exporter = $this->exporter($source);

		$report = $exporter->export(Time::parse('2026-11-11T15:00:00Z'));

		foreach (['queue', 'activity_log'] as $section) {
			self::assertNotContains($section, $report->omittedSections, $section);
		}
		foreach ([] as $section) {
			self::assertContains($section, $report->omittedSections, $section);
		}
		self::assertNotContains('posts', $report->omittedSections);
		self::assertNotContains('account_moves', $report->omittedSections);
		self::assertNotContains('atproto_remote_records', $report->omittedSections);
		self::assertSame(1, $report->counts()['atproto_remote_records'] ?? null);
		self::assertSame(1, $report->counts()['atproto_remote_accounts'] ?? null);
		self::assertSame(2, $report->counts()['queue'] ?? null);
		self::assertSame(1, $report->counts()['activity_log'] ?? null);
		self::assertSame(2, $report->counts()['remote_posts'] ?? null);
		self::assertSame(1, $report->counts()['account_moves'] ?? null);
		self::assertSame(25, $report->dataset['version']);
		self::assertSame(5, $report->counts()['posts'] ?? null);
		self::assertSame(2, $report->counts()['stories'] ?? null);

		$json = $exporter->exportJson(Time::parse('2026-11-11T15:00:00Z'));
		$validation = (new CutoverValidator())->validateJson($json, 'roundtrip.json');
		self::assertTrue(
			$validation->passed(),
			json_encode(array_map(static fn ($v): array => [$v->record, $v->field, $v->message], $validation->violations()), JSON_THROW_ON_ERROR),
		);

		$destination = $this->world($pdo);
		$import = $this->importer($destination)->importJson($json, 'roundtrip.json');
		self::assertTrue($import->accepted(), json_encode($import->conflicts, JSON_THROW_ON_ERROR));

		$post = $destination['posts']->find('post-1');
		self::assertNotNull($post);
		self::assertSame(4, $post->poll?->votesCount);
		self::assertSame('https://remote.example/notes/9', $post->quotedObjectId);
		self::assertSame(Visibility::Followers, $destination['posts']->find('post-followers')?->visibility);
		self::assertSame(['bob'], $destination['posts']->find('post-direct')?->recipientIds);
		self::assertNotNull($destination['posts']->find('post-archived')?->archivedAt);
		self::assertNotNull($destination['posts']->find('post-deleted')?->deletedAt);
		self::assertNotNull($destination['media']->find('att-1'));
		self::assertSame(MediaProcessingState::Failed, $destination['media']->find('att-1')?->processingState);
		self::assertSame(4, $report->counts()['media'] ?? null);
		self::assertNotNull($destination['media']->find('att-2'));
		self::assertNotNull($destination['media']->find('att-3'));
		self::assertNotNull($destination['media']->find('att-4'));
		self::assertCount(1, $destination['revisions']->forPost('post-1'));
		self::assertNotNull($destination['favourites']->exists('alice', 'post-1') ? $post : null);
		self::assertSame(1, $destination['boosts']->countForPost('post-1'));
		self::assertTrue($destination['bookmarks']->exists('alice', 'post-1'));
		self::assertCount(1, $destination['postPins']->forOwner('alice'));
		self::assertNotNull($destination['blocks']->findByActor('alice', 'https://remote.example/users/bob'));
		self::assertTrue($destination['mutes']->find('alice', 'https://remote.example/users/carol')?->notifications ?? false);
		self::assertSame(['https://remote.example/users/bob'], $destination['accountLists']->memberIds('alice', 'list-1'));
		self::assertSame(['indieweb'], $destination['followedHashtags']->tags('alice'));
		self::assertNotNull($destination['notifications']->find('notif-1'));
		self::assertNotNull($destination['scheduled']->find('schedule-1'));
		self::assertCount(1, $destination['stories']->viewers('story-1'));
		self::assertCount(1, $destination['stories']->reactions('story-1'));
		self::assertCount(1, $destination['stories']->replies('story-1', 10));
		self::assertSame(1, $destination['collections']->countItems('collection-1'));
		self::assertNotNull($destination['filters']->find('filter-1'));
		self::assertNotNull($destination['reports']->find('report-1'));
		self::assertSame(\AlohaSocial\Core\Domain\Moderation\ReportStatus::Resolved, $destination['reports']->find('report-1')?->status);
		self::assertNotNull($destination['moderationActions']->find('action-1')?->reversedAt);
		self::assertNotNull($destination['stories']->find('story-2'));
		self::assertSame(\AlohaSocial\Core\Domain\Moderation\HeldPostStatus::Rejected, $destination['heldPosts']->find('held-1')?->status);
		self::assertNotNull($destination['moderationActions']->find('action-1'));
		self::assertNotNull($destination['heldPosts']->find('held-1'));
		self::assertSame('Alice Example', $destination['profiles']->profile('alice')?->displayName);
		self::assertTrue($destination['recommendations']->preference('alice')?->enabled ?? false);
		self::assertSame(1, $destination['recommendations']->signalCount('alice'));
		self::assertSame('bafy-test-cid', $destination['publications']->findForPost('alice', 'post-1', 'did:plc:alice')?->cid);
		self::assertSame(42, $destination['inbound']->checkpoint('relay')?->lastSequence);

		$sourceIdentity = $source['pds']->identityByDid('did:plc:alice');
		$destinationIdentity = $destination['pds']->identityByDid('did:plc:alice');
		self::assertNotNull($sourceIdentity);
		self::assertNotNull($destinationIdentity);
		self::assertSame($sourceIdentity->head?->toString(), $destinationIdentity->head?->toString());
		self::assertNotNull($destination['pds']->record('did:plc:alice', 'app.bsky.feed.post', '3kxyzabc123'));
		self::assertNotNull($destination['accountMoves']->find('https://remote.example/activities/move-1'));
		self::assertNotNull($destination['inbound']->record('relay', 'at://did:plc:bob/app.bsky.feed.post/3kxyzremote1'));
		self::assertNotNull($destination['inbound']->account('relay', 'did:plc:bob'));
		self::assertSame(1, $destination['queue']->pendingCount());
		self::assertSame(1, $destination['queue']->deadLetterCount());
		self::assertFalse($destination['activityLog']->claim('https://remote.example/activities/1', Time::parse('2026-11-11T12:00:00Z')));
		self::assertNotNull($destination['remotePosts']->findByActivityId('https://remote.example/activities/rp-1'));
		self::assertSame(['att-1'], $destination['remotePosts']->attachmentIdsFor(['https://remote.example/activities/rp-1'])['https://remote.example/activities/rp-1'] ?? null);
		self::assertSame(['https://remote.example/media/x.webp'], $destination['remotePosts']->mediaUrlsFor(['https://remote.example/activities/rp-1'])['https://remote.example/activities/rp-1'] ?? null);
		self::assertSame(RemotePostKind::Boost, $destination['remotePosts']->findByActivityId('https://remote.example/activities/rp-2')?->kind);
		self::assertSame(1, $report->counts()['remote_polls'] ?? null);
		self::assertSame(1, $report->counts()['remote_poll_votes'] ?? null);
		self::assertSame(4, $destination['remotePolls']->find('https://remote.example/questions/q1')?->votersCount);
		self::assertSame([0], $destination['remotePollVotes']->find('https://remote.example/questions/q1', 'alice')?->positions);
	}

	public function testExportWithoutPortsReportsEverythingOmitted(): void
	{
		$exporter = new CutoverExporter('https://social.example', $this->accounts());
		$report = $exporter->export(Time::parse('2026-11-11T15:00:00Z'));

		self::assertSame('pass', (new CutoverValidator())->validateJson($exporter->exportJson(Time::parse('2026-11-11T15:00:00Z')), 'empty.json')->status());
		self::assertContains('posts', $report->omittedSections);
		self::assertContains('stories', $report->omittedSections);
		self::assertSame([], $report->dataset['posts']);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function accounts(): array
	{
		return [[
			'legacy_user_id' => 'alice',
			'local_user_id' => 'alice',
			'actor_url' => 'https://social.example/@alice',
			'key_id' => 'https://social.example/@alice#main-key',
		]];
	}

	/**
	 * @return array{posts: PostRepository, followers: FollowerRepository, following: FollowingRepository, revisions: PostRevisionRepository, media: AttachmentRepository, reactions: ReactionRepository, favourites: FavouriteRepository, boosts: BoostRepository, bookmarks: BookmarkRepository, postPins: PostPinRepository, blocks: BlockRepository, mutes: MuteRepository, accountLists: AccountListRepository, followedHashtags: FollowedHashtagRepository, notifications: NotificationRepository, scheduled: ScheduledPostRepository, stories: StoryRepository, collections: MediaCollectionRepository, filters: FilterRuleRepository, reports: ReportRepository, moderationActions: ModerationActionRepository, heldPosts: HeldPostRepository, profiles: \AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider, recommendations: RecommendationRepository, publications: AtprotoPublicationRepository, pds: PdsRepository, inbound: AtprotoInboundRepository, connection: ?Connection}
	 */
	private function world(bool $pdo): array
	{
		$clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$profiles = new \AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider();
		if (!$pdo) {
			return [
				'posts' => new InMemoryPostRepository(),
				'followers' => new InMemoryFollowerRepository(),
				'following' => new InMemoryFollowingRepository(),
				'revisions' => new InMemoryPostRevisionRepository(),
				'media' => new InMemoryAttachmentRepository(),
				'reactions' => new InMemoryReactionRepository(),
				'favourites' => new InMemoryFavouriteRepository(),
				'boosts' => new InMemoryBoostRepository(),
				'bookmarks' => new InMemoryBookmarkRepository(),
				'postPins' => new InMemoryPostPinRepository(),
				'blocks' => new InMemoryBlockRepository(),
				'mutes' => new InMemoryMuteRepository(),
				'accountLists' => new InMemoryAccountListRepository(),
				'followedHashtags' => new InMemoryFollowedHashtagRepository(),
				'notifications' => new InMemoryNotificationRepository(),
				'scheduled' => new InMemoryScheduledPostRepository(),
				'stories' => new InMemoryStoryRepository(),
				'collections' => new InMemoryMediaCollectionRepository(),
				'filters' => new InMemoryFilterRuleRepository(),
				'reports' => new InMemoryReportRepository(),
				'moderationActions' => new InMemoryModerationActionRepository(),
				'heldPosts' => new InMemoryHeldPostRepository(),
				'profiles' => $profiles,
				'recommendations' => new InMemoryRecommendationRepository(),
				'publications' => new InMemoryAtprotoPublicationRepository(),
				'pds' => new InMemoryPdsRepository(),
				'inbound' => new InMemoryAtprotoInboundRepository(),
				'accountMoves' => new InMemoryAccountMoveRepository(),
				'queue' => new InMemoryJobQueue(new FrozenClock(Time::parse('2026-11-11T10:00:00Z')), new SequenceIdGenerator('job-')),
				'activityLog' => new InMemoryActivityLog(),
				'remotePosts' => new InMemoryRemotePostRepository(),
				'remotePolls' => new InMemoryRemotePollRepository(),
				'remotePollVotes' => new InMemoryRemotePollVoteRepository(),
				'connection' => null,
			];
		}

		$pdoConnection = new PDO('sqlite::memory:');
		$pdoConnection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$connection = new PdoConnection($pdoConnection);
		PdsSchema::create($connection);
		PostSchema::create($connection);
		PollSchema::create($connection);
		FollowerSchema::create($connection);
		FollowingSchema::create($connection);
		ActivityLogSchema::create($connection);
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
		StorySchema::create($connection);
		MediaCollectionSchema::create($connection);
		FilterSchema::create($connection);
		ReportSchema::create($connection);
		ModerationActionSchema::create($connection);
		HeldPostSchema::create($connection);
		RecommendationSchema::create($connection);
		AtprotoPublicationSchema::create($connection);
		\AlohaSocial\Core\Domain\Atproto\AtprotoInboundSchema::create($connection);
		AccountMoveSchema::create($connection);
		RemotePostSchema::create($connection);
		RemotePollSchema::create($connection);
		JobSchema::create($connection);

		return [
			'posts' => new PdoPostRepository($connection),
			'followers' => new PdoFollowerRepository($connection),
			'following' => new PdoFollowingRepository($connection),
			'revisions' => new PdoPostRevisionRepository($connection),
			'media' => new PdoAttachmentRepository($connection),
			'reactions' => new PdoReactionRepository($connection),
			'favourites' => new PdoFavouriteRepository($connection),
			'boosts' => new PdoBoostRepository($connection),
			'bookmarks' => new PdoBookmarkRepository($connection),
			'postPins' => new PdoPostPinRepository($connection),
			'blocks' => new PdoBlockRepository($connection),
			'mutes' => new PdoMuteRepository($connection),
			'accountLists' => new PdoAccountListRepository($connection),
			'followedHashtags' => new PdoFollowedHashtagRepository($connection),
			'notifications' => new PdoNotificationRepository($connection),
			'scheduled' => new PdoScheduledPostRepository($connection),
			'stories' => new PdoStoryRepository($connection),
			'collections' => new PdoMediaCollectionRepository($connection),
			'filters' => new PdoFilterRuleRepository($connection),
			'reports' => new PdoReportRepository($connection),
			'moderationActions' => new PdoModerationActionRepository($connection),
			'heldPosts' => new PdoHeldPostRepository($connection),
			'profiles' => $profiles,
			'recommendations' => new PdoRecommendationRepository($connection),
			'publications' => new PdoAtprotoPublicationRepository($connection),
			'pds' => new PdoPdsRepository($connection),
			'inbound' => new PdoAtprotoInboundRepository($connection),
			'accountMoves' => new PdoAccountMoveRepository($connection),
			'queue' => new PdoJobQueue($connection, new FrozenClock(Time::parse('2026-11-11T10:00:00Z')), new SequenceIdGenerator('job-')),
			'activityLog' => new PdoActivityLog($connection),
			'remotePosts' => new PdoRemotePostRepository($connection),
			'remotePolls' => new PdoRemotePollRepository($connection),
			'remotePollVotes' => new PdoRemotePollVoteRepository($connection),
			'connection' => $connection,
		];
	}

	/**
	 * @param array<string, mixed> $w
	 */
	private function exporter(array $w): CutoverExporter
	{
		return new CutoverExporter(
			'https://social.example',
			$this->accounts(),
			null,
			['relay'],
			$w['posts'],
			$w['followers'],
			$w['following'],
			$w['revisions'],
			$w['media'],
			$w['reactions'],
			$w['favourites'],
			$w['boosts'],
			$w['bookmarks'],
			$w['postPins'],
			$w['blocks'],
			$w['mutes'],
			$w['accountLists'],
			$w['followedHashtags'],
			$w['notifications'],
			$w['scheduled'],
			$w['stories'],
			$w['collections'],
			$w['filters'],
			$w['reports'],
			$w['moderationActions'],
			$w['heldPosts'],
			$w['profiles'],
			$w['recommendations'],
			$w['publications'],
			$w['pds'],
			$w['inbound'],
			$w['accountMoves'],
			$w['activityLog'],
			$w['queue'],
			$w['remotePosts'],
			$w['remotePolls'],
			$w['remotePollVotes'],
		);
	}

	/**
	 * @param array<string, mixed> $w
	 */
	private function importer(array $w): CutoverImporter
	{
		$queue = $w['queue'];

		return new CutoverImporter(
			new CutoverValidator(),
			$w['pds'],
			$w['connection'],
			$w['posts'],
			$w['followers'],
			$w['following'],
			$w['activityLog'],
			$queue,
			$w['revisions'],
			$w['media'],
			$w['reactions'],
			$w['favourites'],
			$w['boosts'],
			$w['bookmarks'],
			$w['postPins'],
			$w['blocks'],
			$w['mutes'],
			$w['accountLists'],
			$w['followedHashtags'],
			$w['notifications'],
			$w['scheduled'],
			$w['stories'],
			$w['collections'],
			$w['filters'],
			$w['accountMoves'],
			$w['reports'],
			$w['moderationActions'],
			$w['heldPosts'],
			$w['profiles'],
			$w['profiles'],
			$w['recommendations'],
			$w['publications'],
			$w['inbound'],
			$w['remotePosts'],
			$w['remotePolls'],
			$w['remotePollVotes'],
		);
	}

	/**
	 * @param array<string, mixed> $w
	 */
	private function seed(array $w): void
	{
		$poll = new Poll([new PollOption('Yes', 3), new PollOption('No', 1)], false, false, Time::parse('2026-11-18T10:00:00Z'), 4, 4);
		$w['posts']->insert(new Post(
			'post-1',
			'alice',
			'Hello from the old instance',
			Visibility::Public,
			Time::parse('2026-11-11T10:00:00Z'),
			attachmentIds: ['att-1'],
			poll: $poll,
			editedAt: Time::parse('2026-11-11T11:00:00Z'),
			revision: 2,
			quotedObjectId: 'https://remote.example/notes/9',
			quoteState: QuoteState::Accepted,
			quoteAuthorizationId: 'auth-1',
		));
		$w['posts']->insert(new Post('post-followers', 'alice', 'Followers only hello', Visibility::Followers, Time::parse('2026-11-11T10:10:00Z')));
		$w['posts']->insert(new Post('post-direct', 'alice', 'A direct hello', Visibility::Direct, Time::parse('2026-11-11T10:20:00Z'), recipientIds: ['bob']));
		$w['posts']->insert(new Post('post-archived', 'alice', 'An archived hello', Visibility::Public, Time::parse('2026-11-11T10:30:00Z'), archivedAt: Time::parse('2026-11-11T10:40:00Z')));
		$w['posts']->insert(new Post('post-deleted', 'alice', 'A deleted hello', Visibility::Public, Time::parse('2026-11-11T10:50:00Z'), deletedAt: Time::parse('2026-11-11T11:00:00Z')));
		$w['revisions']->add(new PostRevision('post-1', 1, 'Hello from the old instance', null, Visibility::Public, ['att-1'], Time::parse('2026-11-11T10:30:00Z'), 'en'));
		$w['media']->insert(new Attachment('att-1', 'alice', 'attachments/att-1.webp', 'media/att-1/thumbnail.webp', 'image/webp', 800, 600, 1024, 'A sunset over the harbour', Time::parse('2026-11-11T10:05:00Z')));
		$w['media']->insert(new Attachment('att-2', 'alice', 'attachments/att-2.webp', 'media/att-2/thumbnail.webp', 'image/webp', 640, 480, 2048, 'Scheduled shot', Time::parse('2026-11-11T10:06:00Z')));
		$w['media']->insert(new Attachment('att-3', 'alice', 'attachments/att-3.webp', 'media/att-3/thumbnail.webp', 'image/webp', 512, 512, 1536, 'Story shot', Time::parse('2026-11-11T10:07:00Z')));
		$w['media']->insert(new Attachment('att-4', 'alice', 'attachments/att-4.webp', 'media/att-4/thumbnail.webp', 'image/webp', 320, 240, 900, null, Time::parse('2026-11-11T10:08:00Z')));
		$w['media']->updateProcessing('att-1', MediaProcessingState::Failed, 'transcode exploded', 2);
		$w['followers']->insert(new Follower('follower-1', 'alice', 'https://remote.example/users/bob', 'https://remote.example/users/bob/inbox', Time::parse('2026-11-11T10:00:00Z')));
		$w['following']->insert(new FollowedActor('follow-1', 'alice', 'https://remote.example/users/bob', 'https://remote.example/users/bob/inbox', Time::parse('2026-11-11T10:00:00Z'), followActivityId: 'https://social.example/api/v1/following/follow-1/follow'));
		$w['favourites']->insert(new Favourite('alice', 'post-1', Time::parse('2026-11-11T12:00:00Z')));
		$w['boosts']->insert(new Boost('https://social.example/api/v1/boosts/boost-1', 'alice', 'post-1', Time::parse('2026-11-11T12:15:00Z')));
		$w['bookmarks']->insert(new Bookmark('alice', 'post-1', Time::parse('2026-11-11T12:20:00Z')));
		$w['postPins']->insert(new PostPin('alice', 'post-1', 1, Time::parse('2026-11-11T12:25:00Z')));
		$w['blocks']->insert(new Block('block-1', 'alice', 'https://remote.example/users/bob', Time::parse('2026-11-11T12:30:00Z')));
		$w['mutes']->save(new Mute('alice', 'https://remote.example/users/carol', true, Time::parse('2026-11-11T12:35:00Z'), Time::parse('2026-12-11T12:35:00Z')));
		$w['reactions']->insert(new Reaction(ReactionDirection::In, 'https://remote.example/users/bob', 'https://social.example/api/v1/posts/post-1', 'post-1', ReactionKind::Like, null, null, 'https://remote.example/activities/like-1', Time::parse('2026-11-11T12:00:00Z')));
		$w['accountLists']->insert(new AccountList('list-1', 'alice', 'Python devs', ListRepliesPolicy::Followed, false, Time::parse('2026-11-11T12:40:00Z'), Time::parse('2026-11-11T12:45:00Z')));
		$w['accountLists']->addMembers('alice', 'list-1', ['https://remote.example/users/bob'], Time::parse('2026-11-11T12:50:00Z'));
		$w['followedHashtags']->follow('alice', 'indieweb', Time::parse('2026-11-11T12:55:00Z'));
		$w['notifications']->insert(new Notification('notif-1', 'alice', 'https://remote.example/users/bob', NotificationType::Mention, 'post-1', Time::parse('2026-11-11T13:00:00Z')));
		$w['scheduled']->insert(new ScheduledPost(
			'schedule-1',
			'alice',
			'post-2',
			'Scheduled hello',
			Visibility::Public,
			Time::parse('2026-11-12T10:00:00Z'),
			Time::parse('2026-11-11T13:05:00Z'),
			attachmentIds: ['att-1', 'att-2'],
			poll: new ScheduledPoll([new PollOption('Yes'), new PollOption('No')], false, false, expiresInSeconds: 86400),
		));
		$w['stories']->insert(new Story('story-1', 'alice', true, 'https://social.example/stories/story-1', 'Harbour at dusk', Time::parse('2026-11-11T13:10:00Z'), Time::parse('2026-11-12T13:10:00Z'), attachmentId: 'att-1'));
		$w['stories']->recordView('story-1', 'https://remote.example/users/bob', Time::parse('2026-11-11T13:20:00Z'));
		$w['stories']->insert(new Story('story-2', 'alice', true, 'https://social.example/stories/story-2', 'An expired tale', Time::parse('2026-11-10T13:10:00Z'), Time::parse('2026-11-11T13:10:00Z'), attachmentId: 'att-3'));
		$w['stories']->saveReaction(new StoryReaction('story-1', 'https://remote.example/users/bob', "\u{2764}\u{FE0F}", Time::parse('2026-11-11T13:21:00Z')));
		$w['stories']->saveReply(new StoryReply('reply-1', 'story-1', 'https://remote.example/users/bob', 'Beautiful light', Time::parse('2026-11-11T13:22:00Z')));
		$w['collections']->insert(new MediaCollection('collection-1', 'alice', 'Harbour shots', 'Sunset series', Visibility::Followers, Time::parse('2026-11-11T13:30:00Z'), Time::parse('2026-11-11T13:31:00Z')));
		$w['collections']->addItem(new MediaCollectionItem('collection-1', 'post-1', 1, Time::parse('2026-11-11T13:32:00Z')));
		$w['filters']->insert(new FilterRule('filter-1', 'alice', 'Spoilers', FilterAction::Hide, [FilterContext::Home, FilterContext::Public], [new FilterKeyword('spoiler', true), new FilterKeyword('ending', false)], Time::parse('2026-11-11T13:40:00Z')));
		$w['reports']->insert(new Report('report-1', 'bob', ReportTargetType::Post, 'post-1', ReportReason::Spam, 'spammy', [], ReportStatus::Resolved, \AlohaSocial\Core\Domain\Moderation\ModerationDecision::SilenceActor, 'alice', 'Silenced for 30 days', Time::parse('2026-11-11T14:00:00Z'), Time::parse('2026-11-11T14:05:00Z')));
		$w['moderationActions']->insert(new ModerationAction('action-1', ModerationActionKind::SilenceActor, 'https://remote.example/users/bob', 'report-1', 'alice', null, Time::parse('2026-11-11T14:05:00Z'), reversedAt: Time::parse('2026-11-12T09:00:00Z'), reversedBy: 'alice', reversalNote: 'Appeal accepted'));
		$w['heldPosts']->insert(new HeldPost('held-1', 'alice', ['content' => 'Hello held world'], 'new account link', HeldPostStatus::Rejected, null, Time::parse('2026-11-11T14:10:00Z'), reviewedBy: 'alice', reviewedAt: Time::parse('2026-11-11T14:12:00Z'), reviewNote: 'Contains a prohibited link'));
		$w['profiles']->save(new LocalActorProfile('alice', 'Alice Example', 'Writes about harbour light.', 'https://social.example/avatars/alice.png', null, [], [new LocalActorProfileField('Website', 'https://alice.example', true)], false, false, Time::parse('2026-11-11T14:15:00Z'), Time::parse('2026-11-01T09:00:00Z')));
		$w['recommendations']->savePreference(new RecommendationPreference('alice', true, true, ['indieweb'], ['en'], Time::parse('2026-11-11T14:20:00Z')));
		$w['recommendations']->saveFeedback(new RecommendationFeedback('alice', 'https://social.example/api/v1/posts/post-1', RecommendationFeedbackKind::Hide, Time::parse('2026-11-11T14:21:00Z')));
		$w['recommendations']->appendSignal(new RecommendationSignal('signal-1', 'alice', RecommendationSignalKind::Like, 'https://social.example/api/v1/posts/post-1', Time::parse('2026-11-11T14:22:00Z')));
		$w['publications']->insert(new AtprotoPublication('alice', 'post-1', '3kxyzabc123', 'at://did:plc:alice/app.bsky.feed.post/3kxyzabc123', Time::parse('2026-11-11T14:30:00Z'), pdsUrl: 'https://pds.example', cid: 'bafy-test-cid'));
		$w['inbound']->saveCheckpoint(new AtprotoSyncCheckpoint('relay', '3abc-cursor', 42, Time::parse('2026-11-11T14:35:00Z'), Time::parse('2026-11-11T14:36:00Z'), null, false, false));
		$w['inbound']->saveAccount(new AtprotoRemoteAccount('relay', 'did:plc:bob', 'bob.example', AtprotoAccountStatus::Active, true, Time::parse('2026-11-11T14:34:00Z')));
		$w['inbound']->saveRecord(new AtprotoRemoteRecord('relay', 'did:plc:bob', 'app.bsky.feed.post', '3kxyzremote1', 'at://did:plc:bob/app.bsky.feed.post/3kxyzremote1', 'bafy-remote-cid', 'rev1', 7, ['text' => 'hi from bob'], false, Time::parse('2026-11-11T14:32:00Z'), Time::parse('2026-11-11T14:33:00Z'), Time::parse('2026-11-11T14:33:00Z')));

		$w['accountMoves']->insert(new AccountMove('https://remote.example/activities/move-1', 'https://remote.example/users/bob', 'https://remote.example/users/bob-new', 'https://remote.example/users/bob-new/inbox', AccountMoveDirection::Inbound, AccountMoveState::Pending, [], ['follower-1'], Time::parse('2026-11-11T13:45:00Z'), Time::parse('2026-11-11T13:46:00Z')));

		$w['queue']->pushImported(new Job('job-1', 'federation.deliver', ['activity' => ['id' => 'https://social.example/api/v1/posts/post-1/activity', 'type' => 'Create'], 'inbox' => 'https://remote.example/users/bob/inbox', 'key_id' => 'https://social.example/@alice#main-key'], Time::parse('2026-11-11T10:00:00Z'), 2));
		$w['queue']->pushImported(new Job('job-2', 'federation.deliver', ['activity' => ['id' => 'https://social.example/api/v1/posts/post-1/activity', 'type' => 'Create'], 'inbox' => 'https://remote.example/users/bob/inbox', 'key_id' => 'https://social.example/@alice#main-key'], Time::parse('2026-11-11T09:00:00Z'), 5), Time::parse('2026-11-11T11:00:00Z'));
		$w['activityLog']->claim('https://remote.example/activities/1', Time::parse('2026-11-11T10:00:00Z'));

		$w['remotePosts']->insert(new RemotePost('https://remote.example/activities/rp-1', 'https://remote.example/notes/rp-1', 'https://remote.example/users/bob', RemotePostKind::Post, 'hi from bob', null, Time::parse('2026-11-11T14:32:00Z'), objectAuthorId: 'https://remote.example/users/bob', objectType: RemoteObjectType::Note, audience: Visibility::Public, hashtags: ['indieweb']));
		$w['remotePosts']->linkAttachments('https://remote.example/activities/rp-1', ['att-1'], ['att-1' => 'A sunset']);
		$w['remotePosts']->setMediaUrls('https://remote.example/activities/rp-1', ['https://remote.example/media/x.webp']);
		$w['remotePosts']->insert(new RemotePost('https://remote.example/activities/rp-2', 'https://social.example/api/v1/posts/post-1', 'https://remote.example/users/carol', RemotePostKind::Boost, '', null, Time::parse('2026-11-11T14:33:00Z'), objectAuthorId: 'alice'));

		$w['remotePolls']->upsert(new RemotePoll(
			objectId: 'https://remote.example/questions/q1',
			actorId: 'https://remote.example/users/bob',
			activityId: 'https://remote.example/activities/q1',
			title: 'Which one?',
			options: [new RemotePollOption('One', 3), new RemotePollOption('Two', 1)],
			multiple: false,
			endsAt: Time::parse('2026-12-01T12:00:00Z'),
			closedAt: null,
			votersCount: 4,
			updatedAt: Time::parse('2026-11-11T14:40:00Z'),
			audience: Visibility::Public,
		));
		$w['remotePollVotes']->insert(new RemotePollVote('https://remote.example/questions/q1', 'alice', [0], Time::parse('2026-11-11T14:41:00Z'), queued: true));

		$this->seedPds($w['pds']);
	}

	private function seedPds(PdsRepository $pds): void
	{
		$did = 'did:plc:alice';
		$signing = new PdsKey('key-1', 'alice', $did, PdsKey::ROLE_SIGNING, 'sealed:key-1', '-----BEGIN PUBLIC KEY-----rest', 'zDnaKey1', true, '2026-11-11T14:40:00Z');
		$rotation = new PdsKey('key-2', 'alice', $did, PdsKey::ROLE_ROTATION, 'sealed:key-2', '-----BEGIN PUBLIC KEY-----rest', 'zDnaKey2', true, '2026-11-11T14:40:00Z');
		$dataCid = Cid::forData('data-blocks');
		$genesisBytes = DagCbor::encode(['did' => $did, 'version' => 3, 'prev' => null, 'rev' => 'rev1', 'data' => $dataCid->toString()]);
		$genesisCid = Cid::forData($genesisBytes);
		$plcBytes = DagCbor::encode(['did' => $did, 'seq' => 1]);
		$operation = new PdsPlcOperation($did, Cid::forData($plcBytes), 1, $plcBytes, '2026-11-11T14:39:00Z');
		$identity = new PdsIdentity('alice', $did, 'alice.example', 'key-1', 'key-2', $genesisCid, 'rev1', 0, '2026-11-11T14:40:00Z', '2026-11-11T14:40:00Z');
		$genesis = new PdsCommit($did, $genesisCid, 0, 'rev1', $dataCid, null, 'key-1', $genesisBytes, '2026-11-11T14:42:00Z');
		$pds->createIdentity($identity, $signing, $rotation, $operation, $genesis, [$dataCid->toString() => 'data-blocks']);

		$blobCid = Cid::forData('blob-bytes');
		$pds->putBlob(new PdsBlob($did, $blobCid->toString(), 'image/png', 42, '2026-11-11T14:43:00Z'));
		$recordBytes = DagCbor::encode(['$type' => 'app.bsky.feed.post', 'text' => 'hi', 'embed' => ['$type' => 'blob', 'ref' => $blobCid]]);
		$recordCid = Cid::forData($recordBytes);
		$data2Cid = Cid::forData('data-blocks-2');
		$commit2Bytes = DagCbor::encode(['did' => $did, 'version' => 3, 'prev' => $genesisCid->toString(), 'rev' => 'rev2', 'data' => $data2Cid->toString()]);
		$commit2Cid = Cid::forData($commit2Bytes);
		$record = new PdsRecord($did, 'app.bsky.feed.post', '3kxyzabc123', $recordCid, $recordBytes, '2026-11-11T14:45:00Z', '2026-11-11T14:45:00Z');
		$event = new PdsEvent(0, $did, $commit2Cid->toString(), 'rev2', 'rev1', [['action' => 'create', 'path' => 'app.bsky.feed.post/3kxyzabc123', 'cid' => $recordCid->toString()]], 'car-bytes', [$blobCid->toString()], '2026-11-11T14:45:00Z');
		$commit2 = new PdsCommit($did, $commit2Cid, 1, 'rev2', $data2Cid, $genesisCid, 'key-1', $commit2Bytes, '2026-11-11T14:45:00Z');
		$updated = $identity->withHead($commit2Cid, 'rev2', 1, '2026-11-11T14:45:00Z');
		$pds->applyCommit(
			$updated,
			$commit2,
			[$recordCid->toString() => $recordBytes, $commit2Cid->toString() => $commit2Bytes],
			[$record],
			[],
			$event,
			[['collection' => 'app.bsky.feed.post', 'rkey' => '3kxyzabc123', 'recordCid' => $recordCid->toString(), 'cids' => [$blobCid->toString()]]],
		);
	}
}
