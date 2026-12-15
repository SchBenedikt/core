<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccountStatus;
use AlohaSocial\Core\Domain\Atproto\AtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublication;
use AlohaSocial\Core\Domain\Atproto\AtprotoRemoteAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoRemoteRecord;
use AlohaSocial\Core\Domain\Atproto\AtprotoSyncCheckpoint;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsBlob;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsCommit;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsEvent;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsIdentity;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsKey;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcOperation;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRecord;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Federation\ActivityLog;
use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePoll;
use AlohaSocial\Core\Domain\Federation\RemotePollOption;
use AlohaSocial\Core\Domain\Federation\RemotePollRepository;
use AlohaSocial\Core\Domain\Federation\RemotePollVote;
use AlohaSocial\Core\Domain\Federation\RemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteReplyPolicy;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileField;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileWriter;
use AlohaSocial\Core\Domain\Moderation\HeldPost;
use AlohaSocial\Core\Domain\Moderation\HeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\HeldPostStatus;
use AlohaSocial\Core\Domain\Moderation\ModerationAction;
use AlohaSocial\Core\Domain\Moderation\ModerationActionKind;
use AlohaSocial\Core\Domain\Moderation\ModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationDecision;
use AlohaSocial\Core\Domain\Moderation\Report;
use AlohaSocial\Core\Domain\Moderation\ReportReason;
use AlohaSocial\Core\Domain\Moderation\ReportRepository;
use AlohaSocial\Core\Domain\Moderation\ReportStatus;
use AlohaSocial\Core\Domain\Moderation\ReportTargetType;
use AlohaSocial\Core\Domain\Federation\AccountMove;
use AlohaSocial\Core\Domain\Federation\AccountMoveDirection;
use AlohaSocial\Core\Domain\Federation\AccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\AccountMoveState;
use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\Mute;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Interaction\Reaction;
use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaProcessingState;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Domain\Post\Bookmark;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\Favourite;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterKeyword;
use AlohaSocial\Core\Domain\Filter\FilterRule;
use AlohaSocial\Core\Domain\Filter\FilterRuleRepository;
use AlohaSocial\Core\Domain\Collection\MediaCollection;
use AlohaSocial\Core\Domain\Collection\MediaCollectionItem;
use AlohaSocial\Core\Domain\Collection\MediaCollectionRepository;
use AlohaSocial\Core\Domain\Story\Story;
use AlohaSocial\Core\Domain\Story\StoryReaction;
use AlohaSocial\Core\Domain\Story\StoryReply;
use AlohaSocial\Core\Domain\Story\StoryRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationFeedback;
use AlohaSocial\Core\Domain\Recommendation\RecommendationFeedbackKind;
use AlohaSocial\Core\Domain\Recommendation\RecommendationPreference;
use AlohaSocial\Core\Domain\Recommendation\RecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSignal;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSignalKind;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPoll;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPost;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostState;
use AlohaSocial\Core\Domain\Post\Poll;
use AlohaSocial\Core\Domain\Post\PollOption;
use AlohaSocial\Core\Domain\Notification\Notification;
use AlohaSocial\Core\Domain\Notification\NotificationPolicyAction;
use AlohaSocial\Core\Domain\Notification\NotificationRecordStatus;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Notification\NotificationSenderCategory;
use AlohaSocial\Core\Domain\Notification\NotificationType;
use AlohaSocial\Core\Domain\Timeline\AccountList;
use AlohaSocial\Core\Domain\Timeline\AccountListRepository;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagRepository;
use AlohaSocial\Core\Domain\Timeline\ListRepliesPolicy;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostPin;
use AlohaSocial\Core\Domain\Post\PostPinRepository;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\PostRevision;
use AlohaSocial\Core\Domain\Post\PostRevisionRepository;
use AlohaSocial\Core\Domain\Post\QuoteState;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\ImportableJobQueue;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Protocol\Atproto\Repository\DagCbor;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use JsonException;
use Throwable;

use function array_diff;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function base64_decode;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function array_filter;
use function json_decode;
use function json_encode;
use function sort;
use function strtolower;
use function trim;
use function usort;

use const JSON_THROW_ON_ERROR;

/**
 * Imports a validated neutral cutover export into core repositories.
 *
 * The importer is deliberately a thin, restartable funnel around the
 * validator: validation runs first and a failing export writes
 * nothing. Writes themselves are per-record repository operations
 * over the PdsRepository port, guarded by existence checks so a
 * re-run after a crash skips what is already identical instead of
 * duplicating it. When the host provides a transaction runner the
 * whole import runs inside it, so a destination conflict rolls
 * every write of the run back; without one, records imported before
 * the conflict stay and a re-run converges once the export is fixed.
 *
 * PLC operations and blobs are single-record writes. Identities
 * import through the repository's atomic `createIdentity` when the
 * export carries the complete genesis (both keys, the genesis
 * commit, the repository blocks) and post-genesis commits replay
 * in sequence order through `applyCommit` — puts/deletes derived
 * from each commit's exported firehose event, record bytes from
 * the exported blocks, blob references re-derived from the
 * replayed records — advancing the head to the exported one.
 * Anything the export does not carry whole (a genesis, a commit
 * event, a record block) stops that DID's import at a consistent
 * boundary and is reported deferred, never silently skipped:
 * every section present in the export is either imported or named
 * in the report. Account-deletion events replay last, tearing
 * the identity down through the repository port after its
 * commits, blobs and references landed. The social v1 sections
 * (posts, followers, following, activity log, queue) import
 * through their own ports when the host provides them; without a
 * port (or, for the queue, without an importable queue or a full
 * job payload on the row) they are reported deferred. The v2
 * sections (revisions, media, reactions, quotes, favourites)
 * follow the same rule; quotes fold into the post import (the
 * domain stores the quote on the post), and rows the export
 * describes too thinly to construct domain objects (a revision
 * without a live post to borrow visibility from is still
 * importable with defaults, but a media row with no owner,
 * dimensions or creation time anywhere) stay deferred per row.
 * Accounts
 * are host-owned (ADR 0006) and never written by the core
 * importer.
 */
final class CutoverImporter
{
	/** Sections this slice can write when their prerequisites are present. */
	private const IMPORTED_SECTIONS = [
		'atproto_pds_identities',
		'atproto_pds_keys',
		'atproto_pds_commits',
		'atproto_pds_blocks',
		'atproto_pds_records',
		'atproto_pds_events',
		'atproto_pds_blob_refs',
		'atproto_pds_sequences',
		'atproto_pds_plc_operations',
		'atproto_pds_blobs',
		'posts',
		'followers',
		'following',
		'queue',
		'activity_log',
		'revisions',
		'media',
		'reactions',
		'quotes',
		'favourites',
		'boosts',
		'bookmarks',
		'polls',
		'post_pins',
		'blocks',
		'mutes',
		'account_lists',
		'account_list_members',
		'followed_hashtags',
		'notifications',
		'scheduled_posts',
		'stories',
		'story_views',
		'story_reactions',
		'story_replies',
		'media_collections',
		'media_collection_items',
		'keyword_filters',
		'account_moves',
		'reports',
		'moderation_actions',
		'held_posts',
		'profile_metadata',
		'media_processing',
		'recommendation_preferences',
		'recommendation_feedback',
		'recommendation_signals',
		'atproto_publications',
		'atproto_sync_checkpoints',
		'atproto_remote_records',
		'atproto_remote_accounts',
		'remote_posts',
		'remote_polls',
		'remote_poll_votes',
	];

	public function __construct(
		private readonly CutoverValidator $validator,
		private readonly PdsRepository $pds,
		private readonly ?TransactionRunner $transactions = null,
		private readonly ?PostRepository $posts = null,
		private readonly ?FollowerRepository $followers = null,
		private readonly ?FollowingRepository $following = null,
		private readonly ?ActivityLog $activityLog = null,
		private readonly ?JobQueue $queue = null,
		private readonly ?PostRevisionRepository $revisions = null,
		private readonly ?AttachmentRepository $media = null,
		private readonly ?ReactionRepository $reactions = null,
		private readonly ?FavouriteRepository $favourites = null,
		private readonly ?BoostRepository $boosts = null,
		private readonly ?BookmarkRepository $bookmarks = null,
		private readonly ?PostPinRepository $postPins = null,
		private readonly ?BlockRepository $blocks = null,
		private readonly ?MuteRepository $mutes = null,
		private readonly ?AccountListRepository $accountLists = null,
		private readonly ?FollowedHashtagRepository $followedHashtags = null,
		private readonly ?NotificationRepository $notifications = null,
		private readonly ?ScheduledPostRepository $scheduledPosts = null,
		private readonly ?StoryRepository $stories = null,
		private readonly ?MediaCollectionRepository $mediaCollections = null,
		private readonly ?FilterRuleRepository $filterRules = null,
		private readonly ?AccountMoveRepository $accountMoves = null,
		private readonly ?ReportRepository $reports = null,
		private readonly ?ModerationActionRepository $moderationActions = null,
		private readonly ?HeldPostRepository $heldPosts = null,
		private readonly ?LocalActorProfileProvider $profileProvider = null,
		private readonly ?LocalActorProfileWriter $profileWriter = null,
		private readonly ?RecommendationRepository $recommendations = null,
		private readonly ?AtprotoPublicationRepository $atprotoPublications = null,
		private readonly ?AtprotoInboundRepository $atprotoInbound = null,
		private readonly ?RemotePostRepository $remotePosts = null,
		private readonly ?RemotePollRepository $remotePolls = null,
		private readonly ?RemotePollVoteRepository $remotePollVotes = null,
	) {
	}

	/**
	 * @throws InvalidMigrationDatasetException when the export is not even
	 *                                          structurally readable (validator schema errors)
	 * @throws JsonException on malformed JSON (via the validator)
	 */
	public function importJson(string $json, string $source = '<memory>'): CutoverImportReport
	{
		$validation = $this->validator->validateJson($json, $source);
		if (!$validation->passed()) {
			return CutoverImportReport::rejected($validation);
		}

		$dataset = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($dataset)) {
			return CutoverImportReport::rejected($validation);
		}

		$work = fn (): CutoverImportReport => $this->importDataset($dataset, $validation);
		if ($this->transactions === null) {
			return $work();
		}

		try {
			return $this->transactions->transaction($work);
		} catch (CutoverImportConflictException $exception) {
			return new CutoverImportReport(
				$validation,
				[],
				[],
				$exception->conflicts,
				$this->deferredSections($dataset),
				true,
			);
		}
	}

	/**
	 * @param array<string, mixed> $dataset a decoded export the validator has passed
	 */
	private function importDataset(array $dataset, MigrationReport $validation): CutoverImportReport
	{
		$sections = [
			'atproto_pds_identities',
			'atproto_pds_keys',
			'atproto_pds_commits',
			'atproto_pds_blocks',
			'atproto_pds_records',
			'atproto_pds_events',
			'atproto_pds_blob_refs',
			'atproto_pds_sequences',
			'atproto_pds_plc_operations',
			'atproto_pds_blobs',
			'posts',
			'followers',
			'following',
			'queue',
			'activity_log',
			'revisions',
			'media',
			'reactions',
			'quotes',
			'favourites',
			'boosts',
			'bookmarks',
			'polls',
			'post_pins',
			'blocks',
			'mutes',
			'account_lists',
			'account_list_members',
			'followed_hashtags',
			'notifications',
			'scheduled_posts',
			'stories',
			'story_views',
			'story_reactions',
			'story_replies',
			'media_collections',
			'media_collection_items',
			'keyword_filters',
			'account_moves',
			'reports',
			'moderation_actions',
			'held_posts',
			'profile_metadata',
			'media_processing',
			'recommendation_preferences',
			'recommendation_feedback',
			'recommendation_signals',
			'atproto_publications',
			'atproto_sync_checkpoints',
			'atproto_remote_records',
			'atproto_remote_accounts',
			'remote_posts',
			'remote_polls',
			'remote_poll_votes',
		];
		$imported = array_fill_keys($sections, 0);
		$skipped = array_fill_keys($sections, 0);
		$conflicts = [];

		// Identities first: `createIdentity` initializes the repository
		// (in-memory implementations reset per-DID state), so PLC
		// operations imported afterwards must not be wiped by it.
		$identityDeferred = $this->importIdentities($dataset, $imported, $skipped, $conflicts);
		$replay = $this->replayCommits($dataset, $imported, $skipped, $conflicts);
		$replayDeferred = $replay['deferred'];
		$blobReferencesDeferred = $this->reconcileBlobReferences($dataset, $imported, $skipped, $conflicts, $replay['byDid']);

		$operations = [];
		foreach ($this->rows($dataset, 'atproto_pds_plc_operations') as $row) {
			$operations[] = $row;
		}
		usort(
			$operations,
			static fn (array $a, array $b): int => [$a['did'], $a['seq']] <=> [$b['did'], $b['seq']],
		);
		foreach ($operations as $row) {
			$did = (string) $row['did'];
			$cid = (string) $row['cid'];
			$seq = (int) $row['seq'];
			$existing = $this->pds->plcOperationByCid($did, $cid);
			if ($existing !== null) {
				if ($existing->seq === $seq) {
					$skipped['atproto_pds_plc_operations']++;

					continue;
				}
				$conflicts[] = 'PLC operation ' . $did . ' ' . $cid
					. ' already exists with seq ' . $existing->seq . ' (export seq ' . $seq . ').';

				continue;
			}
			$bytes = base64_decode((string) $row['operation_cbor'], true);
			if ($bytes === false || $bytes === '') {
				$conflicts[] = 'PLC operation ' . $did . ' ' . $cid . ' has no decodable bytes.';

				continue;
			}
			$this->pds->putPlcOperation(new PdsPlcOperation(
				$did,
				Cid::fromString($cid),
				$seq,
				$bytes,
				(string) $row['created_at'],
			));
			$imported['atproto_pds_plc_operations']++;
		}

		foreach ($this->rows($dataset, 'atproto_pds_blobs') as $row) {
			$did = (string) $row['did'];
			$cid = (string) $row['cid'];
			$existing = $this->pds->blob($did, $cid);
			if ($existing !== null) {
				if ($existing->mimeType === (string) $row['mime_type'] && $existing->size === (int) $row['size']) {
					$skipped['atproto_pds_blobs']++;

					continue;
				}
				$conflicts[] = 'Blob ' . $did . ' ' . $cid . ' already exists with different metadata.';

				continue;
			}
			$this->pds->putBlob(new PdsBlob(
				$did,
				$cid,
				(string) $row['mime_type'],
				(int) $row['size'],
				(string) $row['created_at'],
			));
			$imported['atproto_pds_blobs']++;
		}

		// Deletions replay after every other write for the DID (commits,
		// references, PLC operations, blobs), so the teardown removes
		// the final state; sequences restore last of all.
		$deletionDeferred = $this->replayDeletions($dataset, $imported, $skipped, $replay['byDid']);
		$this->importSequences($dataset, $imported, $skipped);

		$postImport = $this->importPosts($dataset, $imported, $skipped, $conflicts);
		$postsDeferred = $postImport['posts'];
		$quotesDeferred = $postImport['quotes'];
		$pollsDeferred = $postImport['polls'];
		$followersDeferred = $this->importFollowers($dataset, $imported, $skipped, $conflicts);
		$followingDeferred = $this->importFollowing($dataset, $imported, $skipped, $conflicts);
		$activityLogDeferred = $this->importActivityLog($dataset, $imported, $skipped);
		$queueDeferred = $this->importQueue($dataset, $imported, $skipped);
		$revisionsDeferred = $this->importRevisions($dataset, $imported, $skipped, $conflicts);
		$mediaDeferred = $this->importMedia($dataset, $imported, $skipped, $conflicts);
		$mediaProcessingDeferred = $this->importMediaProcessing($dataset, $imported, $skipped, $conflicts);
		$recommendationPreferencesDeferred = $this->importRecommendationPreferences($dataset, $imported, $skipped, $conflicts);
		$recommendationFeedbackDeferred = $this->importRecommendationFeedback($dataset, $imported, $skipped, $conflicts);
		$recommendationSignalsDeferred = $this->importRecommendationSignals($dataset, $imported, $skipped, $conflicts);
		$atprotoPublicationsDeferred = $this->importAtprotoPublications($dataset, $imported, $skipped, $conflicts);
		$syncCheckpointsDeferred = $this->importAtprotoSyncCheckpoints($dataset, $imported, $skipped, $conflicts);
		$remoteRecordsDeferred = $this->importAtprotoRemoteRecords($dataset, $imported, $skipped, $conflicts);
		$remoteAccountsDeferred = $this->importAtprotoRemoteAccounts($dataset, $imported, $skipped, $conflicts);
		$remotePostsDeferred = $this->importRemotePosts($dataset, $imported, $skipped, $conflicts);
		$remotePollsDeferred = $this->importRemotePolls($dataset, $imported, $skipped, $conflicts);
		$remotePollVotesDeferred = $this->importRemotePollVotes($dataset, $imported, $skipped, $conflicts);
		$reactionsDeferred = $this->importReactions($dataset, $imported, $skipped);
		$favouritesDeferred = $this->importFavourites($dataset, $imported, $skipped);
		$boostsDeferred = $this->importBoosts($dataset, $imported, $skipped, $conflicts);
		$bookmarksDeferred = $this->importBookmarks($dataset, $imported, $skipped, $conflicts);
		$postPinsDeferred = $this->importPostPins($dataset, $imported, $skipped, $conflicts);
		$blocksDeferred = $this->importBlocks($dataset, $imported, $skipped, $conflicts);
		$mutesDeferred = $this->importMutes($dataset, $imported, $skipped, $conflicts);
		$listsDeferred = $this->importAccountLists($dataset, $imported, $skipped, $conflicts);
		$listMembersDeferred = $this->importListMembers($dataset, $imported, $skipped);
		$followedHashtagsDeferred = $this->importFollowedHashtags($dataset, $imported, $skipped, $conflicts);
		$notificationsDeferred = $this->importNotifications($dataset, $imported, $skipped, $conflicts);
		$scheduledDeferred = $this->importScheduledPosts($dataset, $imported, $skipped, $conflicts);
		$storiesDeferred = $this->importStories($dataset, $imported, $skipped, $conflicts);
		$storyViewsDeferred = $this->importStoryViews($dataset, $imported, $skipped, $conflicts);
		$storyReactionsDeferred = $this->importStoryReactions($dataset, $imported, $skipped, $conflicts);
		$storyRepliesDeferred = $this->importStoryReplies($dataset, $imported, $skipped, $conflicts);
		$mediaCollectionsDeferred = $this->importMediaCollections($dataset, $imported, $skipped, $conflicts);
		$mediaCollectionItemsDeferred = $this->importMediaCollectionItems($dataset, $imported, $skipped, $conflicts);
		$keywordFiltersDeferred = $this->importKeywordFilters($dataset, $imported, $skipped, $conflicts);
		$accountMovesDeferred = $this->importAccountMoves($dataset, $imported, $skipped, $conflicts);
		$reportsDeferred = $this->importReports($dataset, $imported, $skipped, $conflicts);
		$moderationActionsDeferred = $this->importModerationActions($dataset, $imported, $skipped, $conflicts);
		$heldPostsDeferred = $this->importHeldPosts($dataset, $imported, $skipped, $conflicts);
		$profileMetadataDeferred = $this->importProfileMetadata($dataset, $imported, $skipped, $conflicts);

		$extraDeferred = [];
		if ($identityDeferred) {
			foreach (['atproto_pds_identities', 'atproto_pds_keys', 'atproto_pds_commits', 'atproto_pds_blocks'] as $section) {
				if (array_key_exists($section, $dataset)) {
					$extraDeferred[] = $section;
				}
			}
		}
		if ($replayDeferred) {
			foreach (['atproto_pds_commits', 'atproto_pds_records', 'atproto_pds_events', 'atproto_pds_blocks'] as $section) {
				if (array_key_exists($section, $dataset) && !in_array($section, $extraDeferred, true)) {
					$extraDeferred[] = $section;
				}
			}
		}
		if ($blobReferencesDeferred && array_key_exists('atproto_pds_blob_refs', $dataset)) {
			$extraDeferred[] = 'atproto_pds_blob_refs';
		}
		if ($deletionDeferred && array_key_exists('atproto_pds_events', $dataset) && !in_array('atproto_pds_events', $extraDeferred, true)) {
			$extraDeferred[] = 'atproto_pds_events';
		}
		if ($postsDeferred && array_key_exists('posts', $dataset)) {
			$extraDeferred[] = 'posts';
		}
		if ($followersDeferred && array_key_exists('followers', $dataset)) {
			$extraDeferred[] = 'followers';
		}
		if ($followingDeferred && array_key_exists('following', $dataset)) {
			$extraDeferred[] = 'following';
		}
		if ($activityLogDeferred && array_key_exists('activity_log', $dataset)) {
			$extraDeferred[] = 'activity_log';
		}
		if ($queueDeferred && array_key_exists('queue', $dataset)) {
			$extraDeferred[] = 'queue';
		}
		if ($quotesDeferred && array_key_exists('quotes', $dataset)) {
			$extraDeferred[] = 'quotes';
		}
		if ($revisionsDeferred && array_key_exists('revisions', $dataset)) {
			$extraDeferred[] = 'revisions';
		}
		if ($mediaDeferred && array_key_exists('media', $dataset)) {
			$extraDeferred[] = 'media';
		}
		if ($mediaProcessingDeferred && array_key_exists('media_processing', $dataset)) {
			$extraDeferred[] = 'media_processing';
		}
		if ($recommendationPreferencesDeferred && array_key_exists('recommendation_preferences', $dataset)) {
			$extraDeferred[] = 'recommendation_preferences';
		}
		if ($recommendationFeedbackDeferred && array_key_exists('recommendation_feedback', $dataset)) {
			$extraDeferred[] = 'recommendation_feedback';
		}
		if ($recommendationSignalsDeferred && array_key_exists('recommendation_signals', $dataset)) {
			$extraDeferred[] = 'recommendation_signals';
		}
		if ($atprotoPublicationsDeferred && array_key_exists('atproto_publications', $dataset)) {
			$extraDeferred[] = 'atproto_publications';
		}
		if ($syncCheckpointsDeferred && array_key_exists('atproto_sync_checkpoints', $dataset)) {
			$extraDeferred[] = 'atproto_sync_checkpoints';
		}
		if ($remoteRecordsDeferred && array_key_exists('atproto_remote_records', $dataset)) {
			$extraDeferred[] = 'atproto_remote_records';
		}
		if ($remoteAccountsDeferred && array_key_exists('atproto_remote_accounts', $dataset)) {
			$extraDeferred[] = 'atproto_remote_accounts';
		}
		if ($remotePostsDeferred && array_key_exists('remote_posts', $dataset)) {
			$extraDeferred[] = 'remote_posts';
		}
		if ($remotePollsDeferred && array_key_exists('remote_polls', $dataset)) {
			$extraDeferred[] = 'remote_polls';
		}
		if ($remotePollVotesDeferred && array_key_exists('remote_poll_votes', $dataset)) {
			$extraDeferred[] = 'remote_poll_votes';
		}
		if ($reactionsDeferred && array_key_exists('reactions', $dataset)) {
			$extraDeferred[] = 'reactions';
		}
		if ($favouritesDeferred && array_key_exists('favourites', $dataset)) {
			$extraDeferred[] = 'favourites';
		}
		if ($boostsDeferred && array_key_exists('boosts', $dataset)) {
			$extraDeferred[] = 'boosts';
		}
		if ($bookmarksDeferred && array_key_exists('bookmarks', $dataset)) {
			$extraDeferred[] = 'bookmarks';
		}
		if ($pollsDeferred && array_key_exists('polls', $dataset)) {
			$extraDeferred[] = 'polls';
		}
		if ($postPinsDeferred && array_key_exists('post_pins', $dataset)) {
			$extraDeferred[] = 'post_pins';
		}
		if ($blocksDeferred && array_key_exists('blocks', $dataset)) {
			$extraDeferred[] = 'blocks';
		}
		if ($mutesDeferred && array_key_exists('mutes', $dataset)) {
			$extraDeferred[] = 'mutes';
		}
		if ($listsDeferred && array_key_exists('account_lists', $dataset)) {
			$extraDeferred[] = 'account_lists';
		}
		if ($listMembersDeferred && array_key_exists('account_list_members', $dataset)) {
			$extraDeferred[] = 'account_list_members';
		}
		if ($followedHashtagsDeferred && array_key_exists('followed_hashtags', $dataset)) {
			$extraDeferred[] = 'followed_hashtags';
		}
		if ($notificationsDeferred && array_key_exists('notifications', $dataset)) {
			$extraDeferred[] = 'notifications';
		}
		if ($scheduledDeferred && array_key_exists('scheduled_posts', $dataset)) {
			$extraDeferred[] = 'scheduled_posts';
		}
		if ($storiesDeferred && array_key_exists('stories', $dataset)) {
			$extraDeferred[] = 'stories';
		}
		if ($storyViewsDeferred && array_key_exists('story_views', $dataset)) {
			$extraDeferred[] = 'story_views';
		}
		if ($storyReactionsDeferred && array_key_exists('story_reactions', $dataset)) {
			$extraDeferred[] = 'story_reactions';
		}
		if ($storyRepliesDeferred && array_key_exists('story_replies', $dataset)) {
			$extraDeferred[] = 'story_replies';
		}
		if ($mediaCollectionsDeferred && array_key_exists('media_collections', $dataset)) {
			$extraDeferred[] = 'media_collections';
		}
		if ($mediaCollectionItemsDeferred && array_key_exists('media_collection_items', $dataset)) {
			$extraDeferred[] = 'media_collection_items';
		}
		if ($keywordFiltersDeferred && array_key_exists('keyword_filters', $dataset)) {
			$extraDeferred[] = 'keyword_filters';
		}
		if ($accountMovesDeferred && array_key_exists('account_moves', $dataset)) {
			$extraDeferred[] = 'account_moves';
		}
		if ($reportsDeferred && array_key_exists('reports', $dataset)) {
			$extraDeferred[] = 'reports';
		}
		if ($moderationActionsDeferred && array_key_exists('moderation_actions', $dataset)) {
			$extraDeferred[] = 'moderation_actions';
		}
		if ($heldPostsDeferred && array_key_exists('held_posts', $dataset)) {
			$extraDeferred[] = 'held_posts';
		}
		if ($profileMetadataDeferred && array_key_exists('profile_metadata', $dataset)) {
			$extraDeferred[] = 'profile_metadata';
		}

		$report = new CutoverImportReport(
			$validation,
			$imported,
			$skipped,
			$conflicts,
			$this->deferredSections($dataset, $extraDeferred),
		);

		if ($conflicts !== [] && $this->transactions !== null) {
			throw new CutoverImportConflictException($conflicts);
		}

		return $report;
	}

	/**
	 * @param array<string, mixed> $dataset
	 * @return list<array<string, mixed>>
	 */
	private function rows(array $dataset, string $field): array
	{
		$rows = $dataset[$field] ?? [];

		return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
	}

	/**
	 * Recreate identities whose complete genesis the export carries:
	 * both keys, the genesis commit the identity head points at, and
	 * the repository blocks. Anything less stays deferred (reported
	 * by the caller) instead of creating a half-usable identity.
	 * Identical existing identities are skipped; a DID that already
	 * exists with different state is a conflict.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 * @return bool true when identity-related sections remain deferred
	 */
	private function importIdentities(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$identityRows = $this->rows($dataset, 'atproto_pds_identities');
		$keyRows = $this->rows($dataset, 'atproto_pds_keys');
		$commitRows = $this->rows($dataset, 'atproto_pds_commits');
		$blockRows = $this->rows($dataset, 'atproto_pds_blocks');

		if ($identityRows === []) {
			return $keyRows !== [] || $commitRows !== [] || $blockRows !== [];
		}

		$keysById = [];
		foreach ($keyRows as $keyRow) {
			$keysById[(string) ($keyRow['id'] ?? '')] = $keyRow;
		}

		$commitsByDid = [];
		foreach ($commitRows as $commitRow) {
			$commitsByDid[(string) ($commitRow['did'] ?? '')][] = $commitRow;
		}
		foreach ($commitsByDid as &$commitsForDid) {
			usort(
				$commitsForDid,
				static fn (array $a, array $b): int => ((int) ($a['seq'] ?? 0)) <=> ((int) ($b['seq'] ?? 0)),
			);
		}
		unset($commitsForDid);

		$blocksByDid = [];
		foreach ($blockRows as $blockRow) {
			$bytes = base64_decode((string) ($blockRow['block_cbor'] ?? ''), true);
			if ($bytes !== false && $bytes !== '') {
				$blocksByDid[(string) ($blockRow['did'] ?? '')][(string) ($blockRow['cid'] ?? '')] = $bytes;
			}
		}

		$deferred = false;
		foreach ($identityRows as $row) {
			$did = (string) $row['did'];
			$signingRow = $keysById[(string) $row['signing_key_id']] ?? null;
			$rotationRow = $keysById[(string) $row['rotation_key_id']] ?? null;
			$genesis = null;
			foreach ($commitsByDid[$did] ?? [] as $commitRow) {
				$prevCid = $commitRow['prev_cid'];
				if ($prevCid === null || $prevCid === '') {
					$genesis = $commitRow;

					break;
				}
			}
			$blocks = $blocksByDid[$did] ?? [];
			$headCid = isset($row['head_cid']) && is_string($row['head_cid']) && $row['head_cid'] !== ''
				? $row['head_cid']
				: null;

			$existing = $this->pds->identityByDid($did);
			if ($existing !== null) {
				$matches = $existing->localUserId === (string) $row['local_user_id']
					&& $existing->handle === (string) $row['handle']
					&& $existing->signingKeyId === (string) $row['signing_key_id']
					&& $existing->rotationKeyId === (string) $row['rotation_key_id']
					&& $existing->head?->toString() === $headCid
					&& $existing->headRev === (($row['head_rev'] ?? null) === null ? null : (string) $row['head_rev'])
					&& $existing->seq === (int) $row['seq'];
				if ($matches) {
					$skipped['atproto_pds_identities']++;
					$skipped['atproto_pds_keys'] += ($signingRow !== null ? 1 : 0) + ($rotationRow !== null ? 1 : 0);
					$skipped['atproto_pds_commits'] += $genesis !== null ? 1 : 0;
					$skipped['atproto_pds_blocks'] += count($blocks);

					continue;
				}
				$conflicts[] = 'Identity ' . $did . ' already exists with different state.';

				continue;
			}

			$commitBytes = $genesis !== null
				? base64_decode((string) ($genesis['commit_cbor'] ?? ''), true)
				: false;
			if (
				$signingRow === null || $rotationRow === null
				|| (string) ($signingRow['did'] ?? '') !== $did
				|| (string) ($rotationRow['did'] ?? '') !== $did
				|| ($signingRow['role'] ?? null) !== PdsKey::ROLE_SIGNING
				|| ($rotationRow['role'] ?? null) !== PdsKey::ROLE_ROTATION
				|| $genesis === null
				|| $blocks === []
				|| $commitBytes === false || $commitBytes === ''
			) {
				$deferred = true;

				continue;
			}

			// The identity is created at its genesis head; the commit
			// replay below advances it to the exported head.
			$this->pds->createIdentity(
				new PdsIdentity(
					(string) $row['local_user_id'],
					$did,
					(string) $row['handle'],
					(string) $row['signing_key_id'],
					(string) $row['rotation_key_id'],
					Cid::fromString((string) $genesis['cid']),
					(string) $genesis['rev'],
					(int) $genesis['seq'],
					(string) $row['created_at'],
					(string) $genesis['created_at'],
				),
				$this->keyFromRow($signingRow),
				$this->keyFromRow($rotationRow),
				null,
				new PdsCommit(
					$did,
					Cid::fromString((string) $genesis['cid']),
					(int) $genesis['seq'],
					(string) $genesis['rev'],
					Cid::fromString((string) $genesis['data_cid']),
					null,
					(string) $genesis['signing_key_id'],
					$commitBytes,
					(string) $genesis['created_at'],
				),
				$blocks,
			);
			$imported['atproto_pds_identities']++;
			$imported['atproto_pds_keys'] += 2;
			$imported['atproto_pds_commits']++;

			$imported['atproto_pds_blocks'] += count($blocks);
		}

		return $deferred;
	}

	/**
	 * Replay post-genesis commits in sequence order through the
	 * repository's atomic `applyCommit`, deriving puts/deletes from
	 * the exported firehose event for each commit and record bytes
	 * from the exported blocks (falling back to the final record
	 * snapshot when its CID still matches). Blob references are
	 * re-derived from the replayed record bytes exactly as the
	 * native service derives them. A commit whose event or record
	 * bytes are not in the export stops the replay for that DID:
	 * the remainder stays deferred instead of skipping ahead in a
	 * chain that must link. Already-applied commits are skipped, so
	 * re-runs converge. Account-deletion events are not replayed.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 * @return array{deferred: bool, byDid: array<string, bool>} overall deferred flag and per-DID deferred flags (the blob-reference reconciliation only runs for DIDs whose replay completed)
	 */
	private function replayCommits(array $dataset, array &$imported, array &$skipped, array &$conflicts): array
	{
		$commitRows = $this->rows($dataset, 'atproto_pds_commits');
		$eventRows = $this->rows($dataset, 'atproto_pds_events');
		$recordRows = $this->rows($dataset, 'atproto_pds_records');
		if ($commitRows === []) {
			return ['deferred' => $eventRows !== [] || $recordRows !== [], 'byDid' => []];
		}

		$deferred = false;

		$blocksByDid = [];
		foreach ($this->rows($dataset, 'atproto_pds_blocks') as $blockRow) {
			$bytes = base64_decode((string) ($blockRow['block_cbor'] ?? ''), true);
			if ($bytes !== false && $bytes !== '') {
				$blocksByDid[(string) ($blockRow['did'] ?? '')][(string) ($blockRow['cid'] ?? '')] = $bytes;
			}
		}

		$eventsByCommit = [];
		foreach ($eventRows as $eventRow) {
			$commitCid = (string) ($eventRow['commit_cid'] ?? '');
			if ($commitCid !== '') {
				$eventsByCommit[$commitCid] = $eventRow;
			}
		}

		$finalRecords = [];
		foreach ($recordRows as $recordRow) {
			$key = (string) ($recordRow['did'] ?? '') . "\0" . (string) ($recordRow['collection'] ?? '') . "\0" . (string) ($recordRow['rkey'] ?? '');
			$finalRecords[$key] = $recordRow;
		}

		$identityHeadsByDid = [];
		foreach ($this->rows($dataset, 'atproto_pds_identities') as $identityRow) {
			if (isset($identityRow['head_cid']) && is_string($identityRow['head_cid'])) {
				$identityHeadsByDid[(string) ($identityRow['did'] ?? '')] = $identityRow['head_cid'];
			}
		}

		$commitsByDid = [];
		foreach ($commitRows as $commitRow) {
			$commitsByDid[(string) ($commitRow['did'] ?? '')][] = $commitRow;
		}
		foreach ($commitsByDid as &$commitsForDid) {
			usort(
				$commitsForDid,
				static fn (array $a, array $b): int => ((int) ($a['seq'] ?? 0)) <=> ((int) ($b['seq'] ?? 0)),
			);
		}
		unset($commitsForDid);

		$deferredByDid = [];
		foreach ($commitsByDid as $did => $commitsForDid) {
			$deferredByDid[$did] = false;
			$identity = $this->pds->identityByDid($did);
			if ($identity === null) {
				$deferred = true;
				$deferredByDid[$did] = true;

				continue;
			}
			$existingCids = [];
			foreach ($this->pds->commits($did) as $storedCommit) {
				$existingCids[$storedCommit->cid->toString()] = true;
			}
			$expectedPrev = $identity->head?->toString();

			foreach ($commitsForDid as $commitRow) {
				$cid = (string) $commitRow['cid'];
				$prevCid = $commitRow['prev_cid'];
				if ($prevCid === null || $prevCid === '') {
					// Genesis: counted by the identity step.
					continue;
				}
				$prevCidString = (string) $prevCid;
				$eventRow = $eventsByCommit[$cid] ?? null;
				if (isset($existingCids[$cid])) {
					$skipped['atproto_pds_commits']++;
					if ($eventRow !== null) {
						$skipped['atproto_pds_events']++;
					}
					if ($eventRow !== null && is_array($eventRow['ops'] ?? null)) {
						foreach ($eventRow['ops'] as $op) {
							if (is_array($op) && (($op['action'] ?? null) === 'create' || ($op['action'] ?? null) === 'update')) {
								$skipped['atproto_pds_records']++;
							}
					}
					}
					$expectedPrev = $cid;

					continue;
				}
				if ($prevCidString !== $expectedPrev) {
					$conflicts[] = 'Commit chain for ' . $did . ' diverges at commit ' . $cid
						.' (export prev ' . $prevCidString . ', repository head ' . ($expectedPrev ?? '(none)') . ').';
					$deferred = true;
				$deferredByDid[$did] = true;

					break;
			}
			if ($eventRow === null) {
				$deferred = true;
				$deferredByDid[$did] = true;

				break;
			}
			$replay = $this->replayableCommit($did, $commitRow, $eventRow, $blocksByDid[$did] ?? [], $finalRecords);
			if ($replay === null) {
				$deferred = true;
				$deferredByDid[$did] = true;

				break;
			}
			[$puts, $deletes, $event, $commitObject, $blocks] = $replay;
			$updated = $identity->withHead(Cid::fromString($cid), (string) $commitRow['rev'], (int) $commitRow['seq'], (string) $commitRow['created_at']);
			$this->pds->applyCommit($updated, $commitObject, $blocks, $puts, $deletes, $event, $this->blobReferencesOfPuts($puts));
			$imported['atproto_pds_commits']++;
			$imported['atproto_pds_events']++;
			$imported['atproto_pds_records'] += count($puts);
			$identity = $this->pds->identityByDid($did) ?? $updated;
			$expectedPrev = $cid;
			$existingCids[$cid] = true;
		}
			$exportedHead = $identityHeadsByDid[$did] ?? null;
			if ($exportedHead !== null && $exportedHead !== '' && $exportedHead !== $expectedPrev) {
				// The exported head is a later commit the replay did not
				// reach (missing from the export, or stopped early).
				$deferred = true;
				$deferredByDid[$did] = true;
			}
		}

		return ['deferred' => $deferred, 'byDid' => $deferredByDid];
	}

	/**
	 * Build the applyCommit arguments for one commit from its exported
	 * event, or null when the export does not carry everything the
	 * replay needs (record bytes, decodable commit bytes).
	 *
	 * @param array<string, mixed> $commitRow
	 * @param array<string, mixed> $eventRow
	 * @param array<string, string> $blocksByDid CID => block bytes for this DID
	 * @param array<string, array<string, mixed>> $finalRecords
	 * @return ?array{list<PdsRecord>, list<array{0: string, 1: string}>, PdsEvent, PdsCommit, array<string, string>}
	 */
	private function replayableCommit(string $did, array $commitRow, array $eventRow, array $blocksByDid, array $finalRecords): ?array
	{
		$commitBytes = base64_decode((string) ($commitRow['commit_cbor'] ?? ''), true);
		if ($commitBytes === false || $commitBytes === '') {
			return null;
		}
		$ops = $eventRow['ops'] ?? null;
		if (!is_array($ops)) {
			return null;
		}

		$puts = [];
		$deletes = [];
		$eventOps = [];
		foreach ($ops as $op) {
			if (!is_array($op)) {
				return null;
			}
			$action = (string) ($op['action'] ?? '');
			$path = (string) ($op['path'] ?? '');
			$parts = explode('/', $path);
			if (count($parts) !== 2) {
				return null;
			}
			[$collection, $rkey] = $parts;
			$eventOp = ['action' => $action, 'path' => $path];
			if (isset($op['cid']) && is_string($op['cid'])) {
				$eventOp['cid'] = $op['cid'];
			}
			$eventOps[] = $eventOp;
			if ($action === 'delete') {
				$deletes[] = [$collection, $rkey];

				continue;
			}
			if ($action !== 'create' && $action !== 'update') {
				return null;
			}
			$recordCid = isset($op['cid']) && is_string($op['cid']) ? $op['cid'] : '';
			$createdAt = (string) ($commitRow['created_at'] ?? '');
			$updatedAt = $createdAt;
			$bytes = $blocksByDid[$recordCid] ?? null;
			$finalRow = $finalRecords[$did . "\0" . $collection . "\0" . $rkey] ?? null;
			if ($finalRow !== null && (string) ($finalRow['cid'] ?? '') === $recordCid) {
				$bytes ??= base64_decode((string) ($finalRow['record_cbor'] ?? ''), true) ?: null;
				$createdAt = (string) ($finalRow['created_at'] ?? $createdAt);
				$updatedAt = (string) ($finalRow['updated_at'] ?? $updatedAt);
			}
			if ($bytes === null || $bytes === '' || $recordCid === '') {
				return null;
			}
			$puts[] = new PdsRecord($did, $collection, $rkey, Cid::fromString($recordCid), $bytes, $createdAt, $updatedAt);
		}

		$blocks = [];
		foreach ($puts as $put) {
			$blocks[$put->cid->toString()] = $put->cbor;
		}
		$dataCid = (string) ($commitRow['data_cid'] ?? '');
		if (isset($blocksByDid[$dataCid])) {
			$blocks[$dataCid] = $blocksByDid[$dataCid];
		}
		$blocks[(string) ($commitRow['cid'] ?? '')] = $commitBytes;

		$eventBlocks = base64_decode((string) ($eventRow['blocks'] ?? ''), true);
		$blobs = [];
		if (is_array($eventRow['blobs'] ?? null)) {
			foreach ($eventRow['blobs'] as $blobCid) {
				if (is_string($blobCid)) {
					$blobs[] = $blobCid;
				}
			}
		}
		$event = new PdsEvent(
			0,
			$did,
			(string) ($commitRow['cid'] ?? ''),
			(string) ($commitRow['rev'] ?? ''),
			(string) ($eventRow['since_rev'] ?? ''),
			$eventOps,
			$eventBlocks === false ? '' : $eventBlocks,
			$blobs,
			(string) ($eventRow['created_at'] ?? ''),
		);

		$commit = new PdsCommit(
			$did,
			Cid::fromString((string) ($commitRow['cid'] ?? '')),
			(int) ($commitRow['seq'] ?? 0),
			(string) ($commitRow['rev'] ?? ''),
			Cid::fromString($dataCid),
			isset($commitRow['prev_cid']) && is_string($commitRow['prev_cid']) && $commitRow['prev_cid'] !== '' ? Cid::fromString($commitRow['prev_cid']) : null,
			(string) ($commitRow['signing_key_id'] ?? ''),
			$commitBytes,
			(string) ($commitRow['created_at'] ?? ''),
		);

		return [$puts, $deletes, $event, $commit, $blocks];
	}

	/**
	 * @param list<PdsRecord> $puts
	 * @return list<array{collection: string, rkey: string, recordCid: string, cids: list<string>}>
	 */
	private function blobReferencesOfPuts(array $puts): array
	{
		$references = [];
		foreach ($puts as $put) {
			try {
				$value = DagCbor::decode($put->cbor);
			} catch (Throwable) {
				continue;
			}
			if (!is_array($value)) {
				continue;
			}
			$cids = $this->blobCidsOf($value);
			if ($cids !== []) {
				$references[] = [
					'collection' => $put->collection,
					'rkey' => $put->rkey,
					'recordCid' => $put->cid->toString(),
					'cids' => $cids,
				];
			}
		}

		return $references;
	}

	/**
	 * @param array<mixed> $value
	 * @return list<string>
	 */
	private function blobCidsOf(array $value): array
	{
		if (($value['$type'] ?? null) === 'blob' && ($value['ref'] ?? null) instanceof Cid) {
			return [$value['ref']->toString()];
		}
		$cids = [];
		foreach ($value as $child) {
			if (is_array($child)) {
				foreach ($this->blobCidsOf($child) as $cid) {
					$cids[$cid] = true;
				}
			}
		}

		return array_keys($cids);
	}

	/**
	 * Final blob-reference reconciliation against the exported
	 * `atproto_pds_blob_refs`: for every DID whose replay completed
	 * and whose head reached the exported head, each exported
	 * reference is indexed through the repository's guarded
	 * backfill write (a no-op when the record is not at the exported
	 * CID — reported as a conflict here, since the replay claims to
	 * be complete). DIDs are marked backfill-ready only when their
	 * references reconciled without conflicts, so the service-side
	 * lazy backfill never rescans a fully imported repository.
	 * Incomplete DIDs stay deferred.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 * @param array<string, bool> $replayDeferredByDid
	 * @return bool true when any reference remains deferred
	 */
	private function reconcileBlobReferences(array $dataset, array &$imported, array &$skipped, array &$conflicts, array $replayDeferredByDid): bool
	{
		$refRows = $this->rows($dataset, 'atproto_pds_blob_refs');
		if ($refRows === []) {
			return false;
		}

		$headsByDid = [];
		foreach ($this->rows($dataset, 'atproto_pds_identities') as $identityRow) {
			if (isset($identityRow['head_cid']) && is_string($identityRow['head_cid'])) {
				$headsByDid[(string) ($identityRow['did'] ?? '')] = $identityRow['head_cid'];
			}
		}

		$refsByDid = [];
		foreach ($refRows as $refRow) {
			$refsByDid[(string) ($refRow['did'] ?? '')][] = $refRow;
		}

		$deferred = false;
		foreach ($refsByDid as $did => $refsForDid) {
			if ($replayDeferredByDid[$did] ?? false) {
				$deferred = true;

				continue;
			}
			$identity = $this->pds->identityByDid($did);
			if ($identity === null) {
				$deferred = true;

				continue;
			}
			$exportedHead = $headsByDid[$did] ?? null;
			if ($exportedHead !== null && $exportedHead !== '' && $identity->head?->toString() !== $exportedHead) {
				$deferred = true;

				continue;
			}

			// Representative reference per CID before this run, for the
			// imported/skipped accounting (the write itself is idempotent).
			$present = [];
			$cursor = null;
			while (true) {
				$page = $this->pds->blobReferencePage($did, 500, $cursor);
				if ($page === []) {
					break;
				}
				foreach ($page as $reference) {
					$present[$reference->cid] = $reference->recordUri;
					$cursor = $reference->cid;
				}
				if (count($page) < 500) {
					break;
				}
			}

			$conflictsBefore = count($conflicts);
			foreach ($refsForDid as $refRow) {
				$cid = (string) $refRow['cid'];
				$collection = (string) $refRow['collection'];
				$rkey = (string) $refRow['rkey'];
				$recordCid = (string) $refRow['record_cid'];
				$record = $this->pds->record($did, $collection, $rkey);
				if ($record === null || $record->cid->toString() !== $recordCid) {
					$conflicts[] = 'Blob reference ' . $did . ' ' . $cid . ' for ' . $collection . '/' . $rkey
						.' points at a record that is not at the exported CID in the destination.';

					continue;
				}
				$already = ($present[$cid] ?? null) === ('at://' . $did . '/' . $collection . '/' . $rkey);
				$this->pds->putBlobReferencesIfCurrent($did, $collection, $rkey, $recordCid, [$cid]);
				if ($already) {
					$skipped['atproto_pds_blob_refs']++;
				} else {
					$imported['atproto_pds_blob_refs']++;
					$present[$cid] = 'at://' . $did . '/' . $collection . '/' . $rkey;
				}
			}
			if (count($conflicts) === $conflictsBefore) {
				$this->pds->markBlobReferenceIndexReady($did);
			}
		}

		return $deferred;
	}

	/**
	 * Restore the exported named sequence values monotonically: a
	 * destination counter already past the exported value keeps its
	 * own (it has moved on since the export), a lower one is raised.
	 * Runs after the commit replay, whose renumbered events must not
	 * be overtaken by the exported firehose counter.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 */
	private function importSequences(array $dataset, array &$imported, array &$skipped): void
	{
		foreach ($this->rows($dataset, 'atproto_pds_sequences') as $row) {
			$name = (string) ($row['name'] ?? '');
			$value = (int) ($row['value'] ?? 0);
			if ($name === '') {
				continue;
			}
			if ($value > $this->pds->sequenceValue($name)) {
				$this->pds->raiseSequenceTo($name, $value);
				$imported['atproto_pds_sequences']++;
			} else {
				$skipped['atproto_pds_sequences']++;
			}
		}
	}

	/**
	 * Replay account-deletion events (rev '') last, after the DID's
	 * commits, references, PLC operations and blobs have landed:
	 * the teardown removes that final state and appends the
	 * deletion event to the firehose. A DID whose replay is
	 * incomplete, or that the export carries as an identity but
	 * the repository does not hold, stays deferred — deleting a
	 * never-imported identity would silently drop the difference.
	 * A DID the repository already no longer holds (re-import)
	 * counts as skipped.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param array<string, bool> $replayDeferredByDid
	 * @return bool true when any deletion remains deferred
	 */
	private function replayDeletions(array $dataset, array &$imported, array &$skipped, array $replayDeferredByDid): bool
	{
		$deletionsByDid = [];
		foreach ($this->rows($dataset, 'atproto_pds_events') as $eventRow) {
			if ((string) ($eventRow['rev'] ?? '') === '' && (string) ($eventRow['did'] ?? '') !== '') {
				$deletionsByDid[(string) $eventRow['did']][] = $eventRow;
			}
		}
		if ($deletionsByDid === []) {
			return false;
		}

		$exportedIdentityDids = [];
		foreach ($this->rows($dataset, 'atproto_pds_identities') as $identityRow) {
			$exportedIdentityDids[(string) ($identityRow['did'] ?? '')] = true;
		}

		$deferred = false;
		foreach ($deletionsByDid as $did => $deletionRows) {
			usort(
				$deletionRows,
				static fn (array $a, array $b): int => ((int) ($a['seq'] ?? 0)) <=> ((int) ($b['seq'] ?? 0)),
			);
			foreach ($deletionRows as $eventRow) {
				if ($replayDeferredByDid[$did] ?? false) {
					$deferred = true;

					continue;
				}
				if ($this->pds->identityByDid($did) !== null) {
					$this->pds->deleteIdentity($did, PdsEvent::accountDeleted(0, $did, (string) ($eventRow['created_at'] ?? '')));
					$imported['atproto_pds_events']++;
				} elseif (array_key_exists($did, $exportedIdentityDids)) {
					$deferred = true;
				} else {
					$skipped['atproto_pds_events']++;
				}
			}
		}

		return $deferred;
	}

	/**
	 * Import the v1 posts section through the post port. The export
	 * carries the post fields the domain stores; ActivityPub ids
	 * (note_url/create_id/delete_id) are derived by the protocol
	 * layer from the instance URL and are not stored. Attachment
	 * ids, revision and edited_at ride along when present (v2+).
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 * @return array{posts: bool, quotes: bool, polls: bool} deferred flags per section
	 */
	private function importPosts(array $dataset, array &$imported, array &$skipped, array &$conflicts): array
	{
		$rows = $this->rows($dataset, 'posts');
		$quoteRows = $this->rows($dataset, 'quotes');
		$pollRows = $this->rows($dataset, 'polls');
		if ($this->posts === null) {
			return ['posts' => $rows !== [], 'quotes' => $quoteRows !== [], 'polls' => $pollRows !== []];
		}

		$quotesByPost = [];
		foreach ($quoteRows as $quoteRow) {
			$quotesByPost[(string) ($quoteRow['post_id'] ?? '')] = $quoteRow;
		}

		$pollsByPost = [];
		foreach ($pollRows as $pollRow) {
			$pollsByPost[(string) ($pollRow['post_id'] ?? '')] = $pollRow;
		}

		$deferred = false;
		$pollsDeferred = false;
		$quotedPostIds = [];
		$polledPostIds = [];
		foreach ($rows as $row) {
			$visibility = Visibility::tryFrom((string) ($row['visibility'] ?? ''));
			if ($visibility === null) {
				$deferred = true;

				continue;
			}
			$attachmentIds = [];
			if (is_array($row['attachment_ids'] ?? null)) {
				foreach ($row['attachment_ids'] as $attachmentId) {
					if (is_string($attachmentId)) {
						$attachmentIds[] = $attachmentId;
					}
				}
			}
			// Quotes live on the post row in the domain, so they fold
			// into the post construction (one quote per post, as the
			// validator enforces). An explicit state wins; otherwise
			// an authorization means Accepted, its absence Pending.
			$quoteRow = $quotesByPost[(string) $row['id']] ?? null;
			$authorization = $quoteRow !== null && isset($quoteRow['authorization']) && is_string($quoteRow['authorization'])
				? $quoteRow['authorization']
				: null;
			$quoteState = null;
			if ($quoteRow !== null) {
				$quotedPostIds[(string) $row['id']] = true;
				$rawState = $quoteRow['state'] ?? null;
				$quoteState = is_string($rawState) ? QuoteState::tryFrom($rawState) : null;
				$quoteState ??= $authorization !== null ? QuoteState::Accepted : QuoteState::Pending;
				if ($quoteState !== QuoteState::Accepted) {
					// The domain only carries an authorization id on an
					// accepted quote; keep the state, drop the id.
					$authorization = null;
				}
			}
			// Polls fold into the post like quotes. The export carries
			// aggregate counts only (option votes and totals), so the
			// per-voter vote rows themselves are not reconstructable
			// and stay behind on the source instance.
			$poll = null;
			$pollRow = $pollsByPost[(string) $row['id']] ?? null;
			if ($pollRow !== null) {
				$polledPostIds[(string) $row['id']] = true;
				try {
					$options = [];
					if (is_array($pollRow['options'] ?? null)) {
						foreach ($pollRow['options'] as $optionRow) {
							if (is_array($optionRow)) {
								$options[] = new PollOption((string) ($optionRow['title'] ?? ''), (int) ($optionRow['votes_count'] ?? 0));
							}
						}
					}
					$poll = new Poll(
						$options,
						(bool) ($pollRow['multiple'] ?? false),
						(bool) ($pollRow['hide_totals'] ?? false),
						Time::parse((string) $pollRow['expires_at']),
						(int) ($pollRow['votes_count'] ?? 0),
						(int) ($pollRow['voters_count'] ?? 0),
					);
				} catch (Throwable) {
					$pollsDeferred = true;
					$poll = null;
				}
			}
			$post = new Post(
				(string) $row['id'],
				(string) $row['author_id'],
				(string) $row['content'],
				$visibility,
				Time::parse((string) $row['published_at']),
				contentWarning: isset($row['content_warning']) && is_string($row['content_warning']) ? $row['content_warning'] : null,
				deletedAt: isset($row['deleted_at']) && is_string($row['deleted_at']) ? Time::parse($row['deleted_at']) : null,
				attachmentIds: $attachmentIds,
				editedAt: isset($row['edited_at']) && is_string($row['edited_at']) ? Time::parse($row['edited_at']) : null,
				revision: (int) ($row['revision'] ?? 1),
				recipientIds: $this->stringList($row['recipient_ids'] ?? null),
				poll: $poll,
				archivedAt: isset($row['archived_at']) && is_string($row['archived_at']) ? Time::parse($row['archived_at']) : null,
				quotedObjectId: $quoteRow !== null ? (string) $quoteRow['quoted_url'] : null,
				quoteState: $quoteState,
				quoteAuthorizationId: $authorization,
			);
			$existing = $this->posts->find($post->id);
			if ($existing === null) {
				$this->posts->insert($post);
				$imported['posts']++;
				if ($quoteRow !== null) {
					$imported['quotes']++;
				}
				if ($poll !== null) {
					$imported['polls']++;
				}
			} elseif ($this->samePost($existing, $post)) {
				$skipped['posts']++;
				if ($quoteRow !== null) {
					$skipped['quotes']++;
				}
				if ($poll !== null) {
					$skipped['polls']++;
				}
			} else {
				$conflicts[] = 'Post ' . $post->id . ' already exists with different content.';
			}
		}

		$quotesDeferred = false;
		foreach ($quotesByPost as $quotedPostId => $quoteRow) {
			if (!isset($quotedPostIds[$quotedPostId])) {
				$quotesDeferred = true;

				break;
			}
		}
		foreach ($pollsByPost as $polledPostId => $pollRow) {
			if (!isset($polledPostIds[$polledPostId])) {
				$pollsDeferred = true;

				break;
			}
		}

		return ['posts' => $deferred, 'quotes' => $quotesDeferred, 'polls' => $pollsDeferred];
	}

	private function samePost(Post $a, Post $b): bool
	{
		return $a->authorId === $b->authorId
			&& $a->content === $b->content
			&& $a->contentWarning === $b->contentWarning
			&& $a->visibility === $b->visibility
			&& Time::format($a->publishedAt) === Time::format($b->publishedAt)
			&& $this->sameNullableTime($a->deletedAt, $b->deletedAt)
			&& $this->sameNullableTime($a->editedAt, $b->editedAt)
			&& $a->revision === $b->revision
			&& $a->attachmentIds === $b->attachmentIds
			&& $a->quotedObjectId === $b->quotedObjectId
			&& $a->quoteState === $b->quoteState
			&& $a->quoteAuthorizationId === $b->quoteAuthorizationId
			&& $a->recipientIds === $b->recipientIds
			&& $this->sameNullableTime($a->archivedAt, $b->archivedAt)
			&& $this->samePoll($a->poll, $b->poll);
	}

	private function samePoll(?Poll $a, ?Poll $b): bool
	{
		if ($a === null || $b === null) {
			return $a === $b;
		}
		if (
			$a->multiple !== $b->multiple
			|| $a->hideTotals !== $b->hideTotals
			|| $a->votesCount !== $b->votesCount
			|| $a->votersCount !== $b->votersCount
			|| Time::format($a->expiresAt) !== Time::format($b->expiresAt)
			|| count($a->options) !== count($b->options)
		) {
			return false;
		}
		foreach ($a->options as $index => $option) {
			$other = $b->options[$index];
			if ($option->title !== $other->title || $option->votesCount !== $other->votesCount) {
				return false;
			}
		}

		return true;
	}

	private function sameNullableTime(?DateTimeImmutable $a, ?DateTimeImmutable $b): bool
	{
		if ($a === null || $b === null) {
			return $a === $b;
		}

		return Time::format($a) === Time::format($b);
	}

	/**
	 * Import inbound followers (remote actors following local users).
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importFollowers(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'followers');
		if ($this->followers === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$follower = new Follower(
				(string) $row['id'],
				(string) $row['local_user_id'],
				(string) $row['actor_id'],
				(string) $row['inbox_url'],
				Time::parse((string) $row['followed_at']),
			);
			$existing = $this->followers->findByActor($follower->localUserId, $follower->actorId)
				?? $this->followers->find($follower->id);
			if ($existing === null) {
				$this->followers->insert($follower);
				$imported['followers']++;
			} elseif (
				$existing->id === $follower->id
				&& $existing->inboxUrl === $follower->inboxUrl
				&& Time::format($existing->followedAt) === Time::format($follower->followedAt)
			) {
				$skipped['followers']++;
			} else {
				$conflicts[] = 'Follower ' . $follower->localUserId . ' <- ' . $follower->actorId . ' already exists with different state.';
			}
		}

		return false;
	}

	/**
	 * Import outbound following edges (local users following actors).
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importFollowing(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'following');
		if ($this->following === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$actor = new FollowedActor(
				(string) $row['id'],
				(string) $row['local_user_id'],
				(string) $row['actor_id'],
				(string) $row['inbox_url'],
				Time::parse((string) $row['followed_at']),
				followActivityId: isset($row['follow_id']) && is_string($row['follow_id']) ? $row['follow_id'] : null,
			);
			$existing = $this->following->find($actor->localUserId, $actor->actorId)
				?? $this->following->findById($actor->id);
			if ($existing === null) {
				$this->following->insert($actor);
				$imported['following']++;
			} elseif (
				$existing->id === $actor->id
				&& $existing->inboxUrl === $actor->inboxUrl
				&& $existing->followActivityId === $actor->followActivityId
				&& Time::format($existing->followedAt) === Time::format($actor->followedAt)
			) {
				$skipped['following']++;
			} else {
				$conflicts[] = 'Following ' . $actor->localUserId . ' -> ' . $actor->actorId . ' already exists with different state.';
			}
		}

		return false;
	}

	/**
	 * Import the inbound activity replay log by claiming each exported
	 * activity id. The export carries no payload digest, so a claim
	 * that is already taken counts as skipped: identical and
	 * conflicting reuse cannot be told apart from the export alone.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 */
	private function importActivityLog(array $dataset, array &$imported, array &$skipped): bool
	{
		$rows = $this->rows($dataset, 'activity_log');
		if ($this->activityLog === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			if ($this->activityLog->claim((string) $row['activity_id'], Time::parse((string) $row['seen_at']))) {
				$imported['activity_log']++;
			} else {
				$skipped['activity_log']++;
			}
		}

		return false;
	}

	/**
	 * Restore queued jobs exactly as exported, through the importable
	 * queue capability. Rows without a full payload (the flattened
	 * v1 fields cannot reconstruct a runnable job) stay deferred, as
	 * does the whole section on queues without the capability.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 */
	private function importQueue(array $dataset, array &$imported, array &$skipped): bool
	{
		$rows = $this->rows($dataset, 'queue');
		if ($rows === []) {
			return false;
		}
		if (!$this->queue instanceof ImportableJobQueue) {
			return true;
		}

		$deferred = false;
		foreach ($rows as $row) {
			$rawPayload = $row['payload'] ?? null;
			if (!is_array($rawPayload)) {
				$deferred = true;

				continue;
			}
			$payload = [];
			foreach ($rawPayload as $key => $value) {
				if (is_string($key)) {
					$payload[$key] = $value;
				}
			}
			$job = new Job(
				(string) $row['id'],
				(string) $row['type'],
				$payload,
				Time::parse((string) $row['available_at']),
				(int) ($row['attempts'] ?? 0),
			);
			$deadAt = isset($row['dead_at']) && is_string($row['dead_at']) ? Time::parse($row['dead_at']) : null;
			if ($this->queue->pushImported($job, $deadAt)) {
				$imported['queue']++;
			} else {
				$skipped['queue']++;
			}
		}

		return $deferred;
	}

	/**
	 * Import stored post revisions. The v2 export rows carry no
	 * visibility/attachments/language; v22 rows may. Without them
	 * the live post's values are borrowed (the best available
	 * approximation, documented rather than invented silently).
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importRevisions(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'revisions');
		if ($this->revisions === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$postId = (string) $row['post_id'];
			$livePost = $this->posts?->find($postId);
			$visibility = isset($row['visibility']) && is_string($row['visibility'])
				? Visibility::tryFrom($row['visibility'])
				: $livePost?->visibility;
			$attachmentIds = [];
			if ($livePost !== null) {
				$attachmentIds = $livePost->attachmentIds;
			}
			if (is_array($row['attachment_ids'] ?? null)) {
				$attachmentIds = [];
				foreach ($row['attachment_ids'] as $attachmentId) {
					if (is_string($attachmentId)) {
						$attachmentIds[] = $attachmentId;
					}
				}
			}
			$language = isset($row['language']) && is_string($row['language']) ? $row['language'] : $livePost?->language;
			try {
				$revision = new PostRevision(
					$postId,
					(int) $row['revision'],
					(string) $row['content'],
					isset($row['content_warning']) && is_string($row['content_warning']) ? $row['content_warning'] : null,
					$visibility ?? Visibility::Public,
					$attachmentIds,
					Time::parse((string) $row['edited_at']),
					$language,
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = null;
			foreach ($this->revisions->forPost($postId) as $stored) {
				if ($stored->revision === $revision->revision) {
					$existing = $stored;

					break;
				}
			}
			if ($existing === null) {
				$this->revisions->add($revision);
				$imported['revisions']++;
			} elseif (
				$existing->content === $revision->content
				&& $existing->contentWarning === $revision->contentWarning
				&& $existing->visibility === $revision->visibility
				&& $existing->attachmentIds === $revision->attachmentIds
				&& $existing->language === $revision->language
				&& Time::format($existing->editedAt) === Time::format($revision->editedAt)
			) {
				$skipped['revisions']++;
			} else {
				$conflicts[] = 'Post revision ' . $postId . '#' . $revision->revision . ' already exists with different content.';
			}
		}

		return $deferred;
	}

	/**
	 * Import attachment metadata rows. The bytes themselves are
	 * copied by the host (the core importer only writes rows);
	 * the export checksum stays a validator concern. Fields the
	 * v2 format lacks (owner, thumbnail, dimensions, created_at)
	 * derive from the imported post and the media-service key
	 * convention when v22 rows do not carry them; rows that still
	 * cannot form a domain Attachment stay deferred per row.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importMedia(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'media');
		if ($this->media === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$mimeType = (string) $row['mime_type'];
			$kind = MediaKind::fromMimeType($mimeType);
			if ($kind === null) {
				$deferred = true;

				continue;
			}
			$postIdValue = $row['post_id'] ?? null;
			$post = is_string($postIdValue) && $postIdValue !== '' ? $this->posts?->find($postIdValue) : null;
			$ownerId = isset($row['owner_id']) && is_string($row['owner_id']) && $row['owner_id'] !== ''
				? $row['owner_id']
				: $post?->authorId;
			$width = isset($row['width']) && is_int($row['width']) ? $row['width'] : null;
			$height = isset($row['height']) && is_int($row['height']) ? $row['height'] : null;
			$thumbnailKey = isset($row['thumbnail_key']) && is_string($row['thumbnail_key'])
				? $row['thumbnail_key']
				: ($kind->needsThumbnail() ? 'media/' . (string) $row['attachment_id'] . '/thumbnail.' . (Attachment::EXTENSIONS[$mimeType] ?? 'bin') : '');
			$createdAt = isset($row['created_at']) && is_string($row['created_at'])
				? Time::parse($row['created_at'])
				: $post?->publishedAt;
			if ($ownerId === null || $createdAt === null || ($kind->needsThumbnail() && ($width === null || $height === null))) {
				$deferred = true;

				continue;
			}
			try {
				$attachment = new Attachment(
					(string) $row['attachment_id'],
					$ownerId,
					(string) $row['storage_key'],
					$thumbnailKey,
					$mimeType,
					$width ?? 0,
					$height ?? 0,
					(int) $row['byte_size'],
					isset($row['alt_text']) && is_string($row['alt_text']) ? $row['alt_text'] : null,
					$createdAt,
					sourceUrl: isset($row['source_url']) && is_string($row['source_url']) ? $row['source_url'] : null,
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->media->find($attachment->id);
			if ($existing === null) {
				$this->media->insert($attachment);
				$imported['media']++;
			} elseif (
				$existing->ownerId === $attachment->ownerId
				&& $existing->storageKey === $attachment->storageKey
				&& $existing->thumbnailKey === $attachment->thumbnailKey
				&& $existing->mimeType === $attachment->mimeType
				&& $existing->width === $attachment->width
				&& $existing->height === $attachment->height
				&& $existing->byteSize === $attachment->byteSize
				&& $existing->altText === $attachment->altText
				&& $existing->sourceUrl === $attachment->sourceUrl
				&& Time::format($existing->createdAt) === Time::format($attachment->createdAt)
			) {
				$skipped['media']++;
			} else {
				$conflicts[] = 'Attachment ' . $attachment->id . ' already exists with different metadata.';
			}
		}

		return $deferred;
	}

	/**
	 * Import inbound reactions. The local post id derives from the
	 * object URL tail (the canonical post URL convention) when
	 * the post port can resolve it; unresolvable rows stay
	 * deferred. Reaction identity is the domain key, so a stored
	 * row under a different activity id still counts as skipped.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 */
	private function importReactions(array $dataset, array &$imported, array &$skipped): bool
	{
		$rows = $this->rows($dataset, 'reactions');
		if ($this->reactions === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$kind = ($row['kind'] ?? null) === 'emoji' ? ReactionKind::Emoji : ReactionKind::Like;
			$objectId = (string) $row['object_id'];
			$localPostId = $this->localPostIdFromObjectUrl($objectId);
			if ($localPostId === null) {
				$deferred = true;

				continue;
			}
			$emoji = $kind === ReactionKind::Emoji && isset($row['emoji']) && is_string($row['emoji']) ? $row['emoji'] : null;
			try {
				$reaction = new Reaction(
					ReactionDirection::In,
					(string) $row['actor_id'],
					$objectId,
					$localPostId,
					$kind,
					$emoji,
					null,
					(string) $row['activity_id'],
					Time::parse((string) $row['created_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->reactions->find(ReactionDirection::In, $reaction->subjectId, $reaction->objectId, $kind, $emoji);
			if ($existing === null) {
				$this->reactions->insert($reaction);
				$imported['reactions']++;
			} else {
				$skipped['reactions']++;
			}
		}

		return $deferred;
	}

	/**
	 * The local post id for a canonical post object URL: its last
	 * path segment, resolved through the post port. Null when the
	 * port is absent or the post is unknown.
	 */
	private function localPostIdFromObjectUrl(string $objectId): ?string
	{
		if ($this->posts === null) {
			return null;
		}
		$path = parse_url($objectId, PHP_URL_PATH);
		if (!is_string($path) || $path === '') {
			return null;
		}
		$segment = basename($path);
		if ($segment === '' || $segment === '.' || $segment === '/') {
			return null;
		}

		return $this->posts->find($segment) !== null ? $segment : null;
	}

	/**
	 * Import local favourites (v22 section). The (user, post) pair
	 * is the identity; the repository has no read side for the
	 * timestamp, so an existing pair counts as skipped.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 */
	private function importFavourites(array $dataset, array &$imported, array &$skipped): bool
	{
		$rows = $this->rows($dataset, 'favourites');
		if ($this->favourites === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$favourite = new Favourite(
				(string) $row['user_id'],
				(string) $row['post_id'],
				Time::parse((string) $row['created_at']),
			);
			if ($this->favourites->exists($favourite->userId, $favourite->postId)) {
				$skipped['favourites']++;
			} else {
				$this->favourites->insert($favourite);
				$imported['favourites']++;
			}
		}

		return false;
	}

	/**
	 * Import local boosts. The (user, post) pair and the Announce id
	 * are both identities in the export; a stored row matching
	 * either but differing in the other fields is a conflict.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importBoosts(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'boosts');
		if ($this->boosts === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$boost = new Boost(
				(string) $row['id'],
				(string) $row['user_id'],
				(string) $row['post_id'],
				Time::parse((string) $row['created_at']),
			);
			$existing = $this->boosts->findByUserAndPost($boost->userId, $boost->postId)
				?? $this->boosts->find($boost->id);
			if ($existing === null) {
				$this->boosts->insert($boost);
				$imported['boosts']++;
			} elseif (
				$existing->id === $boost->id
				&& $existing->userId === $boost->userId
				&& $existing->postId === $boost->postId
				&& Time::format($existing->createdAt) === Time::format($boost->createdAt)
			) {
				$skipped['boosts']++;
			} else {
				$conflicts[] = 'Boost ' . $boost->userId . ' -> ' . $boost->postId . ' already exists with different state.';
			}
		}

		return false;
	}

	/**
	 * Import private bookmarks. The (user, post) pair is the
	 * identity; a stored pair at a different creation time is a
	 * conflict (the row would silently move in the owner's list).
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importBookmarks(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'bookmarks');
		if ($this->bookmarks === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$bookmark = new Bookmark(
				(string) $row['user_id'],
				(string) $row['post_id'],
				Time::parse((string) $row['created_at']),
			);
			$existing = $this->bookmarks->find($bookmark->userId, $bookmark->postId);
			if ($existing === null) {
				$this->bookmarks->insert($bookmark);
				$imported['bookmarks']++;
			} elseif (Time::format($existing->createdAt) === Time::format($bookmark->createdAt)) {
				$skipped['bookmarks']++;
			} else {
				$conflicts[] = 'Bookmark ' . $bookmark->userId . ' -> ' . $bookmark->postId . ' already exists with a different creation time.';
			}
		}

		return false;
	}

	/**
	 * Import owner-scoped profile pins. Both the (owner, post) pair
	 * and the (owner, position) slot are identities: a stored row
	 * matching either with different remaining fields conflicts.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importPostPins(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'post_pins');
		if ($this->postPins === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			try {
				$pin = new PostPin(
					(string) $row['user_id'],
					(string) $row['post_id'],
					(int) $row['position'],
					Time::parse((string) $row['pinned_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->postPins->find($pin->ownerId, $pin->postId);
			if ($existing !== null) {
				if ($existing->position === $pin->position && Time::format($existing->pinnedAt) === Time::format($pin->pinnedAt)) {
					$skipped['post_pins']++;
				} else {
					$conflicts[] = 'Post pin ' . $pin->ownerId . ' -> ' . $pin->postId . ' already exists with different state.';
				}

			continue;
			}
			$positionTaken = false;
			foreach ($this->postPins->forOwner($pin->ownerId) as $storedPin) {
				if ($storedPin->position === $pin->position) {
					$positionTaken = true;

					break;
				}
			}
			if ($positionTaken) {
				$conflicts[] = 'Pin position ' . $pin->position . ' for ' . $pin->ownerId . ' is already taken in the destination.';

				continue;
			}
			$this->postPins->insert($pin);
			$imported['post_pins']++;
		}

		return $deferred;
	}

	/**
	 * Import per-user actor blocks. The (user, actor) pair and the
	 * block id are both identities in the export; a stored row
	 * matching either with different remaining fields conflicts.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importBlocks(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'blocks');
		if ($this->blocks === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$block = new Block(
				(string) $row['id'],
				(string) $row['local_user_id'],
				(string) $row['actor_id'],
				Time::parse((string) $row['blocked_at']),
			);
			$existing = $this->blocks->findByActor($block->localUserId, $block->actorId)
				?? $this->blocks->findById($block->id);
			if ($existing === null) {
				$this->blocks->insert($block);
				$imported['blocks']++;
			} elseif (
				$existing->id === $block->id
				&& $existing->localUserId === $block->localUserId
				&& $existing->actorId === $block->actorId
				&& Time::format($existing->blockedAt) === Time::format($block->blockedAt)
			) {
				$skipped['blocks']++;
			} else {
				$conflicts[] = 'Block ' . $block->localUserId . ' -> ' . $block->actorId . ' already exists with different state.';
			}
		}

		return false;
	}

	/**
	 * Import per-user mutes. `save()` is an upsert in the port, so
	 * the equality guard runs first: a stored pair with different
	 * settings conflicts instead of being silently overwritten.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importMutes(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'mutes');
		if ($this->mutes === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$mute = new Mute(
				(string) $row['user_id'],
				(string) $row['actor_id'],
				(bool) ($row['notifications'] ?? false),
				Time::parse((string) $row['created_at']),
				isset($row['expires_at']) && is_string($row['expires_at']) ? Time::parse($row['expires_at']) : null,
			);
			$existing = $this->mutes->find($mute->userId, $mute->actorId);
			if ($existing === null) {
				$this->mutes->save($mute);
				$imported['mutes']++;
			} elseif (
				$existing->notifications === $mute->notifications
				&& Time::format($existing->createdAt) === Time::format($mute->createdAt)
				&& $this->sameNullableTime($existing->expiresAt, $mute->expiresAt)
			) {
				$skipped['mutes']++;
			} else {
				$conflicts[] = 'Mute ' . $mute->userId . ' -> ' . $mute->actorId . ' already exists with different settings.';
			}
		}

		return false;
	}

	/**
	 * Import private account lists. The owner-scoped find is the
	 * guard: an existing list with different fields conflicts
	 * instead of being overwritten by update().
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importAccountLists(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'account_lists');
		if ($this->accountLists === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$policy = ListRepliesPolicy::tryFrom((string) ($row['replies_policy'] ?? ''));
			if ($policy === null) {
				$conflicts[] = 'Account list ' . (string) ($row['id'] ?? '?') . ' has an unknown replies policy.';

				continue;
			}
			$list = new AccountList(
				(string) $row['id'],
				(string) $row['user_id'],
				(string) $row['title'],
				$policy,
				(bool) ($row['exclusive'] ?? false),
				Time::parse((string) $row['created_at']),
				Time::parse((string) $row['updated_at']),
			);
			$existing = $this->accountLists->find($list->userId, $list->id);
			if ($existing === null) {
				$this->accountLists->insert($list);
				$imported['account_lists']++;
			} elseif (
				$existing->title === $list->title
				&& $existing->repliesPolicy === $list->repliesPolicy
				&& $existing->exclusive === $list->exclusive
				&& Time::format($existing->createdAt) === Time::format($list->createdAt)
				&& Time::format($existing->updatedAt) === Time::format($list->updatedAt)
			) {
				$skipped['account_lists']++;
			} else {
				$conflicts[] = 'Account list ' . $list->id . ' already exists with different fields.';
			}
		}

		return false;
	}

	/**
	 * Import list memberships through the port's idempotent
	 * addMembers, whose return value (new pairs) drives the
	 * imported/skipped accounting. The owner comes from the
	 * exported list row; members of lists that did not land stay
	 * deferred with their list.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 */
	private function importListMembers(array $dataset, array &$imported, array &$skipped): bool
	{
		$rows = $this->rows($dataset, 'account_list_members');
		if ($this->accountLists === null) {
			return $rows !== [];
		}

		$ownersByList = [];
		foreach ($this->rows($dataset, 'account_lists') as $listRow) {
			$ownersByList[(string) ($listRow['id'] ?? '')] = (string) ($listRow['user_id'] ?? '');
		}

		$deferred = false;
		foreach ($rows as $row) {
			$listId = (string) $row['list_id'];
			$ownerId = $ownersByList[$listId] ?? null;
			if ($ownerId === null || $this->accountLists->find($ownerId, $listId) === null) {
				$deferred = true;

				continue;
			}
			$added = $this->accountLists->addMembers($ownerId, $listId, [(string) $row['account_id']], Time::parse((string) $row['created_at']));
			if ($added > 0) {
				$imported['account_list_members']++;
			} else {
				$skipped['account_list_members']++;
			}
		}

		return $deferred;
	}

	/**
	 * Import followed hashtags. The port keeps the original
	 * timestamp on a repeat follow, so the equality guard runs
	 * through find() first: a different stored time conflicts.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importFollowedHashtags(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'followed_hashtags');
		if ($this->followedHashtags === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$userId = (string) $row['user_id'];
			$tag = (string) $row['hashtag'];
			$createdAt = Time::parse((string) $row['created_at']);
			$existing = $this->followedHashtags->find($userId, $tag);
			if ($existing === null) {
				$this->followedHashtags->follow($userId, $tag, $createdAt);
				$imported['followed_hashtags']++;
			} elseif (Time::format($existing->createdAt) === Time::format($createdAt)) {
				$skipped['followed_hashtags']++;
			} else {
				$conflicts[] = 'Followed hashtag ' . $userId . ' #' . $tag . ' already exists with a different follow time.';
			}
		}

		return false;
	}

	/**
	 * Import notifications. The export row is the domain shape
	 * (including the sender-policy snapshot); status compares
	 * effectively, so a pre-policy stored row (null status) equals
	 * an exported `visible`. Unknown enum values conflict rather
	 * than being coerced.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importNotifications(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'notifications');
		if ($this->notifications === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$type = NotificationType::tryFrom((string) ($row['type'] ?? ''));
			$statusRaw = $row['status'] ?? null;
			$status = is_string($statusRaw) ? NotificationRecordStatus::tryFrom($statusRaw) : null;
			$categoryRaw = $row['policy_category'] ?? null;
			$category = is_string($categoryRaw) ? NotificationSenderCategory::tryFrom($categoryRaw) : null;
			$actionRaw = $row['policy_action'] ?? null;
			$action = is_string($actionRaw) ? NotificationPolicyAction::tryFrom($actionRaw) : null;
			if (
				$type === null
				|| (is_string($statusRaw) && $status === null)
				|| (is_string($categoryRaw) && $category === null)
				|| (is_string($actionRaw) && $action === null)
			) {
				$conflicts[] = 'Notification ' . (string) ($row['id'] ?? '?') . ' has an unknown type, status or policy value.';

				continue;
			}
			$notification = new Notification(
				(string) $row['id'],
				(string) $row['recipient_id'],
				(string) $row['actor_id'],
				$type,
				isset($row['post_id']) && is_string($row['post_id']) ? $row['post_id'] : null,
				Time::parse((string) $row['created_at']),
				readAt: isset($row['read_at']) && is_string($row['read_at']) ? Time::parse($row['read_at']) : null,
				status: $status,
				conversationId: isset($row['conversation_id']) && is_string($row['conversation_id']) ? $row['conversation_id'] : null,
				policyCategory: $category,
				policyAction: $action,
			);
			$existing = $this->notifications->find($notification->id);
			if ($existing === null) {
				$this->notifications->insert($notification);
				$imported['notifications']++;
			} elseif (
				$existing->recipientId === $notification->recipientId
				&& $existing->actorId === $notification->actorId
				&& $existing->type === $notification->type
				&& $existing->postId === $notification->postId
				&& Time::format($existing->createdAt) === Time::format($notification->createdAt)
				&& $this->sameNullableTime($existing->readAt, $notification->readAt)
				&& $existing->effectiveStatus() === $notification->effectiveStatus()
				&& $existing->conversationId === $notification->conversationId
				&& $existing->policyCategory === $notification->policyCategory
				&& $existing->policyAction === $notification->policyAction
			) {
				$skipped['notifications']++;
			} else {
				$conflicts[] = 'Notification ' . $notification->id . ' already exists with different fields.';
			}
		}

		return false;
	}

	/**
	 * Import scheduled posts. The export row is the domain shape
	 * (including the relative scheduled-poll spec); a stored row
	 * with any differing field conflicts instead of being updated
	 * in place — a cutover must not silently reschedule someone's
	 * queued post. Rows the domain rejects stay deferred per row.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importScheduledPosts(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'scheduled_posts');
		if ($this->scheduledPosts === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$visibility = Visibility::tryFrom((string) ($row['visibility'] ?? ''));
			$state = ScheduledPostState::tryFrom((string) ($row['state'] ?? ''));
			if ($visibility === null || $state === null) {
				$conflicts[] = 'Scheduled post ' . (string) ($row['id'] ?? '?') . ' has an unknown visibility or state.';

				continue;
			}
			try {
				$scheduled = new ScheduledPost(
					(string) $row['id'],
					(string) $row['author_id'],
					(string) $row['post_id'],
					(string) $row['content'],
					$visibility,
					Time::parse((string) $row['scheduled_at']),
					Time::parse((string) $row['created_at']),
					state: $state,
					contentWarning: isset($row['content_warning']) && is_string($row['content_warning']) ? $row['content_warning'] : null,
					attachmentIds: $this->stringList($row['attachment_ids'] ?? null),
					recipientIds: $this->stringList($row['recipient_ids'] ?? null),
					inReplyToId: isset($row['in_reply_to_id']) && is_string($row['in_reply_to_id']) ? $row['in_reply_to_id'] : null,
					publishedAt: isset($row['published_at']) && is_string($row['published_at']) ? Time::parse($row['published_at']) : null,
					failureReason: isset($row['failure_reason']) && is_string($row['failure_reason']) ? $row['failure_reason'] : null,
					leaseUntil: isset($row['lease_until']) && is_string($row['lease_until']) ? Time::parse($row['lease_until']) : null,
					language: isset($row['language']) && is_string($row['language']) ? $row['language'] : null,
					poll: $this->scheduledPollFromRow($row['poll'] ?? null),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->scheduledPosts->find($scheduled->id);
			if ($existing === null) {
				$this->scheduledPosts->insert($scheduled);
				$imported['scheduled_posts']++;
			} elseif ($this->sameScheduledPost($existing, $scheduled)) {
				$skipped['scheduled_posts']++;
			} else {
				$conflicts[] = 'Scheduled post ' . $scheduled->id . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	private function sameScheduledPost(ScheduledPost $a, ScheduledPost $b): bool
	{
		return $a->authorId === $b->authorId
			&& $a->postId === $b->postId
			&& $a->content === $b->content
			&& $a->contentWarning === $b->contentWarning
			&& $a->visibility === $b->visibility
			&& $a->attachmentIds === $b->attachmentIds
			&& $a->recipientIds === $b->recipientIds
			&& $a->inReplyToId === $b->inReplyToId
			&& Time::format($a->scheduledAt) === Time::format($b->scheduledAt)
			&& Time::format($a->createdAt) === Time::format($b->createdAt)
			&& $a->state === $b->state
			&& $this->sameNullableTime($a->publishedAt, $b->publishedAt)
			&& $a->failureReason === $b->failureReason
			&& $this->sameNullableTime($a->leaseUntil, $b->leaseUntil)
			&& $a->language === $b->language
			&& $this->sameScheduledPoll($a->poll, $b->poll);
	}

	private function sameScheduledPoll(?ScheduledPoll $a, ?ScheduledPoll $b): bool
	{
		if ($a === null || $b === null) {
			return $a === $b;
		}
		if (
			$a->multiple !== $b->multiple
			|| $a->hideTotals !== $b->hideTotals
			|| $a->expiresInSeconds !== $b->expiresInSeconds
			|| !$this->sameNullableTime($a->expiresAt, $b->expiresAt)
			|| count($a->options) !== count($b->options)
		) {
			return false;
		}
		foreach ($a->options as $index => $option) {
			$other = $b->options[$index];
			if ($option->title !== $other->title || $option->votesCount !== $other->votesCount) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param mixed $value
	 * @return list<PollOption>
	 */
	private function scheduledPollOptions(mixed $value): array
	{
		if (!is_array($value)) {
			return [];
		}
		$options = [];
		foreach ($value as $entry) {
			if (is_string($entry)) {
				$options[] = new PollOption($entry);
			}
		}

		return $options;
	}

	private function scheduledPollFromRow(mixed $value): ?ScheduledPoll
	{
		if (!is_array($value)) {
			return null;
		}

		return new ScheduledPoll(
			$this->scheduledPollOptions($value['options'] ?? null),
			(bool) ($value['multiple'] ?? false),
			(bool) ($value['hide_totals'] ?? false),
			expiresInSeconds: isset($value['expires_in']) && is_int($value['expires_in']) ? $value['expires_in'] : null,
			expiresAt: isset($value['expires_at']) && is_string($value['expires_at']) ? Time::parse($value['expires_at']) : null,
		);
	}

	/**
	 * @param mixed $value
	 * @return list<string>
	 */
	private function stringList(mixed $value): array
	{
		if (!is_array($value)) {
			return [];
		}
		$list = [];
		foreach ($value as $entry) {
			if (is_string($entry)) {
				$list[] = $entry;
			}
		}

		return $list;
	}

	/**
	 * Import stories. The export row is the domain shape (with
	 * `published_at` as the creation time); the stable object id
	 * is a second identity, so a destination row holding it under
	 * a different story id conflicts as well.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importStories(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'stories');
		if ($this->stories === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			try {
				$story = new Story(
					(string) $row['id'],
					(string) $row['owner_id'],
					(bool) ($row['local'] ?? true),
					(string) $row['object_id'],
					(string) ($row['caption'] ?? ''),
					Time::parse((string) $row['published_at']),
					Time::parse((string) $row['expires_at']),
					attachmentId: isset($row['attachment_id']) && is_string($row['attachment_id']) ? $row['attachment_id'] : null,
					remoteMediaUrl: isset($row['remote_media_url']) && is_string($row['remote_media_url']) ? $row['remote_media_url'] : null,
					deletedAt: isset($row['deleted_at']) && is_string($row['deleted_at']) ? Time::parse($row['deleted_at']) : null,
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->stories->find($story->id);
			$byObject = $existing === null ? $this->stories->findByObjectId($story->objectId) : null;
			if ($existing === null && $byObject === null) {
				$this->stories->insert($story);
				$imported['stories']++;
			} elseif ($existing !== null && $this->sameStory($existing, $story)) {
				$skipped['stories']++;
			} else {
				$conflicts[] = 'Story ' . $story->id . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	private function sameStory(Story $a, Story $b): bool
	{
		return $a->ownerId === $b->ownerId
			&& $a->local === $b->local
			&& $a->objectId === $b->objectId
			&& $a->caption === $b->caption
			&& Time::format($a->createdAt) === Time::format($b->createdAt)
			&& Time::format($a->expiresAt) === Time::format($b->expiresAt)
			&& $a->attachmentId === $b->attachmentId
			&& $a->remoteMediaUrl === $b->remoteMediaUrl
			&& $this->sameNullableTime($a->deletedAt, $b->deletedAt);
	}

	/**
	 * Import story views. The port keeps the first view per viewer,
	 * so the guard compares through viewers(): same viewer at a
	 * different time conflicts instead of silently keeping either.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importStoryViews(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'story_views');
		if ($this->stories === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$storyId = (string) $row['story_id'];
			if ($this->stories->find($storyId) === null) {
				$deferred = true;

				continue;
			}
			$viewerId = (string) $row['viewer_id'];
			$viewedAt = Time::parse((string) $row['viewed_at']);
			$existingViewedAt = null;
			foreach ($this->stories->viewers($storyId) as $viewer) {
				if ($viewer['viewer_id'] === $viewerId) {
					$existingViewedAt = $viewer['viewed_at'];

					break;
				}
			}
			if ($existingViewedAt === null) {
				$this->stories->recordView($storyId, $viewerId, $viewedAt);
				$imported['story_views']++;
			} elseif ($existingViewedAt === Time::format($viewedAt)) {
				$skipped['story_views']++;
			} else {
				$conflicts[] = 'Story view ' . $storyId . ' by ' . $viewerId . ' already exists with a different time.';
			}
		}

		return $deferred;
	}

	/**
	 * Import story reactions. saveReaction overwrites the
	 * (user, emoji) pair, so the guard scans reactions() first:
	 * a pair at a different time conflicts.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importStoryReactions(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'story_reactions');
		if ($this->stories === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$storyId = (string) $row['story_id'];
			if ($this->stories->find($storyId) === null) {
				$deferred = true;

				continue;
			}
			try {
				$reaction = new StoryReaction(
					$storyId,
					(string) $row['user_id'],
					(string) $row['emoji'],
					Time::parse((string) $row['created_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = null;
			foreach ($this->stories->reactions($storyId) as $stored) {
				if ($stored->userId === $reaction->userId && $stored->emoji === $reaction->emoji) {
					$existing = $stored;

					break;
				}
			}
			if ($existing === null) {
				$this->stories->saveReaction($reaction);
				$imported['story_reactions']++;
			} elseif (Time::format($existing->createdAt) === Time::format($reaction->createdAt)) {
				$skipped['story_reactions']++;
			} else {
				$conflicts[] = 'Story reaction ' . $storyId . ' by ' . $reaction->userId . ' already exists with a different time.';
			}
		}

		return $deferred;
	}

	/**
	 * Import story replies. saveReply appends blindly, so the
	 * guard scans the story's replies by id first: an existing id
	 * with equal fields skips, differing fields conflict.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importStoryReplies(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'story_replies');
		if ($this->stories === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$storyId = (string) $row['story_id'];
			if ($this->stories->find($storyId) === null) {
				$deferred = true;

				continue;
			}
			try {
				$reply = new StoryReply(
					(string) $row['id'],
					$storyId,
					(string) $row['author_id'],
					(string) $row['content'],
					Time::parse((string) $row['created_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = null;
			foreach ($this->stories->replies($storyId, 1000000) as $stored) {
				if ($stored->id === $reply->id) {
					$existing = $stored;

					break;
				}
			}
			if ($existing === null) {
				$this->stories->saveReply($reply);
				$imported['story_replies']++;
			} elseif (
				$existing->authorId === $reply->authorId
				&& $existing->content === $reply->content
				&& Time::format($existing->createdAt) === Time::format($reply->createdAt)
			) {
				$skipped['story_replies']++;
			} else {
				$conflicts[] = 'Story reply ' . $reply->id . ' already exists with different content.';
			}
		}

		return $deferred;
	}

	/**
	 * Import media collections. The export row is the domain shape;
	 * a stored collection with different fields conflicts instead
	 * of being overwritten through update().
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importMediaCollections(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'media_collections');
		if ($this->mediaCollections === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$audience = Visibility::tryFrom((string) ($row['audience'] ?? ''));
			if ($audience === null) {
				$conflicts[] = 'Media collection ' . (string) ($row['id'] ?? '?') . ' has an unknown audience.';

				continue;
			}
			try {
				$collection = new MediaCollection(
					(string) $row['id'],
					(string) $row['owner_id'],
					(string) $row['title'],
					(string) ($row['description'] ?? ''),
					$audience,
					Time::parse((string) $row['created_at']),
					Time::parse((string) $row['updated_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->mediaCollections->find($collection->id);
			if ($existing === null) {
				$this->mediaCollections->insert($collection);
				$imported['media_collections']++;
			} elseif (
				$existing->ownerId === $collection->ownerId
				&& $existing->title === $collection->title
				&& $existing->description === $collection->description
				&& $existing->audience === $collection->audience
				&& Time::format($existing->createdAt) === Time::format($collection->createdAt)
				&& Time::format($existing->updatedAt) === Time::format($collection->updatedAt)
			) {
				$skipped['media_collections']++;
			} else {
				$conflicts[] = 'Media collection ' . $collection->id . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * Import media collection items. Both the (collection, post)
	 * pair and the (collection, position) slot are guarded: the
	 * port throws on either clash, so a diverged destination is a
	 * conflict here instead. Items of collections that did not
	 * land stay deferred with their collection.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importMediaCollectionItems(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'media_collection_items');
		if ($this->mediaCollections === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$collectionId = (string) $row['collection_id'];
			if ($this->mediaCollections->find($collectionId) === null) {
				$deferred = true;

				continue;
			}
			try {
				$item = new MediaCollectionItem(
					$collectionId,
					(string) $row['post_id'],
					(int) $row['position'],
					Time::parse((string) $row['added_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->mediaCollections->findItem($item->collectionId, $item->postId);
			if ($existing !== null) {
				if ($existing->position === $item->position && Time::format($existing->addedAt) === Time::format($item->addedAt)) {
					$skipped['media_collection_items']++;
				} else {
					$conflicts[] = 'Media collection item ' . $item->collectionId . ' -> ' . $item->postId . ' already exists with different state.';
				}

				continue;
			}
			$positionTaken = false;
			foreach ($this->mediaCollections->items($collectionId, 1000000, 0) as $storedItem) {
				if ($storedItem->position === $item->position) {
					$positionTaken = true;

					break;
				}
			}
			if ($positionTaken) {
				$conflicts[] = 'Media collection item position ' . $item->position . ' in ' . $collectionId . ' is already taken in the destination.';

				continue;
			}
			$this->mediaCollections->addItem($item);
			$imported['media_collection_items']++;
		}

		return $deferred;
	}

	/**
	 * Import per-reader keyword filters. The export row is the
	 * domain shape; a stored rule with different fields conflicts
	 * instead of being overwritten through update(). Unknown
	 * actions/contexts conflict rather than coerce.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importKeywordFilters(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'keyword_filters');
		if ($this->filterRules === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$actionRaw = is_string($row['action'] ?? null) ? $row['action'] : '';
			$action = FilterAction::tryFrom(strtolower(trim($actionRaw)));
			$contexts = [];
			$unknownContext = false;
			if (is_array($row['contexts'] ?? null)) {
				foreach ($row['contexts'] as $contextRaw) {
					$context = is_string($contextRaw) ? FilterContext::tryFrom(strtolower(trim($contextRaw))) : null;
					if ($context === null) {
						$unknownContext = true;

						break;
					}
					$contexts[] = $context;
				}
			}
			if ($action === null || $unknownContext) {
				$conflicts[] = 'Keyword filter ' . (string) ($row['id'] ?? '?') . ' has an unknown action or context.';

				continue;
			}
			$keywords = [];
			if (is_array($row['keywords'] ?? null)) {
				foreach ($row['keywords'] as $keywordRow) {
					if (is_array($keywordRow)) {
						$keywords[] = new FilterKeyword((string) ($keywordRow['text'] ?? ''), (bool) ($keywordRow['whole_word'] ?? false));
					}
				}
			}
			try {
				$rule = new FilterRule(
					(string) $row['id'],
					(string) $row['user_id'],
					(string) $row['name'],
					$action,
					$contexts,
					$keywords,
					Time::parse((string) $row['created_at']),
					expiresAt: isset($row['expires_at']) && is_string($row['expires_at']) ? Time::parse($row['expires_at']) : null,
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->filterRules->find($rule->id);
			if ($existing === null) {
				$this->filterRules->insert($rule);
				$imported['keyword_filters']++;
			} elseif ($this->sameFilterRule($existing, $rule)) {
				$skipped['keyword_filters']++;
			} else {
				$conflicts[] = 'Keyword filter ' . $rule->id . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	private function sameFilterRule(FilterRule $a, FilterRule $b): bool
	{
		if (
			$a->userId !== $b->userId
			|| $a->name !== $b->name
			|| $a->action !== $b->action
			|| $a->contexts !== $b->contexts
			|| count($a->keywords) !== count($b->keywords)
			|| Time::format($a->createdAt) !== Time::format($b->createdAt)
			|| !$this->sameNullableTime($a->expiresAt, $b->expiresAt)
		) {
			return false;
		}
		foreach ($a->keywords as $index => $keyword) {
			$other = $b->keywords[$index];
			if ($keyword->text !== $other->text || $keyword->wholeWord !== $other->wholeWord) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Import accepted account moves. The export row is the domain
	 * shape including migration progress; a stored move with
	 * different fields conflicts instead of being overwritten
	 * through save() — progress/lifecycle state must not silently
	 * rewind on a cutover.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importAccountMoves(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'account_moves');
		if ($this->accountMoves === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$direction = AccountMoveDirection::tryFrom((string) ($row['direction'] ?? ''));
			$state = AccountMoveState::tryFrom((string) ($row['state'] ?? ''));
			if ($direction === null || $state === null) {
				$conflicts[] = 'Account move ' . (string) ($row['event_id'] ?? '?') . ' has an unknown direction or state.';

				continue;
			}
			try {
				$move = new AccountMove(
					(string) $row['event_id'],
					(string) $row['origin_actor'],
					(string) $row['target_actor'],
					(string) $row['target_inbox'],
					$direction,
					$state,
					$this->stringList($row['processed_outgoing_ids'] ?? null),
					$this->stringList($row['processed_follower_ids'] ?? null),
					Time::parse((string) $row['created_at']),
					Time::parse((string) $row['updated_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->accountMoves->find($move->eventId);
			if ($existing === null) {
				$this->accountMoves->insert($move);
				$imported['account_moves']++;
			} elseif (
				$existing->originActorId === $move->originActorId
				&& $existing->targetActorId === $move->targetActorId
				&& $existing->targetInboxUrl === $move->targetInboxUrl
				&& $existing->direction === $move->direction
				&& $existing->state === $move->state
				&& $existing->processedOutgoingIds === $move->processedOutgoingIds
				&& $existing->processedFollowerIds === $move->processedFollowerIds
				&& Time::format($existing->createdAt) === Time::format($move->createdAt)
				&& Time::format($existing->updatedAt) === Time::format($move->updatedAt)
			) {
				$skipped['account_moves']++;
			} else {
				$conflicts[] = 'Account move ' . $move->eventId . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * Import moderation reports. The export row is the domain
	 * shape (including decision/resolution and evidence); a
	 * stored report with different fields conflicts instead of
	 * being overwritten — moderation history must not silently
	 * change on a cutover. Unknown enum values conflict.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importReports(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'reports');
		if ($this->reports === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$targetType = ReportTargetType::tryFrom((string) ($row['target_type'] ?? ''));
			$reason = ReportReason::tryFrom((string) ($row['reason'] ?? ''));
			$status = ReportStatus::tryFrom((string) ($row['status'] ?? ''));
			$decisionRaw = $row['decision'] ?? null;
			$decision = is_string($decisionRaw) ? ModerationDecision::tryFrom($decisionRaw) : null;
			if (
				$targetType === null || $reason === null || $status === null
				|| (is_string($decisionRaw) && $decision === null)
			) {
				$conflicts[] = 'Report ' . (string) ($row['id'] ?? '?') . ' has an unknown target type, reason, status or decision.';

				continue;
			}
			try {
				$report = new Report(
					(string) $row['id'],
					(string) $row['reporter_id'],
					$targetType,
					(string) $row['target_id'],
					$reason,
					isset($row['comment']) && is_string($row['comment']) ? $row['comment'] : null,
					$this->stringList($row['evidence'] ?? null),
					$status,
					$decision,
					isset($row['moderator_id']) && is_string($row['moderator_id']) ? $row['moderator_id'] : null,
					isset($row['resolution']) && is_string($row['resolution']) ? $row['resolution'] : null,
					Time::parse((string) $row['created_at']),
					Time::parse((string) $row['updated_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->reports->find($report->id);
			if ($existing === null) {
				$this->reports->insert($report);
				$imported['reports']++;
			} elseif (
				$existing->reporterId === $report->reporterId
				&& $existing->targetType === $report->targetType
				&& $existing->targetId === $report->targetId
				&& $existing->reason === $report->reason
				&& $existing->comment === $report->comment
				&& $existing->evidence === $report->evidence
				&& $existing->status === $report->status
				&& $existing->decision === $report->decision
				&& $existing->moderatorId === $report->moderatorId
				&& $existing->resolution === $report->resolution
				&& Time::format($existing->createdAt) === Time::format($report->createdAt)
				&& Time::format($existing->updatedAt) === Time::format($report->updatedAt)
			) {
				$skipped['reports']++;
			} else {
				$conflicts[] = 'Report ' . $report->id . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * Import moderation actions (the durable audit trail). A
	 * stored action with different fields — including reversal
	 * stamps — conflicts; reversal history must not rewind.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importModerationActions(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'moderation_actions');
		if ($this->moderationActions === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$kind = ModerationActionKind::tryFrom((string) ($row['kind'] ?? ''));
			if ($kind === null) {
				$conflicts[] = 'Moderation action ' . (string) ($row['id'] ?? '?') . ' has an unknown kind.';

				continue;
			}
			try {
				$action = new ModerationAction(
					(string) $row['id'],
					$kind,
					(string) $row['target'],
					isset($row['report_id']) && is_string($row['report_id']) ? $row['report_id'] : null,
					(string) $row['moderator_id'],
					isset($row['note']) && is_string($row['note']) ? $row['note'] : null,
					Time::parse((string) $row['created_at']),
					reversedAt: isset($row['reversed_at']) && is_string($row['reversed_at']) ? Time::parse($row['reversed_at']) : null,
					reversedBy: isset($row['reversed_by']) && is_string($row['reversed_by']) ? $row['reversed_by'] : null,
					reversalNote: isset($row['reversal_note']) && is_string($row['reversal_note']) ? $row['reversal_note'] : null,
					publicComment: isset($row['public_comment']) && is_string($row['public_comment']) ? $row['public_comment'] : null,
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->moderationActions->find($action->id);
			if ($existing === null) {
				$this->moderationActions->insert($action);
				$imported['moderation_actions']++;
			} elseif (
				$existing->kind === $action->kind
				&& $existing->target === $action->target
				&& $existing->reportId === $action->reportId
				&& $existing->moderatorId === $action->moderatorId
				&& $existing->note === $action->note
				&& Time::format($existing->createdAt) === Time::format($action->createdAt)
				&& $this->sameNullableTime($existing->reversedAt, $action->reversedAt)
				&& $existing->reversedBy === $action->reversedBy
				&& $existing->reversalNote === $action->reversalNote
				&& $existing->publicComment === $action->publicComment
			) {
				$skipped['moderation_actions']++;
			} else {
				$conflicts[] = 'Moderation action ' . $action->id . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * Import held posts (moderation queue with stored drafts). A
	 * stored row with different fields conflicts; the draft
	 * compares loosely because JSON storage does not promise key
	 * order.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importHeldPosts(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'held_posts');
		if ($this->heldPosts === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$status = HeldPostStatus::tryFrom((string) ($row['status'] ?? ''));
			if ($status === null) {
				$conflicts[] = 'Held post ' . (string) ($row['id'] ?? '?') . ' has an unknown status.';

				continue;
			}
			$draft = [];
			if (is_array($row['draft'] ?? null)) {
				foreach ($row['draft'] as $key => $value) {
					if (is_string($key)) {
						$draft[$key] = $value;
					}
				}
			}
			try {
				$held = new HeldPost(
					(string) $row['id'],
					(string) $row['author_id'],
					$draft,
					(string) $row['reason'],
					$status,
					isset($row['post_id']) && is_string($row['post_id']) ? $row['post_id'] : null,
					Time::parse((string) $row['created_at']),
					reviewedBy: isset($row['reviewed_by']) && is_string($row['reviewed_by']) ? $row['reviewed_by'] : null,
					reviewedAt: isset($row['reviewed_at']) && is_string($row['reviewed_at']) ? Time::parse($row['reviewed_at']) : null,
					reviewNote: isset($row['review_note']) && is_string($row['review_note']) ? $row['review_note'] : null,
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->heldPosts->find($held->id);
			if ($existing === null) {
				$this->heldPosts->insert($held);
				$imported['held_posts']++;
			} elseif (
				$existing->authorId === $held->authorId
				&& $existing->draft == $held->draft
				&& $existing->reason === $held->reason
				&& $existing->status === $held->status
				&& $existing->postId === $held->postId
				&& Time::format($existing->createdAt) === Time::format($held->createdAt)
				&& $existing->reviewedBy === $held->reviewedBy
				&& $this->sameNullableTime($existing->reviewedAt, $held->reviewedAt)
				&& $existing->reviewNote === $held->reviewNote
			) {
				$skipped['held_posts']++;
			} else {
				$conflicts[] = 'Held post ' . $held->id . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * Import per-account profile metadata through the host-owned
	 * profile ports. The writer replaces wholesale, so the read
	 * guard runs first: a stored profile with different fields
	 * conflicts instead of being overwritten. Without a provider
	 * the destination state cannot be verified and the section
	 * stays deferred.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importProfileMetadata(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'profile_metadata');
		if ($rows === [] || $this->profileProvider === null || $this->profileWriter === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$fields = [];
			if (is_array($row['fields'] ?? null)) {
				foreach ($row['fields'] as $fieldRow) {
					if (is_array($fieldRow)) {
						$fields[] = new LocalActorProfileField(
							(string) ($fieldRow['name'] ?? ''),
							(string) ($fieldRow['value'] ?? ''),
							(bool) ($fieldRow['verified'] ?? false),
						);
					}
				}
			}
			try {
				$profile = new LocalActorProfile(
					(string) $row['user_id'],
					(string) $row['display_name'],
					(string) ($row['summary'] ?? ''),
					isset($row['avatar']) && is_string($row['avatar']) ? $row['avatar'] : null,
					isset($row['header']) && is_string($row['header']) ? $row['header'] : null,
					$this->stringList($row['attachments'] ?? null),
					$fields,
					(bool) ($row['locked'] ?? false),
					(bool) ($row['hide_collections'] ?? false),
					Time::parse((string) $row['updated_at']),
					createdAt: isset($row['created_at']) && is_string($row['created_at']) ? Time::parse($row['created_at']) : null,
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->profileProvider->profile($profile->userId);
			if ($existing === null) {
				$this->profileWriter->save($profile);
				$imported['profile_metadata']++;
			} elseif ($this->sameProfile($existing, $profile)) {
				$skipped['profile_metadata']++;
			} else {
				$conflicts[] = 'Profile metadata for ' . $profile->userId . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	private function sameProfile(LocalActorProfile $a, LocalActorProfile $b): bool
	{
		if (
			$a->displayName !== $b->displayName
			|| $a->summary !== $b->summary
			|| $a->avatarUrl !== $b->avatarUrl
			|| $a->headerUrl !== $b->headerUrl
			|| $a->attachmentUrls !== $b->attachmentUrls
			|| $a->locked !== $b->locked
			|| $a->hideCollections !== $b->hideCollections
			|| Time::format($a->updatedAt) !== Time::format($b->updatedAt)
			|| !$this->sameNullableTime($a->createdAt, $b->createdAt)
			|| count($a->fields) !== count($b->fields)
		) {
			return false;
		}
		foreach ($a->fields as $index => $field) {
			$other = $b->fields[$index];
			if ($field->name !== $other->name || $field->value !== $other->value || $field->verified !== $other->verified) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Import media processing state onto already-imported
	 * attachments through the attachment port's transition write.
	 * The exported state is the final truth (a cutover restores
	 * state, it does not replay the lifecycle); an unknown state
	 * conflicts, and attachments that did not land defer their
	 * processing row with them.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importMediaProcessing(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'media_processing');
		if ($this->media === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$attachmentId = (string) $row['attachment_id'];
			$state = MediaProcessingState::tryFrom((string) ($row['state'] ?? ''));
			if ($state === null) {
				$conflicts[] = 'Media processing for ' . $attachmentId . ' has an unknown state.';

				continue;
			}
			$existing = $this->media->find($attachmentId);
			if ($existing === null) {
				$deferred = true;

				continue;
			}
			$error = isset($row['error']) && is_string($row['error']) ? $row['error'] : null;
			$attempts = (int) ($row['attempts'] ?? 0);
			if (
				$existing->processingState === $state
				&& $existing->processingError === $error
				&& $existing->processingAttempts === $attempts
			) {
				$skipped['media_processing']++;

				continue;
			}
			$this->media->updateProcessing($attachmentId, $state, $error, $attempts);
			$imported['media_processing']++;
		}

		return $deferred;
	}

	/**
	 * Import recommendation preferences. savePreference replaces
	 * wholesale, so the equality guard runs through preference()
	 * first: a diverged stored preference conflicts.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importRecommendationPreferences(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'recommendation_preferences');
		if ($this->recommendations === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			try {
				$preference = new RecommendationPreference(
					(string) $row['user_id'],
					(bool) ($row['enabled'] ?? false),
					(bool) ($row['behavioral_consent'] ?? false),
					$this->stringList($row['interests'] ?? null),
					$this->stringList($row['languages'] ?? null),
					Time::parse((string) $row['updated_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->recommendations->preference($preference->userId);
			if ($existing === null) {
				$this->recommendations->savePreference($preference);
				$imported['recommendation_preferences']++;
			} elseif (
				$existing->enabled === $preference->enabled
				&& $existing->behavioralConsent === $preference->behavioralConsent
				&& $existing->interests === $preference->interests
				&& $existing->languages === $preference->languages
				&& Time::format($existing->updatedAt) === Time::format($preference->updatedAt)
			) {
				$skipped['recommendation_preferences']++;
			} else {
				$conflicts[] = 'Recommendation preference for ' . $preference->userId . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * Import explicit recommendation feedback. saveFeedback
	 * replaces the (user, candidate) pair, so the guard compares
	 * through feedback() first.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importRecommendationFeedback(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'recommendation_feedback');
		if ($this->recommendations === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$kind = RecommendationFeedbackKind::tryFrom((string) ($row['action'] ?? ''));
			if ($kind === null) {
				$conflicts[] = 'Recommendation feedback for ' . (string) ($row['user_id'] ?? '?') . ' has an unknown action.';

				continue;
			}
			try {
				$feedback = new RecommendationFeedback(
					(string) $row['user_id'],
					(string) $row['candidate_id'],
					$kind,
					Time::parse((string) $row['created_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->recommendations->feedback($feedback->userId, $feedback->candidateId);
			if ($existing === null) {
				$this->recommendations->saveFeedback($feedback);
				$imported['recommendation_feedback']++;
			} elseif (
				$existing->kind === $feedback->kind
				&& Time::format($existing->createdAt) === Time::format($feedback->createdAt)
			) {
				$skipped['recommendation_feedback']++;
			} else {
				$conflicts[] = 'Recommendation feedback ' . $feedback->userId . ' -> ' . $feedback->candidateId . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * Import consented interaction signals. appendSignal adds a
	 * row unconditionally, so the guard scans the user's signals
	 * by id first: equal rows skip, differing rows conflict.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importRecommendationSignals(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'recommendation_signals');
		if ($this->recommendations === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$kind = RecommendationSignalKind::tryFrom((string) ($row['kind'] ?? ''));
			if ($kind === null) {
				$conflicts[] = 'Recommendation signal ' . (string) ($row['id'] ?? '?') . ' has an unknown kind.';

				continue;
			}
			try {
				$signal = new RecommendationSignal(
					(string) $row['id'],
					(string) $row['user_id'],
					$kind,
					(string) $row['candidate_id'],
					Time::parse((string) $row['created_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = null;
			foreach ($this->recommendations->signalsFor($signal->userId, 1000000) as $stored) {
				if ($stored->id === $signal->id) {
					$existing = $stored;

					break;
				}
			}
			if ($existing === null) {
				$this->recommendations->appendSignal($signal);
				$imported['recommendation_signals']++;
			} elseif (
				$existing->kind === $signal->kind
				&& $existing->candidateId === $signal->candidateId
				&& Time::format($existing->createdAt) === Time::format($signal->createdAt)
			) {
				$skipped['recommendation_signals']++;
			} else {
				$conflicts[] = 'Recommendation signal ' . $signal->id . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * Import ATProto publication rows (local post -> remote PDS
	 * record). The (user, post, DID) triple is the identity the
	 * port guards on; a stored row with different record fields
	 * conflicts instead of being overwritten through update().
	 * Empty cid/pds_url strings normalize to null, matching the
	 * domain's toArray() round-trip.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importAtprotoPublications(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'atproto_publications');
		if ($this->atprotoPublications === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			try {
				$publication = new AtprotoPublication(
					(string) $row['local_user_id'],
					(string) $row['post_id'],
					(string) $row['rkey'],
					(string) $row['uri'],
					Time::parse((string) $row['published_at']),
					pdsUrl: isset($row['pds_url']) && is_string($row['pds_url']) && $row['pds_url'] !== '' ? $row['pds_url'] : null,
					cid: isset($row['cid']) && is_string($row['cid']) && $row['cid'] !== '' ? $row['cid'] : null,
					accountDid: isset($row['account_did']) && is_string($row['account_did']) && $row['account_did'] !== '' ? $row['account_did'] : null,
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->atprotoPublications->findForPost($publication->localUserId, $publication->postId, $publication->accountDid);
			if ($existing === null) {
				$this->atprotoPublications->insert($publication);
				$imported['atproto_publications']++;
			} elseif (
				$existing->rkey === $publication->rkey
				&& $existing->uri === $publication->uri
				&& $existing->pdsUrl === $publication->pdsUrl
				&& $existing->cid === $publication->cid
				&& Time::format($existing->publishedAt) === Time::format($publication->publishedAt)
			) {
				$skipped['atproto_publications']++;
			} else {
				$conflicts[] = 'ATProto publication ' . $publication->localUserId . ' -> ' . $publication->postId . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * Import ATProto sync checkpoints. saveCheckpoint replaces
	 * wholesale, so the equality guard runs through checkpoint()
	 * first: a diverged stored position conflicts instead of
	 * rewinding or skipping the replay cursor silently.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importAtprotoSyncCheckpoints(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'atproto_sync_checkpoints');
		if ($this->atprotoInbound === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			try {
				$checkpoint = new AtprotoSyncCheckpoint(
					(string) $row['source'],
					isset($row['cursor']) && is_string($row['cursor']) ? $row['cursor'] : null,
					isset($row['last_sequence']) && is_int($row['last_sequence']) ? $row['last_sequence'] : null,
					isset($row['last_event_at']) && is_string($row['last_event_at']) ? Time::parse($row['last_event_at']) : null,
					Time::parse((string) $row['last_attempt_at']),
					isset($row['last_error']) && is_string($row['last_error']) ? $row['last_error'] : null,
					(bool) ($row['stale'] ?? false),
					(bool) ($row['reconcile_required'] ?? false),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->atprotoInbound->checkpoint($checkpoint->source);
			if ($existing === null) {
				$this->atprotoInbound->saveCheckpoint($checkpoint);
				$imported['atproto_sync_checkpoints']++;
			} elseif ($this->sameCheckpoint($existing, $checkpoint)) {
				$skipped['atproto_sync_checkpoints']++;
			} else {
				$conflicts[] = 'ATProto sync checkpoint for ' . $checkpoint->source . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	private function sameCheckpoint(AtprotoSyncCheckpoint $a, AtprotoSyncCheckpoint $b): bool
	{
		return $a->cursor === $b->cursor
			&& $a->lastSequence === $b->lastSequence
			&& $this->sameNullableTime($a->lastEventAt, $b->lastEventAt)
			&& Time::format($a->lastAttemptAt) === Time::format($b->lastAttemptAt)
			&& $a->lastError === $b->lastError
			&& $a->stale === $b->stale
			&& $a->reconcileRequired === $b->reconcileRequired;
	}

	/**
	 * Import remote records (including tombstones). saveRecord
	 * replaces by (source, uri), so the guard compares through
	 * record() first: a diverged stored record — body, labels or
	 * sequence included — conflicts.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importAtprotoRemoteRecords(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'atproto_remote_records');
		if ($this->atprotoInbound === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$labels = [];
			if (is_array($row['labels'] ?? null)) {
				foreach ($row['labels'] as $labelRow) {
					if (is_array($labelRow)) {
						$labels[] = new AtprotoLabel(
							(string) ($labelRow['value'] ?? ''),
							(string) ($labelRow['labeler_did'] ?? ''),
							(bool) ($labelRow['negated'] ?? false),
							isset($labelRow['subject']) && is_string($labelRow['subject']) ? $labelRow['subject'] : null,
							isset($labelRow['expires_at']) && is_string($labelRow['expires_at']) ? Time::parse($labelRow['expires_at']) : null,
						);
					}
				}
			}
			$body = [];
			if (is_array($row['record'] ?? null)) {
				foreach ($row['record'] as $key => $value) {
					if (is_string($key)) {
						$body[$key] = $value;
					}
				}
			}
			try {
				$record = new AtprotoRemoteRecord(
					(string) $row['source'],
					(string) $row['did'],
					(string) $row['collection'],
					(string) $row['rkey'],
					(string) $row['uri'],
					isset($row['cid']) && is_string($row['cid']) ? $row['cid'] : null,
					isset($row['rev']) && is_string($row['rev']) ? $row['rev'] : null,
					isset($row['sequence']) && is_int($row['sequence']) ? $row['sequence'] : null,
					$body,
					(bool) ($row['deleted'] ?? false),
					isset($row['published_at']) && is_string($row['published_at']) ? Time::parse($row['published_at']) : null,
					Time::parse((string) $row['received_at']),
					Time::parse((string) $row['updated_at']),
					$labels,
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->atprotoInbound->record($record->source, $record->uri);
			if ($existing === null) {
				$this->atprotoInbound->saveRecord($record);
				$imported['atproto_remote_records']++;
			} elseif ($this->sameRemoteRecord($existing, $record)) {
				$skipped['atproto_remote_records']++;
			} else {
				$conflicts[] = 'ATProto remote record ' . $record->source . ' ' . $record->uri . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	private function sameRemoteRecord(AtprotoRemoteRecord $a, AtprotoRemoteRecord $b): bool
	{
		if (
			$a->did !== $b->did
			|| $a->collection !== $b->collection
			|| $a->rkey !== $b->rkey
			|| $a->cid !== $b->cid
			|| $a->rev !== $b->rev
			|| $a->sequence !== $b->sequence
			|| $a->record !== $b->record
			|| $a->deleted !== $b->deleted
			|| !$this->sameNullableTime($a->publishedAt, $b->publishedAt)
			|| Time::format($a->receivedAt) !== Time::format($b->receivedAt)
			|| Time::format($a->updatedAt) !== Time::format($b->updatedAt)
			|| count($a->labels) !== count($b->labels)
		) {
			return false;
		}
		foreach ($a->labels as $index => $label) {
			$other = $b->labels[$index];
			if (
				$label->value !== $other->value
				|| $label->labelerDid !== $other->labelerDid
				|| $label->negated !== $other->negated
				|| $label->subject !== $other->subject
				|| !$this->sameNullableTime($label->expiresAt, $other->expiresAt)
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Import remote account availability rows. saveAccount
	 * replaces by (source, DID), so the guard compares through
	 * account() first.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importAtprotoRemoteAccounts(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'atproto_remote_accounts');
		if ($this->atprotoInbound === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$status = AtprotoAccountStatus::tryFrom((string) ($row['status'] ?? ''));
			if ($status === null) {
				$conflicts[] = 'ATProto remote account ' . (string) ($row['did'] ?? '?') . ' has an unknown status.';

				continue;
			}
			try {
				$account = new AtprotoRemoteAccount(
					(string) $row['source'],
					(string) $row['did'],
					isset($row['handle']) && is_string($row['handle']) ? $row['handle'] : null,
					$status,
					(bool) ($row['active'] ?? false),
					Time::parse((string) $row['updated_at']),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->atprotoInbound->account($account->source, $account->did);
			if ($existing === null) {
				$this->atprotoInbound->saveAccount($account);
				$imported['atproto_remote_accounts']++;
			} elseif (
				$existing->handle === $account->handle
				&& $existing->status === $account->status
				&& $existing->active === $account->active
				&& Time::format($existing->updatedAt) === Time::format($account->updatedAt)
			) {
				$skipped['atproto_remote_accounts']++;
			} else {
				$conflicts[] = 'ATProto remote account ' . $account->source . ' ' . $account->did . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * Import cached remote posts and boosts. The guard is the
	 * activity id (the domain idempotence key) with full field
	 * equality including attachment links and media URLs; a
	 * diverged stored row conflicts instead of being replaced
	 * through upsert(). Metadata/policy payloads reconstruct
	 * through their lenient stored-form factories; a present but
	 * unparseable payload defers the row.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importRemotePosts(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'remote_posts');
		if ($this->remotePosts === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$kind = RemotePostKind::tryFrom((string) ($row['kind'] ?? ''));
			$objectType = RemoteObjectType::tryFrom((string) ($row['object_type'] ?? ''));
			$audienceRaw = $row['audience'] ?? null;
			$audience = is_string($audienceRaw) ? Visibility::tryFrom($audienceRaw) : null;
			if (
				$kind === null || $objectType === null
				|| (is_string($audienceRaw) && $audience === null)
			) {
				$conflicts[] = 'Remote post ' . (string) ($row['activity_id'] ?? '?') . ' has an unknown kind, object type or audience.';

				continue;
			}
			$metadata = null;
			if (is_array($row['metadata'] ?? null)) {
				$metadata = RemoteObjectMetadata::fromStored(json_encode($row['metadata'], JSON_THROW_ON_ERROR));
				if ($metadata === null) {
					$deferred = true;

					continue;
				}
			}
			$replyPolicy = null;
			if (is_array($row['reply_policy'] ?? null)) {
				$replyPolicy = RemoteReplyPolicy::fromJson(json_encode($row['reply_policy'], JSON_THROW_ON_ERROR));
			}
			try {
				$post = new RemotePost(
					(string) $row['activity_id'],
					(string) $row['object_id'],
					(string) $row['actor_id'],
					$kind,
					(string) ($row['content'] ?? ''),
					isset($row['content_warning']) && is_string($row['content_warning']) ? $row['content_warning'] : null,
					Time::parse((string) $row['published_at']),
					objectAuthorId: isset($row['object_author_id']) && is_string($row['object_author_id']) ? $row['object_author_id'] : null,
					deletedAt: isset($row['deleted_at']) && is_string($row['deleted_at']) ? Time::parse($row['deleted_at']) : null,
					updatedAt: isset($row['updated_at']) && is_string($row['updated_at']) ? Time::parse($row['updated_at']) : null,
					objectType: $objectType,
					metadata: $metadata,
					quotedObjectId: isset($row['quoted_object_id']) && is_string($row['quoted_object_id']) ? $row['quoted_object_id'] : null,
					inReplyToId: isset($row['in_reply_to_id']) && is_string($row['in_reply_to_id']) ? $row['in_reply_to_id'] : null,
					audience: $audience,
					replyPolicy: $replyPolicy,
					hashtags: $this->stringList($row['hashtags'] ?? null),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$attachmentIds = $this->stringList($row['attachment_ids'] ?? null);
			$altTexts = [];
			if (is_array($row['attachment_alt_texts'] ?? null)) {
				foreach ($row['attachment_alt_texts'] as $attachmentId => $altText) {
					if (is_string($attachmentId)) {
						$altTexts[$attachmentId] = is_string($altText) ? $altText : null;
					}
				}
			}
			$mediaUrls = $this->stringList($row['media_urls'] ?? null);
			$existing = $this->remotePosts->findByActivityId($post->activityId);
			if ($existing === null) {
				$this->remotePosts->insert($post);
				if ($attachmentIds !== []) {
					$this->remotePosts->linkAttachments($post->activityId, $attachmentIds, $altTexts !== [] ? $altTexts : null);
				}
				if ($mediaUrls !== []) {
					$this->remotePosts->setMediaUrls($post->activityId, $mediaUrls);
				}
				$imported['remote_posts']++;
			} elseif (
				$this->sameRemotePost($existing, $post)
				&& ($this->remotePosts->attachmentIdsFor([$post->activityId])[$post->activityId] ?? []) === $attachmentIds
				&& ($this->remotePosts->mediaUrlsFor([$post->activityId])[$post->activityId] ?? []) === $mediaUrls
			) {
				$skipped['remote_posts']++;
			} else {
				$conflicts[] = 'Remote post ' . $post->activityId . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	private function sameRemotePost(RemotePost $a, RemotePost $b): bool
	{
		return $a->objectId === $b->objectId
			&& $a->objectAuthorId === $b->objectAuthorId
			&& $a->actorId === $b->actorId
			&& $a->kind === $b->kind
			&& $a->content === $b->content
			&& $a->contentWarning === $b->contentWarning
			&& Time::format($a->publishedAt) === Time::format($b->publishedAt)
			&& $this->sameNullableTime($a->deletedAt, $b->deletedAt)
			&& $this->sameNullableTime($a->updatedAt, $b->updatedAt)
			&& $a->objectType === $b->objectType
			&& $a->metadata?->toArray() === $b->metadata?->toArray()
			&& $a->quotedObjectId === $b->quotedObjectId
			&& $a->inReplyToId === $b->inReplyToId
			&& $a->audience === $b->audience
			&& $a->replyPolicy?->toArray() === $b->replyPolicy?->toArray()
			&& $a->hashtags === $b->hashtags;
	}

	/**
	 * Import remote polls (federated Questions). The guard is the
	 * object id with full field equality including peer option
	 * counts; a diverged stored poll conflicts instead of being
	 * replaced through upsert().
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importRemotePolls(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'remote_polls');
		if ($this->remotePolls === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$audienceRaw = $row['audience'] ?? null;
			$audience = is_string($audienceRaw) ? Visibility::tryFrom($audienceRaw) : null;
			if (is_string($audienceRaw) && $audience === null) {
				$conflicts[] = 'Remote poll ' . (string) ($row['object_id'] ?? '?') . ' has an unknown audience.';

				continue;
			}
			$options = [];
			if (is_array($row['options'] ?? null)) {
				foreach ($row['options'] as $optionRow) {
					if (is_array($optionRow)) {
						$options[] = new RemotePollOption((string) ($optionRow['title'] ?? ''), (int) ($optionRow['votes_count'] ?? 0));
					}
				}
			}
			try {
				$poll = new RemotePoll(
					(string) $row['object_id'],
					(string) $row['actor_id'],
					(string) $row['activity_id'],
					isset($row['title']) && is_string($row['title']) ? $row['title'] : null,
					$options,
					(bool) ($row['multiple'] ?? false),
					isset($row['ends_at']) && is_string($row['ends_at']) ? Time::parse($row['ends_at']) : null,
					isset($row['closed_at']) && is_string($row['closed_at']) ? Time::parse($row['closed_at']) : null,
					(int) ($row['voters_count'] ?? 0),
					Time::parse((string) $row['updated_at']),
					audience: $audience,
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->remotePolls->find($poll->objectId);
			if ($existing === null) {
				$this->remotePolls->upsert($poll);
				$imported['remote_polls']++;
			} elseif ($this->sameRemotePoll($existing, $poll)) {
				$skipped['remote_polls']++;
			} else {
				$conflicts[] = 'Remote poll ' . $poll->objectId . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	private function sameRemotePoll(RemotePoll $a, RemotePoll $b): bool
	{
		if (
			$a->actorId !== $b->actorId
			|| $a->activityId !== $b->activityId
			|| $a->title !== $b->title
			|| $a->multiple !== $b->multiple
			|| !$this->sameNullableTime($a->endsAt, $b->endsAt)
			|| !$this->sameNullableTime($a->closedAt, $b->closedAt)
			|| $a->votersCount !== $b->votersCount
			|| Time::format($a->updatedAt) !== Time::format($b->updatedAt)
			|| $a->audience !== $b->audience
			|| count($a->options) !== count($b->options)
		) {
			return false;
		}
		foreach ($a->options as $index => $option) {
			$other = $b->options[$index];
			if ($option->title !== $other->title || $option->votesCount !== $other->votesCount) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Import local votes on remote polls. insert() is guarded by
	 * find() first: an equal stored vote skips, a diverged one
	 * conflicts. Votes whose poll did not land stay deferred.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importRemotePollVotes(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'remote_poll_votes');
		if ($this->remotePollVotes === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$objectId = (string) $row['object_id'];
			if ($this->remotePolls !== null && $this->remotePolls->find($objectId) === null) {
				$deferred = true;

				continue;
			}
			$positions = [];
			if (is_array($row['positions'] ?? null)) {
				foreach ($row['positions'] as $position) {
					if (is_int($position)) {
						$positions[] = $position;
					}
				}
			}
			try {
				$vote = new RemotePollVote(
					$objectId,
					(string) $row['user_id'],
					$positions,
					Time::parse((string) $row['created_at']),
					queued: (bool) ($row['queued'] ?? false),
				);
			} catch (Throwable) {
				$deferred = true;

				continue;
			}
			$existing = $this->remotePollVotes->find($vote->objectId, $vote->userId);
			if ($existing === null) {
				$this->remotePollVotes->insert($vote);
				$imported['remote_poll_votes']++;
			} elseif (
				$existing->positions === $vote->positions
				&& Time::format($existing->createdAt) === Time::format($vote->createdAt)
				&& $existing->queued === $vote->queued
			) {
				$skipped['remote_poll_votes']++;
			} else {
				$conflicts[] = 'Remote poll vote ' . $vote->objectId . ' by ' . $vote->userId . ' already exists with different fields.';
			}
		}

		return $deferred;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function keyFromRow(array $row): PdsKey
	{
		return new PdsKey(
			(string) $row['id'],
			(string) $row['local_user_id'],
			(string) $row['did'],
			(string) $row['role'],
			(string) $row['sealed_private_key'],
			(string) $row['public_key'],
			(string) $row['public_key_multibase'],
			(bool) ($row['active'] ?? false),
			(string) $row['created_at'],
			isset($row['retired_at']) && is_string($row['retired_at']) ? $row['retired_at'] : null,
		);
	}

	/**
	 * Export sections this slice does not write, named explicitly so a
	 * cutover report can never silently drop a domain.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<string> $extraDeferred sections this slice could not write for this export
	 * @return list<string>
	 */
	private function deferredSections(array $dataset, array $extraDeferred = []): array
	{
		$handled = array_merge(
			['format', 'version', 'instance_url', 'counts'],
			self::IMPORTED_SECTIONS,
		);
		$deferred = array_values(array_diff(array_keys($dataset), $handled));
		foreach ($extraDeferred as $section) {
			if (!in_array($section, $deferred, true)) {
				$deferred[] = $section;
			}
		}
		sort($deferred, SORT_STRING);

		return $deferred;
	}
}
