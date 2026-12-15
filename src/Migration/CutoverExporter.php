<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

use AlohaSocial\Core\Domain\Atproto\AtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Collection\MediaCollectionRepository;
use AlohaSocial\Core\Domain\Federation\ActivityLog;
use AlohaSocial\Core\Domain\Federation\RemotePollRepository;
use AlohaSocial\Core\Domain\Federation\RemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\AccountMoveRepository;
use AlohaSocial\Core\Jobs\ImportableJobQueue;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Filter\FilterRuleRepository;
use AlohaSocial\Core\Domain\Interaction\Reaction;
use AlohaSocial\Core\Domain\Interaction\ReactionDirection;
use AlohaSocial\Core\Domain\Interaction\ReactionKind;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Moderation\HeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\ReportRepository;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\PostPinRepository;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\PostRevisionRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostRepository;
use AlohaSocial\Core\Domain\Story\StoryRepository;
use AlohaSocial\Core\Domain\Timeline\AccountListRepository;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagRepository;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use JsonException;

use function array_keys;
use function array_map;
use function array_values;
use function base64_encode;
use function count;
use function explode;
use function in_array;
use function is_string;
use function json_encode;
use function rtrim;

use const JSON_THROW_ON_ERROR;

/**
 * Builds a neutral cutover export (format v22) from core repositories.
 *
 * The exporter is the mirror of {@see CutoverImporter}: it reads
 * through the same ports the importer writes, so an export produced
 * here validates with {@see CutoverValidator} and round-trips back
 * through the importer. Accounts are host-owned, so the account
 * rows (and therefore the local user list) are host-supplied.
 *
 * Sections the ports cannot enumerate are omitted and named in the
 * report instead of being silently dropped. Queue enumeration
 * needs the importable-queue capability and only carries jobs
 * whose payload names a deliverable activity (type/id, inbox and
 * key id); reservations do not survive the move (a reserved job
 * exports as pending). Remote ATProto records/accounts enumerate
 * per configured source. Within enumerated sections the
 * export is complete by port enumeration; blob references
 * carry the representative record per CID (the only shape the read
 * port exposes). Following edges without a stored Follow activity
 * id cannot be represented and are skipped.
 */
final class CutoverExporter
{
	/** @var list<string> */
	private readonly array $localUserIds;

	/**
	 * @param list<array<string, mixed>> $accounts host-owned account rows
	 *     (legacy_user_id, local_user_id, actor_url, key_id)
	 * @param ?list<string> $localUserIds derived from $accounts when null
	 * @param list<string> $atprotoSources inbound sync sources to export checkpoints for
	 */
	public function __construct(
		private readonly string $instanceUrl,
		private readonly array $accounts,
		?array $localUserIds = null,
		private readonly array $atprotoSources = [],
		private readonly ?PostRepository $posts = null,
		private readonly ?FollowerRepository $followers = null,
		private readonly ?FollowingRepository $following = null,
		private readonly ?PostRevisionRepository $revisions = null,
		private readonly ?AttachmentRepository $media = null,
		private readonly ?ReactionRepository $reactionRepo = null,
		private readonly ?FavouriteRepository $favourites = null,
		private readonly ?BoostRepository $boosts = null,
		private readonly ?BookmarkRepository $bookmarks = null,
		private readonly ?PostPinRepository $postPins = null,
		private readonly ?BlockRepository $blocksRepo = null,
		private readonly ?MuteRepository $mutes = null,
		private readonly ?AccountListRepository $accountLists = null,
		private readonly ?FollowedHashtagRepository $followedHashtags = null,
		private readonly ?NotificationRepository $notifications = null,
		private readonly ?ScheduledPostRepository $scheduledPosts = null,
		private readonly ?StoryRepository $stories = null,
		private readonly ?MediaCollectionRepository $mediaCollections = null,
		private readonly ?FilterRuleRepository $filterRules = null,
		private readonly ?ReportRepository $reports = null,
		private readonly ?ModerationActionRepository $moderationActions = null,
		private readonly ?HeldPostRepository $heldPosts = null,
		private readonly ?LocalActorProfileProvider $profileProvider = null,
		private readonly ?RecommendationRepository $recommendations = null,
		private readonly ?AtprotoPublicationRepository $atprotoPublications = null,
		private readonly ?PdsRepository $pds = null,
		private readonly ?AtprotoInboundRepository $atprotoInbound = null,
		private readonly ?AccountMoveRepository $accountMoves = null,
		private readonly ?ActivityLog $activityLog = null,
		private readonly ?JobQueue $queue = null,
		private readonly ?RemotePostRepository $remotePosts = null,
		private readonly ?RemotePollRepository $remotePolls = null,
		private readonly ?RemotePollVoteRepository $remotePollVotes = null,
	) {
		$this->localUserIds = $localUserIds ?? array_map(
			static fn (array $row): string => (string) ($row['local_user_id'] ?? ''),
			$accounts,
		);
	}

	/**
	 * @throws JsonException never (kept for symmetry with the importer)
	 */
	public function exportJson(DateTimeImmutable $now): string
	{
		return json_encode($this->export($now)->dataset, JSON_THROW_ON_ERROR);
	}

	public function export(DateTimeImmutable $now): CutoverExportReport
	{
		$instanceUrl = rtrim($this->instanceUrl, '/');
		$omitted = [];
		$dataset = [
			'format' => CutoverValidator::FORMAT,
			'version' => 25,
			'instance_url' => $instanceUrl,
			'accounts' => $this->accounts,
		];
		$counts = ['accounts' => count($this->accounts)];

		$posts = $this->exportPosts($instanceUrl, $dataset, $omitted);
		$dataset['posts'] = $posts['rows'];
		$counts['posts'] = count($posts['rows']);

		$dataset['followers'] = $this->exportFollowers($omitted);
		$counts['followers'] = count($dataset['followers']);
		$dataset['following'] = $this->exportFollowing($omitted);
		$counts['following'] = count($dataset['following']);

		$dataset['revisions'] = $this->exportRevisions($posts['ids'], $omitted);
		$counts['revisions'] = count($dataset['revisions']);
		$dataset['polls'] = $posts['polls'];
		$counts['polls'] = count($posts['polls']);
		$dataset['quotes'] = $posts['quotes'];
		$counts['quotes'] = count($posts['quotes']);

		$media = $this->exportMedia($posts, $now);
		if ($this->media !== null) {
			$dataset['media'] = $media['rows'];
			$counts['media'] = count($media['rows']);
			$dataset['media_processing'] = $media['processing'];
			$counts['media_processing'] = count($media['processing']);
		} else {
			$omitted[] = 'media';
			$omitted[] = 'media_processing';
		}

		$dataset['reactions'] = $this->exportReactions($posts['ids'], $instanceUrl, $omitted);
		$counts['reactions'] = count($dataset['reactions']);
		$dataset['favourites'] = $this->exportFavourites($posts['ids'], $omitted);
		$counts['favourites'] = count($dataset['favourites']);
		$dataset['boosts'] = $this->exportBoosts($posts['ids'], $omitted);
		$counts['boosts'] = count($dataset['boosts']);
		$dataset['bookmarks'] = $this->exportBookmarks($omitted);
		$counts['bookmarks'] = count($dataset['bookmarks']);
		$dataset['post_pins'] = $this->exportPostPins($omitted);
		$counts['post_pins'] = count($dataset['post_pins']);
		$dataset['blocks'] = $this->exportBlocks($omitted);
		$counts['blocks'] = count($dataset['blocks']);
		$dataset['mutes'] = $this->exportMutes($omitted);
		$counts['mutes'] = count($dataset['mutes']);

		$lists = $this->exportAccountLists($omitted);
		$dataset['account_lists'] = $lists['lists'];
		$counts['account_lists'] = count($lists['lists']);
		$dataset['account_list_members'] = $lists['members'];
		$counts['account_list_members'] = count($lists['members']);

		$dataset['followed_hashtags'] = $this->exportFollowedHashtags($omitted);
		$counts['followed_hashtags'] = count($dataset['followed_hashtags']);
		$dataset['notifications'] = $this->exportNotifications($omitted);
		$counts['notifications'] = count($dataset['notifications']);
		$dataset['scheduled_posts'] = $this->exportScheduledPosts($omitted);
		$counts['scheduled_posts'] = count($dataset['scheduled_posts']);

		$stories = $this->exportStories($now, $omitted);
		$dataset['stories'] = $stories['stories'];
		$counts['stories'] = count($stories['stories']);
		$dataset['story_views'] = $stories['views'];
		$counts['story_views'] = count($stories['views']);
		$dataset['story_reactions'] = $stories['reactions'];
		$counts['story_reactions'] = count($stories['reactions']);
		$dataset['story_replies'] = $stories['replies'];
		$counts['story_replies'] = count($stories['replies']);

		$collections = $this->exportMediaCollections($omitted);
		$dataset['media_collections'] = $collections['collections'];
		$counts['media_collections'] = count($collections['collections']);
		$dataset['media_collection_items'] = $collections['items'];
		$counts['media_collection_items'] = count($collections['items']);

		$dataset['keyword_filters'] = $this->exportKeywordFilters($omitted);
		$counts['keyword_filters'] = count($dataset['keyword_filters']);
		$dataset['reports'] = $this->exportReports($omitted);
		$counts['reports'] = count($dataset['reports']);
		$dataset['moderation_actions'] = $this->exportModerationActions($omitted);
		$counts['moderation_actions'] = count($dataset['moderation_actions']);
		$dataset['held_posts'] = $this->exportHeldPosts($omitted);
		$counts['held_posts'] = count($dataset['held_posts']);
		$dataset['account_moves'] = $this->exportAccountMoves($omitted);
		$counts['account_moves'] = count($dataset['account_moves']);
		$dataset['profile_metadata'] = $this->exportProfileMetadata($omitted);
		$counts['profile_metadata'] = count($dataset['profile_metadata']);

		$recommendations = $this->exportRecommendations($omitted);
		$dataset['recommendation_preferences'] = $recommendations['preferences'];
		$counts['recommendation_preferences'] = count($recommendations['preferences']);
		$dataset['recommendation_feedback'] = $recommendations['feedback'];
		$counts['recommendation_feedback'] = count($recommendations['feedback']);
		$dataset['recommendation_signals'] = $recommendations['signals'];
		$counts['recommendation_signals'] = count($recommendations['signals']);

		$dataset['atproto_publications'] = $this->exportAtprotoPublications($posts, $omitted);
		$counts['atproto_publications'] = count($dataset['atproto_publications']);

		$pds = $this->exportPds($omitted);
		foreach ($pds as $section => $rows) {
			$dataset[$section] = $rows;
			$counts[$section] = count($rows);
		}

		$dataset['atproto_sync_checkpoints'] = $this->exportSyncCheckpoints($omitted);
		$counts['atproto_sync_checkpoints'] = count($dataset['atproto_sync_checkpoints']);
		$dataset['atproto_remote_records'] = $this->exportAtprotoRemoteRecords($omitted);
		$counts['atproto_remote_records'] = count($dataset['atproto_remote_records']);
		$dataset['atproto_remote_accounts'] = $this->exportAtprotoRemoteAccounts($omitted);
		$counts['atproto_remote_accounts'] = count($dataset['atproto_remote_accounts']);
		$dataset['remote_posts'] = $this->exportRemotePosts($omitted);
		$counts['remote_posts'] = count($dataset['remote_posts']);
		$remotePolls = $this->exportRemotePolls($omitted);
		$dataset['remote_polls'] = $remotePolls['polls'];
		$counts['remote_polls'] = count($remotePolls['polls']);
		$dataset['remote_poll_votes'] = $remotePolls['votes'];
		$counts['remote_poll_votes'] = count($remotePolls['votes']);
		if ($this->atprotoInbound === null) {
			$omitted[] = 'atproto_sync_checkpoints';
		}

		// The v1 core sections are mandatory keys in the format even
		// when this exporter cannot enumerate them (see omitted).
		$dataset['queue'] = $this->exportQueue($omitted);
		$counts['queue'] = count($dataset['queue']);
		$dataset['activity_log'] = $this->exportActivityLog($omitted);
		$counts['activity_log'] = count($dataset['activity_log']);

		$dataset['counts'] = $counts;

		return new CutoverExportReport($dataset, array_values(array_unique($omitted)));
	}

	/**
	 * @param array<string, mixed> $dataset
	 * @param list<string> $omitted
	 * @return array{rows: list<array<string, mixed>>, ids: list<string>, polls: list<array<string, mixed>>, quotes: list<array<string, mixed>>, attachmentIdsByPost: array<string, list<string>>}
	 */
	private function exportPosts(string $instanceUrl, array &$dataset, array &$omitted): array
	{
		if ($this->posts === null) {
			$omitted[] = 'posts';
			$omitted[] = 'polls';
			$omitted[] = 'quotes';

			return ['rows' => [], 'ids' => [], 'polls' => [], 'quotes' => [], 'attachmentIdsByPost' => []];
		}

		$rows = [];
		$polls = [];
		$quotes = [];
		$attachmentIdsByPost = [];
		foreach ($this->localUserIds as $userId) {
			foreach ($this->posts->allPostsByAuthor($userId) as $post) {
				$noteUrl = $instanceUrl . '/api/v1/posts/' . $post->id;
				$rows[] = [
					'legacy_id' => $post->id,
					'id' => $post->id,
					'author_id' => $post->authorId,
					'content' => $post->content,
					'content_warning' => $post->contentWarning,
					'visibility' => $post->visibility->value,
					'published_at' => Time::format($post->publishedAt),
					'deleted_at' => $post->deletedAt === null ? null : Time::format($post->deletedAt),
					'note_url' => $noteUrl,
					'create_id' => $noteUrl . '/activity',
					'delete_id' => $noteUrl . '/delete',
					'revision' => $post->revision,
					'edited_at' => $post->editedAt === null ? null : Time::format($post->editedAt),
					'attachment_ids' => $post->attachmentIds,
					'archived_at' => $post->archivedAt === null ? null : Time::format($post->archivedAt),
					'recipient_ids' => $post->recipientIds,
				];
				$attachmentIdsByPost[$post->id] = $post->attachmentIds;
				if ($post->poll !== null) {
					$polls[] = [
						'post_id' => $post->id,
						'options' => array_map(
							static fn ($option): array => ['title' => $option->title, 'votes_count' => $option->votesCount],
							$post->poll->options,
						),
						'multiple' => $post->poll->multiple,
						'hide_totals' => $post->poll->hideTotals,
						'expires_at' => Time::format($post->poll->expiresAt),
						'votes_count' => $post->poll->votesCount,
						'voters_count' => $post->poll->votersCount,
					];
				}
				if ($post->quotedObjectId !== null) {
					$quotes[] = [
						'post_id' => $post->id,
						'quoted_url' => $post->quotedObjectId,
						'authorization' => $post->quoteAuthorizationId,
						'state' => $post->quoteState?->value,
					];
				}
			}
		}

		return [
			'rows' => $rows,
			'ids' => array_map(static fn (array $row): string => (string) $row['id'], $rows),
			'polls' => $polls,
			'quotes' => $quotes,
			'attachmentIdsByPost' => $attachmentIdsByPost,
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportFollowers(array &$omitted): array
	{
		if ($this->followers === null) {
			$omitted[] = 'followers';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			$count = $this->followers->count($userId);
			if ($count === 0) {
				continue;
			}
			foreach ($this->followers->followers($userId, $count) as $follower) {
				$rows[] = [
					'legacy_id' => $follower->id,
					'id' => $follower->id,
					'local_user_id' => $follower->localUserId,
					'actor_id' => $follower->actorId,
					'inbox_url' => $follower->inboxUrl,
					'followed_at' => Time::format($follower->followedAt),
				];
			}
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportFollowing(array &$omitted): array
	{
		if ($this->following === null) {
			$omitted[] = 'following';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			foreach ($this->following->followedActors($userId) as $actor) {
				if ($actor->followActivityId === null) {
					// The export format requires the Follow activity id;
					// edges without one cannot be represented.
					continue;
				}
				$rows[] = [
					'legacy_id' => $actor->id,
					'id' => $actor->id,
					'local_user_id' => $actor->localUserId,
					'actor_id' => $actor->actorId,
					'inbox_url' => $actor->inboxUrl,
					'followed_at' => Time::format($actor->followedAt),
					'follow_id' => $actor->followActivityId,
					'undo_id' => $actor->followActivityId . '/undo',
				];
			}
		}

		return $rows;
	}

	/**
	 * @param list<string> $postIds
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportRevisions(array $postIds, array &$omitted): array
	{
		if ($this->revisions === null) {
			$omitted[] = 'revisions';

			return [];
		}
		$rows = [];
		foreach ($postIds as $postId) {
			foreach ($this->revisions->forPost($postId) as $revision) {
				$rows[] = [
					'post_id' => $revision->postId,
					'revision' => $revision->revision,
					'content' => $revision->content,
					'content_warning' => $revision->contentWarning,
					'edited_at' => Time::format($revision->editedAt),
					'visibility' => $revision->visibility->value,
					'attachment_ids' => $revision->attachmentIds,
					'language' => $revision->language,
				];
			}
		}

		return $rows;
	}

	/**
	 * @param array{rows: list<array<string, mixed>>, ids: list<string>, polls: list<array<string, mixed>>, quotes: list<array<string, mixed>>, attachmentIdsByPost: array<string, list<string>>} $posts
	 * @return array{rows: list<array<string, mixed>>, processing: list<array<string, mixed>>}
	 */
	private function exportMedia(array $posts, DateTimeImmutable $now): array
	{
		if ($this->media === null) {
			return ['rows' => [], 'processing' => []];
		}
		$attachmentPost = [];
		foreach ($posts['attachmentIdsByPost'] as $postId => $attachmentIds) {
			foreach ($attachmentIds as $attachmentId) {
				$attachmentPost[$attachmentId] ??= $postId;
			}
		}
		// Attachments referenced only by scheduled posts or stories
		// belong to no exported post: format v23 carries them with
		// a null post_id instead of dropping them.
		if ($this->scheduledPosts !== null) {
			foreach ($this->localUserIds as $userId) {
				foreach ($this->scheduledPosts->forAuthor($userId, 1000000) as $scheduled) {
					foreach ($scheduled->attachmentIds as $attachmentId) {
						$attachmentPost[$attachmentId] ??= null;
					}
				}
			}
		}
		if ($this->stories !== null) {
			foreach ($this->stories->allStories() as $story) {
				if ($story->attachmentId !== null) {
					$attachmentPost[$story->attachmentId] ??= null;
				}
			}
		}
		// Truly orphaned rows (uploaded but never attached) export
		// post-less too, up to the export instant. The retention
		// read pages by creation time, so advance one second past
		// each page and dedupe by id at same-second boundaries.
		$before = $now->modify('+1 second');
		while (true) {
			$page = $this->media->unattachedBefore($before, 1000);
			if ($page === []) {
				break;
			}
			$newRows = 0;
			foreach ($page as $orphan) {
				if (!array_key_exists($orphan->id, $attachmentPost)) {
					$attachmentPost[$orphan->id] = null;
					$newRows++;
				}
			}
			if ($newRows === 0) {
				break;
			}
			$before = $page[array_key_last($page)]->createdAt->modify('+1 second');
		}
		$rows = [];
		$processing = [];
		if ($attachmentPost !== []) {
			foreach ($this->media->findMany(array_keys($attachmentPost)) as $attachment) {
				$rows[] = [
					'attachment_id' => $attachment->id,
					'post_id' => $attachmentPost[$attachment->id],
					'storage_key' => $attachment->storageKey,
					'mime_type' => $attachment->mimeType,
					'alt_text' => $attachment->altText,
					'byte_size' => $attachment->byteSize,
					'checksum_sha256' => null,
					'owner_id' => $attachment->ownerId,
					'thumbnail_key' => $attachment->thumbnailKey,
					'width' => $attachment->width,
					'height' => $attachment->height,
					'created_at' => Time::format($attachment->createdAt),
				];
				$processing[] = [
					'attachment_id' => $attachment->id,
					'state' => $attachment->processingState->value,
					'attempts' => $attachment->processingAttempts,
					'error' => $attachment->processingError,
				];
			}
		}

		return ['rows' => $rows, 'processing' => $processing];
	}

	/**
	 * @param list<string> $postIds
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportReactions(array $postIds, string $instanceUrl, array &$omitted): array
	{
		if ($this->reactionRepo === null) {
			$omitted[] = 'reactions';

			return [];
		}
		$rows = [];
		foreach ($postIds as $postId) {
			$objectId = $instanceUrl . '/api/v1/posts/' . $postId;
			foreach ($this->reactionRepo->likesForPost($postId, 1000000) as $reaction) {
				$rows[] = $this->reactionRow($reaction, 'like', null);
			}
			foreach ($this->reactionRepo->forObject(ReactionDirection::In, $objectId, ReactionKind::Emoji, 1000000) as $reaction) {
				$rows[] = $this->reactionRow($reaction, 'emoji', $reaction->emoji);
			}
		}

		return $rows;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function reactionRow(Reaction $reaction, string $kind, ?string $emoji): array
	{
		return [
			'activity_id' => $reaction->activityId,
			'actor_id' => $reaction->subjectId,
			'object_id' => $reaction->objectId,
			'kind' => $kind,
			'emoji' => $kind === 'emoji' ? $emoji : null,
			'created_at' => Time::format($reaction->createdAt),
		];
	}

	/**
	 * @param list<string> $postIds
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportFavourites(array $postIds, array &$omitted): array
	{
		if ($this->favourites === null) {
			$omitted[] = 'favourites';

			return [];
		}
		$rows = [];
		foreach ($postIds as $postId) {
			foreach ($this->favourites->forPost($postId, 1000000) as $favourite) {
				$rows[] = [
					'user_id' => $favourite->userId,
					'post_id' => $favourite->postId,
					'created_at' => Time::format($favourite->createdAt),
				];
			}
		}

		return $rows;
	}

	/**
	 * @param list<string> $postIds
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportBoosts(array $postIds, array &$omitted): array
	{
		if ($this->boosts === null) {
			$omitted[] = 'boosts';

			return [];
		}
		$rows = [];
		foreach ($postIds as $postId) {
			foreach ($this->boosts->forPost($postId) as $boost) {
				$rows[] = $boost->toArray();
			}
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportBookmarks(array &$omitted): array
	{
		if ($this->bookmarks === null) {
			$omitted[] = 'bookmarks';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			$before = null;
			$beforePostId = null;
			while (true) {
				$page = $this->bookmarks->forUser($userId, 1000, $before, $beforePostId);
				if ($page === []) {
					break;
				}
				foreach ($page as $bookmark) {
					$rows[] = [
						'user_id' => $bookmark->userId,
						'post_id' => $bookmark->postId,
						'created_at' => Time::format($bookmark->createdAt),
					];
				}
				$last = $page[array_key_last($page)];
				$before = $last->createdAt;
				$beforePostId = $last->postId;
				if (count($page) < 1000) {
					break;
				}
			}
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportPostPins(array &$omitted): array
	{
		if ($this->postPins === null) {
			$omitted[] = 'post_pins';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			foreach ($this->postPins->forOwner($userId) as $pin) {
				$rows[] = [
					'user_id' => $pin->ownerId,
					'post_id' => $pin->postId,
					'position' => $pin->position,
					'pinned_at' => Time::format($pin->pinnedAt),
				];
			}
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportBlocks(array &$omitted): array
	{
		if ($this->blocksRepo === null) {
			$omitted[] = 'blocks';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			$before = null;
			$beforeActorId = null;
			while (true) {
				$page = $this->blocksRepo->blocks($userId, 1000, $before, $beforeActorId);
				if ($page === []) {
					break;
				}
				foreach ($page as $block) {
					$rows[] = [
						'id' => $block->id,
						'local_user_id' => $block->localUserId,
						'actor_id' => $block->actorId,
						'blocked_at' => Time::format($block->blockedAt),
					];
				}
				$last = $page[array_key_last($page)];
				$before = $last->blockedAt;
				$beforeActorId = $last->actorId;
				if (count($page) < 1000) {
					break;
				}
			}
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportMutes(array &$omitted): array
	{
		if ($this->mutes === null) {
			$omitted[] = 'mutes';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			$before = null;
			$beforeActorId = null;
			while (true) {
				$page = $this->mutes->forUser($userId, 1000, $before, $beforeActorId);
				if ($page === []) {
					break;
				}
				foreach ($page as $mute) {
					$rows[] = [
						'user_id' => $mute->userId,
						'actor_id' => $mute->actorId,
						'notifications' => $mute->notifications,
						'created_at' => Time::format($mute->createdAt),
						'expires_at' => $mute->expiresAt === null ? null : Time::format($mute->expiresAt),
					];
				}
				$last = $page[array_key_last($page)];
				$before = $last->createdAt;
				$beforeActorId = $last->actorId;
				if (count($page) < 1000) {
					break;
				}
			}
		}

		return $rows;
	}

	/**
	 * @return array{lists: list<array<string, mixed>>, members: list<array<string, mixed>>}
	 * @param list<string> $omitted
	 */
	private function exportAccountLists(array &$omitted): array
	{
		if ($this->accountLists === null) {
			$omitted[] = 'account_lists';
			$omitted[] = 'account_list_members';

			return ['lists' => [], 'members' => []];
		}
		$lists = [];
		$members = [];
		foreach ($this->localUserIds as $userId) {
			foreach ($this->accountLists->lists($userId) as $list) {
				$lists[] = [
					'id' => $list->id,
					'user_id' => $list->userId,
					'title' => $list->title,
					'replies_policy' => $list->repliesPolicy->value,
					'exclusive' => $list->exclusive,
					'created_at' => Time::format($list->createdAt),
					'updated_at' => Time::format($list->updatedAt),
				];
				foreach ($this->accountLists->memberIds($userId, $list->id) as $accountId) {
					$members[] = [
						'list_id' => $list->id,
						'account_id' => $accountId,
						'created_at' => Time::format($list->updatedAt),
					];
				}
			}
		}

		return ['lists' => $lists, 'members' => $members];
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportFollowedHashtags(array &$omitted): array
	{
		if ($this->followedHashtags === null) {
			$omitted[] = 'followed_hashtags';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			$before = null;
			$beforeTag = null;
			while (true) {
				$page = $this->followedHashtags->page($userId, 1000, $before, $beforeTag);
				if ($page === []) {
					break;
				}
				foreach ($page as $followed) {
					$rows[] = [
						'user_id' => $followed->accountId,
						'hashtag' => $followed->tag,
						'created_at' => Time::format($followed->createdAt),
					];
				}
				$last = $page[array_key_last($page)];
				$before = $last->createdAt;
				$beforeTag = $last->tag;
				if (count($page) < 1000) {
					break;
				}
			}
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportNotifications(array &$omitted): array
	{
		if ($this->notifications === null) {
			$omitted[] = 'notifications';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			$before = null;
			$beforeId = null;
			while (true) {
				$page = $this->notifications->listFor($userId, 1000, $before, $beforeId, null, null, [], [], true);
				if ($page === []) {
					break;
				}
				foreach ($page as $notification) {
					$rows[] = $notification->toArray();
				}
				$last = $page[array_key_last($page)];
				$before = $last->createdAt;
				$beforeId = $last->id;
				if (count($page) < 1000) {
					break;
				}
			}
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportScheduledPosts(array &$omitted): array
	{
		if ($this->scheduledPosts === null) {
			$omitted[] = 'scheduled_posts';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			$before = null;
			$beforeId = null;
			while (true) {
				$page = $this->scheduledPosts->forAuthor($userId, 1000, $before, $beforeId);
				if ($page === []) {
					break;
				}
				foreach ($page as $scheduled) {
					$poll = null;
					if ($scheduled->poll !== null) {
						$poll = [
							'options' => array_map(static fn ($option): string => $option->title, $scheduled->poll->options),
							'multiple' => $scheduled->poll->multiple,
							'hide_totals' => $scheduled->poll->hideTotals,
							'expires_in' => $scheduled->poll->expiresInSeconds,
							'expires_at' => $scheduled->poll->expiresAt === null ? null : Time::format($scheduled->poll->expiresAt),
						];
					}
					$rows[] = [
						'id' => $scheduled->id,
						'author_id' => $scheduled->authorId,
						'post_id' => $scheduled->postId,
						'content' => $scheduled->content,
						'content_warning' => $scheduled->contentWarning,
						'language' => $scheduled->language,
						'visibility' => $scheduled->visibility->value,
						'attachment_ids' => $scheduled->attachmentIds,
						'recipient_ids' => $scheduled->recipientIds,
						'in_reply_to_id' => $scheduled->inReplyToId,
						'scheduled_at' => Time::format($scheduled->scheduledAt),
						'created_at' => Time::format($scheduled->createdAt),
						'state' => $scheduled->state->value,
						'published_at' => $scheduled->publishedAt === null ? null : Time::format($scheduled->publishedAt),
						'failure_reason' => $scheduled->failureReason,
						'lease_until' => $scheduled->leaseUntil === null ? null : Time::format($scheduled->leaseUntil),
						'poll' => $poll,
					];
				}
				$last = $page[array_key_last($page)];
				$before = $last->createdAt;
				$beforeId = $last->id;
				if (count($page) < 1000) {
					break;
				}
			}
		}

		return $rows;
	}

	/**
	 * @return array{stories: list<array<string, mixed>>, views: list<array<string, mixed>>, reactions: list<array<string, mixed>>, replies: list<array<string, mixed>>}
	 * @param list<string> $omitted
	 */
	private function exportStories(DateTimeImmutable $now, array &$omitted): array
	{
		if ($this->stories === null) {
			$omitted[] = 'stories';
			$omitted[] = 'story_views';
			$omitted[] = 'story_reactions';
			$omitted[] = 'story_replies';

			return ['stories' => [], 'views' => [], 'reactions' => [], 'replies' => []];
		}
		$stories = [];
		$views = [];
		$reactions = [];
		$replies = [];
		foreach ($this->stories->allStories() as $story) {
			if (!in_array($story->ownerId, $this->localUserIds, true)) {
				continue;
			}
			$stories[] = $story->toArray();
			foreach ($this->stories->viewers($story->id) as $viewer) {
				$views[] = [
					'story_id' => $story->id,
					'viewer_id' => $viewer['viewer_id'],
					'viewed_at' => $viewer['viewed_at'],
				];
			}
			foreach ($this->stories->reactions($story->id) as $reaction) {
				$reactions[] = $reaction->toArray();
			}
			foreach ($this->stories->replies($story->id, 1000000) as $reply) {
				$replies[] = $reply->toArray();
			}
		}

		return ['stories' => $stories, 'views' => $views, 'reactions' => $reactions, 'replies' => $replies];
	}

	/**
	 * @return array{collections: list<array<string, mixed>>, items: list<array<string, mixed>>}
	 * @param list<string> $omitted
	 */
	private function exportMediaCollections(array &$omitted): array
	{
		if ($this->mediaCollections === null) {
			$omitted[] = 'media_collections';
			$omitted[] = 'media_collection_items';

			return ['collections' => [], 'items' => []];
		}
		$collections = [];
		$items = [];
		foreach ($this->localUserIds as $userId) {
			foreach ($this->mediaCollections->forOwner($userId) as $collection) {
				$collections[] = $collection->toArray();
				$count = $this->mediaCollections->countItems($collection->id);
				if ($count > 0) {
					foreach ($this->mediaCollections->items($collection->id, $count, 0) as $item) {
						$items[] = $item->toArray();
					}
				}
			}
		}

		return ['collections' => $collections, 'items' => $items];
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportKeywordFilters(array &$omitted): array
	{
		if ($this->filterRules === null) {
			$omitted[] = 'keyword_filters';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			foreach ($this->filterRules->forUser($userId) as $rule) {
				$rows[] = [
					'id' => $rule->id,
					'user_id' => $rule->userId,
					'name' => $rule->name,
					'action' => $rule->action->value,
					'contexts' => array_map(static fn ($context): string => $context->value, $rule->contexts),
					'keywords' => array_map(
						static fn ($keyword): array => ['text' => $keyword->text, 'whole_word' => $keyword->wholeWord],
						$rule->keywords,
					),
					'created_at' => Time::format($rule->createdAt),
					'expires_at' => $rule->expiresAt === null ? null : Time::format($rule->expiresAt),
				];
			}
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportReports(array &$omitted): array
	{
		if ($this->reports === null) {
			$omitted[] = 'reports';

			return [];
		}
		$rows = [];
		foreach ($this->reports->allReports() as $report) {
			$rows[] = [
				'id' => $report->id,
				'reporter_id' => $report->reporterId,
				'target_type' => $report->targetType->value,
				'target_id' => $report->targetId,
				'reason' => $report->reason->value,
				'comment' => $report->comment,
				'evidence' => $report->evidence,
				'status' => $report->status->value,
				'decision' => $report->decision?->value,
				'moderator_id' => $report->moderatorId,
				'resolution' => $report->resolution,
				'created_at' => Time::format($report->createdAt),
				'updated_at' => Time::format($report->updatedAt),
			];
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportModerationActions(array &$omitted): array
	{
		if ($this->moderationActions === null) {
			$omitted[] = 'moderation_actions';

			return [];
		}
		$rows = [];
		foreach ($this->moderationActions->allActions() as $action) {
			$rows[] = $action->toArray();
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportHeldPosts(array &$omitted): array
	{
		if ($this->heldPosts === null) {
			$omitted[] = 'held_posts';

			return [];
		}
		$rows = [];
		foreach ($this->heldPosts->allHeldPosts() as $held) {
			$rows[] = $held->toArray();
		}

		return $rows;
	}

	/**
	 * @param list<string> $omitted
	 * @return list<array<string, mixed>>
	 */
	private function exportAccountMoves(array &$omitted): array
	{
		if ($this->accountMoves === null) {
			$omitted[] = 'account_moves';

			return [];
		}
		$rows = [];
		foreach ($this->accountMoves->all() as $move) {
			$rows[] = $move->toArray();
		}

		return $rows;
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportProfileMetadata(array &$omitted): array
	{
		if ($this->profileProvider === null) {
			$omitted[] = 'profile_metadata';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			$profile = $this->profileProvider->profile($userId);
			if ($profile !== null) {
				$rows[] = $profile->toArray();
			}
		}

		return $rows;
	}

	/**
	 * @return array{preferences: list<array<string, mixed>>, feedback: list<array<string, mixed>>, signals: list<array<string, mixed>>}
	 * @param list<string> $omitted
	 */
	private function exportRecommendations(array &$omitted): array
	{
		if ($this->recommendations === null) {
			$omitted[] = 'recommendation_preferences';
			$omitted[] = 'recommendation_feedback';
			$omitted[] = 'recommendation_signals';

			return ['preferences' => [], 'feedback' => [], 'signals' => []];
		}
		$preferences = [];
		$feedback = [];
		$signals = [];
		foreach ($this->localUserIds as $userId) {
			$preference = $this->recommendations->preference($userId);
			if ($preference !== null) {
				$preferences[] = [
					'user_id' => $preference->userId,
					'enabled' => $preference->enabled,
					'behavioral_consent' => $preference->behavioralConsent,
					'interests' => $preference->interests,
					'languages' => $preference->languages,
					'updated_at' => Time::format($preference->updatedAt),
				];
			}
			foreach ($this->recommendations->feedbackFor($userId) as $entry) {
				$feedback[] = [
					'user_id' => $entry->userId,
					'candidate_id' => $entry->candidateId,
					'action' => $entry->kind->value,
					'created_at' => Time::format($entry->createdAt),
				];
			}
			foreach ($this->recommendations->signalsFor($userId, 1000000) as $signal) {
				$signals[] = [
					'id' => $signal->id,
					'user_id' => $signal->userId,
					'kind' => $signal->kind->value,
					'candidate_id' => $signal->candidateId,
					'created_at' => Time::format($signal->createdAt),
				];
			}
		}

		return ['preferences' => $preferences, 'feedback' => $feedback, 'signals' => $signals];
	}

	/**
	 * @param array{rows: list<array<string, mixed>>, ids: list<string>, polls: list<array<string, mixed>>, quotes: list<array<string, mixed>>, attachmentIdsByPost: array<string, list<string>>} $posts
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportAtprotoPublications(array $posts, array &$omitted): array
	{
		if ($this->atprotoPublications === null) {
			$omitted[] = 'atproto_publications';

			return [];
		}
		$rows = [];
		foreach ($this->localUserIds as $userId) {
			foreach ($posts['rows'] as $postRow) {
				if (($postRow['author_id'] ?? null) !== $userId) {
					continue;
				}
				foreach ($this->atprotoPublications->findAllForPost($userId, (string) $postRow['id']) as $publication) {
					$rows[] = [
						'local_user_id' => $publication->localUserId,
						'post_id' => $publication->postId,
						'account_did' => $publication->accountDid,
						'rkey' => $publication->rkey,
						'uri' => $publication->uri,
						'cid' => $publication->cid,
						'pds_url' => $publication->pdsUrl,
						'published_at' => Time::format($publication->publishedAt),
					];
				}
			}
		}

		return $rows;
	}

	/**
	 * @return array<string, list<array<string, mixed>>>
	 * @param list<string> $omitted
	 */
	private function exportPds(array &$omitted): array
	{
		if ($this->pds === null) {
			foreach (['atproto_pds_identities', 'atproto_pds_keys', 'atproto_pds_records', 'atproto_pds_commits', 'atproto_pds_blobs', 'atproto_pds_blob_refs', 'atproto_pds_events', 'atproto_pds_sequences', 'atproto_pds_plc_operations', 'atproto_pds_blocks'] as $section) {
				$omitted[] = $section;
			}

			return [];
		}

		$identities = [];
		$keys = [];
		$records = [];
		$commits = [];
		$blobs = [];
		$blobRefs = [];
		$blocks = [];
		$plcOps = [];
		foreach ($this->pds->identities() as $identity) {
			$identities[] = [
				'local_user_id' => $identity->localUserId,
				'did' => $identity->did,
				'handle' => $identity->handle,
				'signing_key_id' => $identity->signingKeyId,
				'rotation_key_id' => $identity->rotationKeyId,
				'head_cid' => $identity->head?->toString(),
				'head_rev' => $identity->headRev,
				'seq' => $identity->seq,
				'created_at' => $identity->createdAt,
				'updated_at' => $identity->updatedAt,
			];
			foreach ($this->pds->keys($identity->did) as $key) {
				$keys[] = [
					'id' => $key->id,
					'local_user_id' => $key->localUserId,
					'did' => $key->did,
					'role' => $key->role,
					'sealed_private_key' => $key->sealedPrivateKey,
					'public_key' => $key->publicKeyPem,
					'public_key_multibase' => $key->publicKeyMultibase,
					'active' => $key->active,
					'created_at' => $key->createdAt,
					'retired_at' => $key->retiredAt,
				];
			}
			$recordsByKey = $this->pds->records($identity->did);
			foreach ($recordsByKey as $record) {
				$records[] = [
					'did' => $record->did,
					'collection' => $record->collection,
					'rkey' => $record->rkey,
					'cid' => $record->cid->toString(),
					'record_cbor' => base64_encode($record->cbor),
					'created_at' => $record->createdAt,
					'updated_at' => $record->updatedAt,
				];
			}
			foreach ($this->pds->commits($identity->did) as $commit) {
				$commits[] = [
					'did' => $commit->did,
					'cid' => $commit->cid->toString(),
					'seq' => $commit->seq,
					'rev' => $commit->rev,
					'data_cid' => $commit->dataCid->toString(),
					'prev_cid' => $commit->previousCid?->toString(),
					'signing_key_id' => $commit->signingKeyId,
					'commit_cbor' => base64_encode($commit->bytes),
					'created_at' => $commit->createdAt,
				];
			}
			foreach ($this->pds->blobs($identity->did) as $blob) {
				$blobs[] = [
					'did' => $blob->did,
					'cid' => $blob->cid,
					'mime_type' => $blob->mimeType,
					'size' => $blob->size,
					'created_at' => $blob->createdAt,
				];
			}
			$cursor = null;
			while (true) {
				$page = $this->pds->blobReferencePage($identity->did, 1000, $cursor);
				if ($page === []) {
					break;
				}
				foreach ($page as $reference) {
					$parts = explode('/', trim($reference->recordUri, '/'));
					// at://did/collection/rkey — parts[0] is 'at:', [1] did.
					$collection = $parts[2] ?? '';
					$rkey = $parts[3] ?? '';
					$record = $recordsByKey[$collection . '/' . $rkey] ?? null;
					if ($record !== null) {
						$blobRefs[] = [
							'did' => $identity->did,
							'cid' => $reference->cid,
							'collection' => $collection,
							'rkey' => $rkey,
							'record_uri' => $reference->recordUri,
							'record_cid' => $record->cid->toString(),
						];
					}
				}
				$last = $page[array_key_last($page)];
				$cursor = $last->cid;
				if (count($page) < 1000) {
					break;
				}
			}
			foreach ($this->pds->blocks($identity->did) as $cid => $bytes) {
				$blocks[] = [
					'did' => $identity->did,
					'cid' => $cid,
					'block_cbor' => base64_encode($bytes),
				];
			}
			foreach ($this->pds->plcOperations($identity->did) as $operation) {
				$plcOps[] = [
					'did' => $operation->did,
					'cid' => $operation->cid->toString(),
					'seq' => $operation->seq,
					'operation_cbor' => base64_encode($operation->bytes),
					'created_at' => $operation->createdAt,
				];
			}
		}

		$events = [];
		$cursor = 0;
		while (true) {
			$page = $this->pds->eventsAfter($cursor, 1000);
			if ($page === []) {
				break;
			}
			foreach ($page as $event) {
				$events[] = [
					'seq' => $event->seq,
					'did' => $event->did,
					'commit_cid' => $event->commitCid,
					'rev' => $event->rev,
					'since_rev' => $event->sinceRev,
					'ops' => $event->ops,
					'blocks' => base64_encode($event->blocks),
					'blobs' => $event->blobs,
					'created_at' => $event->createdAt,
				];
				$cursor = $event->seq;
			}
			if (count($page) < 1000) {
				break;
			}
		}

		return [
			'atproto_pds_identities' => $identities,
			'atproto_pds_keys' => $keys,
			'atproto_pds_records' => $records,
			'atproto_pds_commits' => $commits,
			'atproto_pds_blobs' => $blobs,
			'atproto_pds_blob_refs' => $blobRefs,
			'atproto_pds_events' => $events,
			'atproto_pds_sequences' => [[
				'name' => 'firehose',
				'value' => $this->pds->sequenceValue('firehose'),
			]],
			'atproto_pds_plc_operations' => $plcOps,
			'atproto_pds_blocks' => $blocks,
		];
	}

	/**
	 * @param list<string> $omitted
	 * @return list<array<string, mixed>>
	 */
	private function exportAtprotoRemoteRecords(array &$omitted): array
	{
		if ($this->atprotoInbound === null) {
			$omitted[] = 'atproto_remote_records';

			return [];
		}
		$rows = [];
		foreach ($this->atprotoSources as $source) {
			foreach ($this->atprotoInbound->recordsBySource($source) as $record) {
				$labels = [];
				foreach ($record->labels as $label) {
					$labels[] = [
						'value' => $label->value,
						'labeler_did' => $label->labelerDid,
						'subject' => $label->subject,
						'negated' => $label->negated,
						'expires_at' => $label->expiresAt === null ? null : Time::format($label->expiresAt),
					];
				}
				$rows[] = [
					'source' => $record->source,
					'did' => $record->did,
					'collection' => $record->collection,
					'rkey' => $record->rkey,
					'uri' => $record->uri,
					'cid' => $record->cid,
					'rev' => $record->rev,
					'sequence' => $record->sequence,
					'record' => $record->record,
					'deleted' => $record->deleted,
					'published_at' => $record->publishedAt === null ? null : Time::format($record->publishedAt),
					'received_at' => Time::format($record->receivedAt),
					'updated_at' => Time::format($record->updatedAt),
					'labels' => $labels,
				];
			}
		}

		return $rows;
	}

	/**
	 * @param list<string> $omitted
	 * @return list<array<string, mixed>>
	 */
	private function exportAtprotoRemoteAccounts(array &$omitted): array
	{
		if ($this->atprotoInbound === null) {
			$omitted[] = 'atproto_remote_accounts';

			return [];
		}
		$rows = [];
		foreach ($this->atprotoSources as $source) {
			foreach ($this->atprotoInbound->accountsBySource($source) as $account) {
				$rows[] = [
					'source' => $account->source,
					'did' => $account->did,
					'handle' => $account->handle,
					'status' => $account->status->value,
					'active' => $account->active,
					'updated_at' => Time::format($account->updatedAt),
				];
			}
		}

		return $rows;
	}

	/**
	 * Export the delivery queue through the importable-queue
	 * capability. Only jobs whose payload names a deliverable
	 * activity (type/id, inbox, key id) can be represented in the
	 * flattened v1 row shape; the full payload rides along so the
	 * importer restores the job exactly. Reservations do not
	 * survive the move: a reserved job exports as pending.
	 *
	 * @param list<string> $omitted
	 * @return list<array<string, mixed>>
	 */
	private function exportQueue(array &$omitted): array
	{
		if (!$this->queue instanceof ImportableJobQueue) {
			$omitted[] = 'queue';

			return [];
		}
		$rows = [];
		foreach ($this->queue->jobsForExport() as $entry) {
			$job = $entry['job'];
			$activity = $job->payload['activity'] ?? null;
			$activityId = is_array($activity) ? ($activity['id'] ?? null) : null;
			$activityType = is_array($activity) ? ($activity['type'] ?? null) : null;
			$inbox = $job->payload['inbox'] ?? null;
			$keyId = $job->payload['key_id'] ?? null;
			if (!is_string($activityId) || !is_string($activityType) || !is_string($inbox) || !is_string($keyId)) {
				continue;
			}
			$rows[] = [
				'id' => $job->id,
				'type' => $job->type,
				'activity_type' => $activityType,
				'activity_id' => $activityId,
				'inbox' => $inbox,
				'key_id' => $keyId,
				'available_at' => Time::format($job->availableAt),
				'attempts' => $job->attempts,
				'dead_at' => $entry['deadAt'] === null ? null : Time::format($entry['deadAt']),
				'payload' => $job->payload,
			];
		}

		return $rows;
	}

	/**
	 * @param list<string> $omitted
	 * @return list<array<string, mixed>>
	 */
	private function exportActivityLog(array &$omitted): array
	{
		if ($this->activityLog === null) {
			$omitted[] = 'activity_log';

			return [];
		}
		$rows = [];
		foreach ($this->activityLog->allClaims() as $claim) {
			$rows[] = [
				'activity_id' => $claim['activity_id'],
				'seen_at' => Time::format($claim['seen_at']),
			];
		}

		return $rows;
	}

	/**
	 * @param list<string> $omitted
	 * @return list<array<string, mixed>>
	 */
	private function exportRemotePosts(array &$omitted): array
	{
		if ($this->remotePosts === null) {
			$omitted[] = 'remote_posts';

			return [];
		}
		$posts = $this->remotePosts->allForExport();
		$activityIds = array_map(static fn ($post): string => $post->activityId, $posts);
		$attachmentIds = $activityIds === [] ? [] : $this->remotePosts->attachmentIdsFor($activityIds);
		$altTexts = $activityIds === [] ? [] : $this->remotePosts->attachmentAltTextsFor($activityIds);
		$mediaUrls = $activityIds === [] ? [] : $this->remotePosts->mediaUrlsFor($activityIds);

		$rows = [];
		foreach ($posts as $post) {
			$rows[] = [
				'activity_id' => $post->activityId,
				'object_id' => $post->objectId,
				'object_author_id' => $post->objectAuthorId,
				'actor_id' => $post->actorId,
				'kind' => $post->kind->value,
				'object_type' => $post->objectType->value,
				'metadata' => $post->metadata?->toArray(),
				'content' => $post->content,
				'content_warning' => $post->contentWarning,
				'published_at' => Time::format($post->publishedAt),
				'quoted_object_id' => $post->quotedObjectId,
				'in_reply_to_id' => $post->inReplyToId,
				'audience' => $post->audience?->value,
				'updated_at' => $post->updatedAt === null ? null : Time::format($post->updatedAt),
				'deleted_at' => $post->deletedAt === null ? null : Time::format($post->deletedAt),
				'reply_policy' => $post->replyPolicy?->toArray(),
				'hashtags' => $post->hashtags,
				'attachment_ids' => $attachmentIds[$post->activityId] ?? [],
				'attachment_alt_texts' => $altTexts[$post->activityId] ?? [],
				'media_urls' => $mediaUrls[$post->activityId] ?? [],
			];
		}

		return $rows;
	}

	/**
	 * @param list<string> $omitted
	 * @return array{polls: list<array<string, mixed>>, votes: list<array<string, mixed>>}
	 */
	private function exportRemotePolls(array &$omitted): array
	{
		if ($this->remotePolls === null) {
			$omitted[] = 'remote_polls';
			$omitted[] = 'remote_poll_votes';

			return ['polls' => [], 'votes' => []];
		}
		$polls = [];
		$votes = [];
		foreach ($this->remotePolls->allForExport() as $poll) {
			$row = $poll->toArray();
			$row['activity_id'] = $poll->activityId;
			$polls[] = $row;
			if ($this->remotePollVotes !== null) {
				foreach ($this->remotePollVotes->votesForExport($poll->objectId) as $vote) {
					$votes[] = $vote->toArray();
				}
			}
		}
		if ($this->remotePollVotes === null) {
			$omitted[] = 'remote_poll_votes';
		}

		return ['polls' => $polls, 'votes' => $votes];
	}

	/**
	 * @return list<array<string, mixed>>
	 * @param list<string> $omitted
	 */
	private function exportSyncCheckpoints(array &$omitted): array
	{
		if ($this->atprotoInbound === null) {
			return [];
		}
		$rows = [];
		foreach ($this->atprotoSources as $source) {
			$checkpoint = $this->atprotoInbound->checkpoint($source);
			if ($checkpoint !== null) {
				$rows[] = [
					'source' => $checkpoint->source,
					'cursor' => $checkpoint->cursor,
					'last_sequence' => $checkpoint->lastSequence,
					'last_event_at' => $checkpoint->lastEventAt === null ? null : Time::format($checkpoint->lastEventAt),
					'last_attempt_at' => Time::format($checkpoint->lastAttemptAt),
					'last_error' => $checkpoint->lastError,
					'stale' => $checkpoint->stale,
					'reconcile_required' => $checkpoint->reconcileRequired,
				];
			}
		}

		return $rows;
	}
}
