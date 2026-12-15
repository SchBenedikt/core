<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

use AlohaSocial\Core\Domain\Atproto\AtprotoIdentifiers;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Support\TextLength;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

use function array_is_list;
use function array_key_exists;
use function array_keys;
use function count;
use function gettype;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function ksort;
use function max;
use function mb_strlen;
use function parse_url;
use function preg_match;
use function range;
use function sort;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function substr;
use function substr_count;
use function trim;

/**
 * Read-only validator for the neutral JSON export of a migration cutover.
 *
 * It never reads a database and never writes anything. The host exports its
 * old identities and the rows that are about to be served by the core; this
 * class derives the core's identities from the target rows and compares them
 * with the old values.
 *
 * Export format (version 1):
 *
 * {
 *   "format": "alohasocial.migration-cutover",
 *   "version": 1,
 *   "instance_url": "https://social.example",
 *   "accounts": [{
 *     "legacy_user_id": "alice",
 *     "local_user_id": "alice",
 *     "actor_url": "https://social.example/@alice",
 *     "key_id": "https://social.example/@alice#main-key"
 *   }],
 *   "posts": [{
 *     "legacy_id": "post-1",
 *     "id": "post-1",
 *     "author_id": "alice",
 *     "content": "Hello",
 *     "content_warning": null,
 *     "visibility": "public",
 *     "published_at": "2026-11-11T10:00:00Z",
 *     "deleted_at": null,
 *     "note_url": "https://social.example/api/v1/posts/post-1",
 *     "create_id": "https://social.example/api/v1/posts/post-1/activity",
 *     "delete_id": "https://social.example/api/v1/posts/post-1/delete"
 *   }],
 *   "followers": [{
 *     "legacy_id": "follower-1",
 *     "id": "follower-1",
 *     "local_user_id": "alice",
 *     "actor_id": "https://remote.example/users/bob",
 *     "inbox_url": "https://remote.example/users/bob/inbox",
 *     "followed_at": "2026-11-11T10:00:00Z"
 *   }],
 *   "following": [{
 *     "legacy_id": "follow-1",
 *     "id": "follow-1",
 *     "local_user_id": "alice",
 *     "actor_id": "https://remote.example/users/bob",
 *     "inbox_url": "https://remote.example/users/bob/inbox",
 *     "followed_at": "2026-11-11T10:00:00Z",
 *     "follow_id": "https://social.example/api/v1/following/follow-1/follow",
 *     "undo_id": "https://social.example/api/v1/following/follow-1/follow/undo"
 *   }],
 *   "queue": [{
 *     "id": "job-1",
 *     "type": "federation.deliver",
 *     "activity_type": "Create",
 *     "activity_id": "https://social.example/api/v1/posts/post-1/activity",
 *     "inbox": "https://remote.example/users/bob/inbox",
 *     "key_id": "https://social.example/@alice#main-key",
 *     "available_at": "2026-11-11T10:00:00Z",
 *     "attempts": 0,
 *     "dead_at": null
 *   }],
 *   "activity_log": [{
 *     "activity_id": "https://remote.example/activities/1",
 *     "seen_at": "2026-11-11T10:00:00Z"
 *   }]
 * }
 *
 * For accounts, posts and following edges, `legacy_*` and `id` must describe
 * the same entity. The validator compares them explicitly and also derives the
 * expected ActivityPub ids from `id`; this is what makes a changed
 * `following.id` visible even when all URLs were regenerated from the new id.
 * Follower row ids are internal; only `followers[].id` is used for references,
 * so a host may assign new stable ids for them.
 *
 * Version 2 keeps every version-1 field and meaning and adds optional
 * per-feature sections for records that already exist in the source but had no
 * neutral export representation: `revisions`, `media`, `reactions`, `quotes`
 * and `counts`. A version-1 export validates exactly as before; a version-2
 * export additionally cross-checks revision histories against the live
 * revision, attachment links against the media rows, media checksums, reaction
 * identity keys and declared per-feature counts.
 *
 * Version 3 adds two more optional sections in the same additive style:
 * `boosts` (local Announce rows: activity id, local user, known post)
 * and `bookmarks` (private local-user-to-post pairs). Both cross-check
 * their user/post references against the exported accounts and posts
 * and reject duplicate pairs, so a cutover cannot silently lose or
 * double-apply reblogs and bookmarks. Version-2 exports validate
 * exactly as before.
 *
 * Version 6 adds `account_lists` with `account_list_members` and
 * `followed_hashtags`: list owners and hashtags are checked against
 * the exported accounts, list titles/policies and tag normalization
 * mirror the domain objects, and membership pairs must be unique,
 * so a cutover cannot silently drop or duplicate curation state.
 * Version-5 exports validate exactly as before.
 *
 * Version 7 adds `notifications`: recipient and (for local posts)
 * post references resolve against the export, the type/post
 * presence rules mirror the domain object (follows carry no post,
 * every other type does), and ids are unique — unread state and
 * held-request policy survive the move instead of resetting.
 * Version-6 exports validate exactly as before.
 *
 * Version 8 adds `scheduled_posts`: authors resolve against the
 * exported accounts, the reserved post id stays unique and out of
 * the published posts unless the schedule is published, and the
 * content/visibility/poll rules mirror the domain object, so a
 * queued publisher cannot lose or double-fire a schedule.
 * Version-7 exports validate exactly as before.
 *
 * Version 9 adds `stories` with `story_views`, `story_reactions`
 * and `story_replies`: local stories resolve their owner against
 * the exported accounts, object ids stay unique (they are the
 * stable federation identity behind incoming Deletes), expiry and
 * caption rules mirror the domain object, and audience rows pair
 * uniquely per schema. Tombstones are derived from deleted story
 * rows, so they need no section of their own. Version-8 exports
 * validate exactly as before.
 *
 * Version 10 adds `media_collections` with `media_collection_items`:
 * owners resolve against the exported accounts, audiences follow the
 * domain visibility rules, and items must reference the owner's own
 * exported posts with unique pairs and positions, so curation state
 * survives the move unchanged. Version-9 exports validate exactly
 * as before.
 *
 * Version 11 adds `keyword_filters`: owners resolve against the
 * exported accounts, and name/action/context/keyword rules mirror
 * the domain object (bounded counts, no repeated contexts or
 * normalized keywords, expiry strictly after creation), so
 * per-reader hiding and warning policy survives the move instead
 * of resetting. Version-10 exports validate exactly as before.
 *
 * Version 12 adds `account_moves`: event ids are unique, actor and
 * inbox URLs are bounded, direction/state are domain enum values,
 * and the processed-edge lists reference exported following and
 * follower rows — a resumed migration must neither lose nor
 * re-apply an edge. Version-11 exports validate exactly as before.
 *
 * Version 13 adds `reports`, `moderation_actions` and `held_posts`:
 * report status/decision combinations mirror the domain state
 * machine, actions reference exported reports, held posts resolve
 * their author and (once approved) their published post — the
 * moderation queue survives the move with its decisions intact.
 * Version-12 exports validate exactly as before.
 *
 * Version 14 adds `profile_metadata`: one profile per exported
 * account, with the domain object's name/summary bounds, absolute
 * http(s) avatar/header/attachment URLs and bounded profile
 * fields — identity presentation survives the move instead of
 * resetting to defaults. Version-13 exports validate exactly as
 * before.
 *
 * Version 15 adds `media_processing`: one post-upload pipeline
 * state per exported attachment (state enum, attempt count,
 * bounded error), so queued poster/HLS work resumes after the
 * move instead of silently resetting to ready. Version-14
 * exports validate exactly as before.
 *
 * Version 16 adds `recommendation_preferences`,
 * `recommendation_feedback` and `recommendation_signals`: owners
 * resolve against the exported accounts, interest/language lists
 * and feedback/signal kinds mirror the domain objects, pairs are
 * unique per schema, and signals require the exported behavioral
 * consent they were recorded under. Version-15 exports validate
 * exactly as before.
 *
 * Version 17 adds `atproto_publications`: local user and post
 * resolve against the export, the DID/URI/record-key triple must
 * agree with itself (the URI is the identity peers address), and
 * both schema uniqueness keys hold, so a cutover cannot strand a
 * published record under a colliding key. Version-16 exports
 * validate exactly as before.
 *
 * Version 18 adds `atproto_sync_checkpoints`,
 * `atproto_remote_records` and `atproto_remote_accounts`: source
 * cursors and sequences, record URIs that must equal their
 * DID/collection/rkey triple, tombstone bodies, and account
 * availability consistent with its status — relay/Jetstream
 * sync resumes after the move instead of replaying or skipping
 * history. Version-17 exports validate exactly as before.
 *
 * Version 19 adds the native PDS state: `atproto_pds_identities`,
 * `atproto_pds_keys`, `atproto_pds_records`, `atproto_pds_commits`,
 * `atproto_pds_blobs`, `atproto_pds_blob_refs`,
 * `atproto_pds_events`, `atproto_pds_sequences` and
 * `atproto_pds_plc_operations`. Identities resolve their local
 * user; keys/records/commits/blobs resolve their DID against the
 * exported identities, record and commit CIDs must be the
 * content hash of their exported bytes, commit chains must link,
 * and blob references must resolve to exported blobs and records
 * — a repository that cannot be re-served byte-identically after
 * the move fails here, not in production. The meta/backfill
 * markers are derived state and are not migrated. Version-18
 * exports validate exactly as before.
 *
 * Version 20 adds `atproto_pds_blocks`: every repository block's
 * CID must be the content hash of its exported bytes, so an
 * importer can recreate identities and replay commits from the
 * export alone. Version-19 exports validate exactly as before.
 *
 * Version 21 adds the optional full `payload` on `queue` rows: the
 * flattened v1 fields (activity type/id, inbox, key id) cannot
 * reconstruct a runnable delivery job, so an importer can only
 * restore queue rows that carry their payload. Version-20 exports
 * validate exactly as before.
 *
 * Version 22 completes the v2 import surface: revision rows may
 * carry `visibility`, `attachment_ids` and `language`, media rows
 * their `owner_id`, `thumbnail_key`, `width`, `height` and
 * `created_at`, quote rows their lifecycle `state`, and a new
 * `favourites` section records local favourites the v2 format
 * previously expressed only as inbound Likes. Version-21 exports
 * validate exactly as before.
 *
 * Version 23 relaxes one v2 rule: a media row's `post_id` may be
 * null for attachments that belong to no exported post (scheduled
 * posts and stories reference attachments directly). Version-22
 * exports validate exactly as before (null there still fails).
 *
 * Version 24 adds `remote_posts`: cached federated posts and
 * boosts with their typed metadata, reply policy, hashtags,
 * attachment links and advertised media URLs, so the cached
 * federation slice survives the move instead of being refetched
 * (or lost for peers that no longer answer). Version-23 exports
 * validate exactly as before.
 *
 * Version 25 adds `remote_polls` and `remote_poll_votes`: the
 * federated Questions and this instance's optimistic votes on
 * them, which the v24 remote-posts rows reference by object id
 * but never carried. Version-24 exports validate exactly as
 * before.
 *
 * Version 4 adds `polls` (one poll per known post, with the domain's
 * option-count/title/count rules) and `post_pins` (known user and
 * post per pin, explicit positions contiguous from one per user, so
 * the derived featured collection survives the move unchanged).
 * Version-3 exports validate exactly as before.
 *
 * Version 5 adds `blocks` and `mutes`: per-account rows whose
 * (user, actor) pair is the identity, so duplicates, unknown owners
 * and malformed actor URLs are cutover failures instead of silent
 * timeline-policy losses. Version-4 exports validate exactly as
 * before.
 *
 * Findings are categorized: a `fail` blocks the cutover, a `warn` records a
 * semantic difference the export cannot resolve (a dead-lettered job, media
 * without a checksum) without blocking. Version 1 never produces warnings.
 *
 * The feature-level inventory that says which source entity has which core
 * destination is {@see MigrationInventory}; a feature without a destination is
 * listed there as a gap instead of being silently dropped here.
 *
 * The human-readable format is documented in
 * {@see docs/guides/migration-from-nextcloud.md#export-format}.
 */
final class CutoverValidator
{
	public const FORMAT = 'alohasocial.migration-cutover';

	/** The oldest supported export version; its semantics never change. */
	public const VERSION = 1;

	/** @var list<int> */
	public const SUPPORTED_VERSIONS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25];

	private const ACTIVITY_TYPES = ['Create', 'Delete', 'Follow', 'Undo', 'Accept'];

	/**
	 * @throws InvalidMigrationDatasetException when the file cannot be read
	 */
	public function __invoke(string $path): MigrationReport
	{
		return $this->validateFile($path);
	}

	/**
	 * @throws InvalidMigrationDatasetException when the file cannot be read or parsed
	 */
	public function validateFile(string $path): MigrationReport
	{
		$json = @file_get_contents($path);
		if ($json === false) {
			throw new InvalidMigrationDatasetException('Cannot read migration export: ' . $path);
		}

		return $this->validateJson($json, $path);
	}

	/**
	 * @throws InvalidMigrationDatasetException when the JSON or its structure is invalid
	 */
	public function validateJson(string $json, string $source = '<memory>'): MigrationReport
	{
		try {
			$dataset = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException $exception) {
			throw new InvalidMigrationDatasetException('Invalid JSON: ' . $exception->getMessage(), 0, $exception);
		}

		if (!is_array($dataset) || array_is_list($dataset)) {
			throw new InvalidMigrationDatasetException('The migration export must be a JSON object.');
		}

		if (($dataset['format'] ?? null) !== self::FORMAT) {
			throw new InvalidMigrationDatasetException(
				'Unsupported format; expected "' . self::FORMAT . '".',
			);
		}

		$version = $dataset['version'] ?? null;
		if (!is_int($version) || !in_array($version, self::SUPPORTED_VERSIONS, true)) {
			throw new InvalidMigrationDatasetException(
				'Unsupported version; expected one of ' . implode(', ', self::SUPPORTED_VERSIONS) . '.',
			);
		}

		$instanceUrl = $this->requiredString($dataset, 'instance_url', 'dataset');
		if (!$this->isHttpUrl($instanceUrl)) {
			throw new InvalidMigrationDatasetException(
				'dataset.instance_url: expected an absolute http(s) URL.',
			);
		}

		try {
			$baseUrl = (new ActivityFactory(new ArrayConfig([
				'social' => [ActivityFactory::CONFIG_URL => $instanceUrl],
			])))->baseUrl();
		} catch (ConfigurationException $exception) {
			throw new InvalidMigrationDatasetException(
				'dataset.instance_url: ' . $exception->getMessage(),
				0,
				$exception,
			);
		}

		$activities = new ActivityFactory(new ArrayConfig([
			'social' => [ActivityFactory::CONFIG_URL => $baseUrl],
		]));

		/** @var list<MigrationViolation> $violations */
		$violations = [];
		/** @var array<string, string> $accountKeys */
		$accountKeys = [];
		/** @var array<string, true> $postIds */
		$postIds = [];
		/** @var array<string, string> $createIds */
		$createIds = [];
		/** @var array<string, string> $deleteIds */
		$deleteIds = [];
		/** @var array<string, true> $followerIds */
		$followerIds = [];
		/** @var array<string, true> $followerPairs */
		$followerPairs = [];
		/** @var array<string, true> $followingIds */
		$followingIds = [];
		/** @var array<string, true> $followingPairs */
		$followingPairs = [];
		/** @var array<string, string> $followIds */
		$followIds = [];
		/** @var array<string, string> $undoIds */
		$undoIds = [];
		/** @var array<string, true> $queueIds */
		$queueIds = [];
		/** @var array<string, true> $activityIds */
		$activityIds = [];
		/** @var array<string, array{record: string, revision: ?int, attachment_ids: list<string>}> $postMeta */
		$postMeta = [];

		foreach ($this->records($dataset, 'accounts') as $index => $entry) {
			$this->validateAccount(
				$activities,
				$this->record($entry, 'accounts[' . $index . ']'),
				'accounts[' . $index . ']',
				$violations,
				$accountKeys,
			);
		}

		foreach ($this->records($dataset, 'posts') as $index => $entry) {
			$this->validatePost(
				$activities,
				$this->record($entry, 'posts[' . $index . ']'),
				'posts[' . $index . ']',
				$violations,
				$accountKeys,
				$postIds,
				$createIds,
				$deleteIds,
				$postMeta,
			);
		}

		foreach ($this->records($dataset, 'followers') as $index => $entry) {
			$this->validateFollower(
				$this->record($entry, 'followers[' . $index . ']'),
				'followers[' . $index . ']',
				$violations,
				$accountKeys,
				$followerIds,
				$followerPairs,
			);
		}

		foreach ($this->records($dataset, 'following') as $index => $entry) {
			$this->validateFollowing(
				$activities,
				$this->record($entry, 'following[' . $index . ']'),
				'following[' . $index . ']',
				$violations,
				$accountKeys,
				$followingIds,
				$followingPairs,
				$followIds,
				$undoIds,
			);
		}

		foreach ($this->records($dataset, 'queue') as $index => $entry) {
			$this->validateQueue(
				$this->record($entry, 'queue[' . $index . ']'),
				'queue[' . $index . ']',
				$violations,
				$accountKeys,
				$queueIds,
				$createIds,
				$deleteIds,
				$followIds,
				$undoIds,
				$version >= 2,
			);
		}

		foreach ($this->records($dataset, 'activity_log') as $index => $entry) {
			$this->validateActivityLog(
				$this->record($entry, 'activity_log[' . $index . ']'),
				'activity_log[' . $index . ']',
				$violations,
				$activityIds,
			);
		}

		if ($version >= 2) {
			$counts = [
				'accounts' => count($this->records($dataset, 'accounts')),
				'posts' => count($this->records($dataset, 'posts')),
				'followers' => count($this->records($dataset, 'followers')),
				'following' => count($this->records($dataset, 'following')),
				'queue' => count($this->records($dataset, 'queue')),
				'activity_log' => count($this->records($dataset, 'activity_log')),
				];
			$this->validateVersionTwo($dataset, $violations, $postIds, $postMeta, $counts, $version >= 23);

			if ($version >= 3) {
				$this->validateVersionThree($dataset, $violations, $postIds, $accountKeys, $counts);
			}

			if ($version >= 4) {
				$this->validateVersionFour($dataset, $violations, $postIds, $accountKeys, $counts);
			}

			if ($version >= 5) {
				$this->validateVersionFive($dataset, $violations, $accountKeys, $counts);
			}

			if ($version >= 6) {
				$this->validateVersionSix($dataset, $violations, $accountKeys, $counts);
			}

			if ($version >= 7) {
				$this->validateVersionSeven($dataset, $violations, $postIds, $accountKeys, $counts);
			}

			if ($version >= 8) {
				$this->validateVersionEight($dataset, $violations, $postIds, $accountKeys, $counts);
			}

			if ($version >= 9) {
				$this->validateVersionNine($dataset, $violations, $accountKeys, $counts);
			}

			if ($version >= 10) {
				$this->validateVersionTen($dataset, $violations, $postIds, $accountKeys, $counts);
			}

			if ($version >= 11) {
				$this->validateVersionEleven($dataset, $violations, $accountKeys, $counts);
			}

			if ($version >= 12) {
				$this->validateVersionTwelve($dataset, $violations, $counts);
			}

			if ($version >= 13) {
				$this->validateVersionThirteen($dataset, $violations, $postIds, $accountKeys, $counts);
			}

			if ($version >= 14) {
				$this->validateVersionFourteen($dataset, $violations, $accountKeys, $counts);
			}

			if ($version >= 15) {
				$this->validateVersionFifteen($dataset, $violations, $counts);
			}

			if ($version >= 16) {
				$this->validateVersionSixteen($dataset, $violations, $accountKeys, $counts);
			}

			if ($version >= 17) {
				$this->validateVersionSeventeen($dataset, $violations, $postIds, $accountKeys, $counts);
			}

			if ($version >= 18) {
				$this->validateVersionEighteen($dataset, $violations, $counts);
			}

			if ($version >= 19) {
				$this->validateVersionNineteen($dataset, $violations, $accountKeys, $counts);
			}

			if ($version >= 20) {
				$this->validateVersionTwenty($dataset, $violations, $counts);
			}

			if ($version >= 21) {
				$this->validateVersionTwentyOne($dataset, $violations);
			}

			if ($version >= 22) {
				$this->validateVersionTwentyTwo($dataset, $violations, $postIds, $accountKeys, $counts);
			}

			if ($version >= 24) {
				$this->validateVersionTwentyFour($dataset, $violations, $counts);
			}

			if ($version >= 25) {
				$this->validateVersionTwentyFive($dataset, $violations, $accountKeys, $counts);
			}

			$this->validateCounts($dataset, $violations, $counts);
		}

		return new MigrationReport($source, $violations);
	}

	/**
	 * @param array<string, mixed>  $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 */
	private function validateAccount(
		ActivityFactory $activities,
		array $row,
		string $record,
		array &$violations,
		array &$accountKeys,
	): void {
		$legacyId = $this->requiredString($row, 'legacy_user_id', $record);
		$localId = $this->requiredString($row, 'local_user_id', $record);
		$actorUrl = $this->requiredString($row, 'actor_url', $record);
		$keyId = $this->requiredString($row, 'key_id', $record);

		$this->checkLength($record, 'local_user_id', $localId, 255, $violations);
		$this->checkLength($record, 'actor_url', $actorUrl, 512, $violations);
		$this->checkLength($record, 'key_id', $keyId, 512, $violations);

		if ($legacyId !== $localId) {
			$violations[] = new MigrationViolation(
				$record,
				'local_user_id',
				'The local user id changed; actor URLs are derived from it.',
				$legacyId,
				$localId,
			);
		}

		if (array_key_exists($localId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'local_user_id',
				'Duplicate local user id in the export.',
				null,
				$localId,
			);
		}

		$this->compare(
			$record,
			'actor_url',
			'Actor URL does not match the identity derived from the instance and user id.',
			$activities->actorId($localId),
			$actorUrl,
			$violations,
		);
		$this->compare(
			$record,
			'key_id',
			'Key id does not match the actor key id.',
			$activities->keyId($localId),
			$keyId,
			$violations,
		);

		$accountKeys[$localId] = $keyId;
	}

	/**
	 * @param array<string, mixed>  $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true>   $postIds
	 * @param array<string, string> $createIds
	 * @param array<string, string> $deleteIds
	 * @param array<string, array{record: string, revision: ?int, attachment_ids: list<string>}> $postMeta
	 */
	private function validatePost(
		ActivityFactory $activities,
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$postIds,
		array &$createIds,
		array &$deleteIds,
		array &$postMeta,
	): void {
		$legacyId = $this->requiredString($row, 'legacy_id', $record);
		$id = $this->requiredString($row, 'id', $record);
		$authorId = $this->requiredString($row, 'author_id', $record);
		$content = $this->stringValue($row, 'content', $record);
		$contentWarning = $this->nullableString($row, 'content_warning', $record);
		$visibilityValue = $this->requiredString($row, 'visibility', $record);
		$publishedValue = $this->requiredString($row, 'published_at', $record);
		$deletedValue = $this->nullableString($row, 'deleted_at', $record);
		$noteUrl = $this->requiredString($row, 'note_url', $record);
		$createId = $this->requiredString($row, 'create_id', $record);
		$deleteId = $this->requiredString($row, 'delete_id', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'note_url', $noteUrl, 1024, $violations);
		$this->checkLength($record, 'create_id', $createId, 1024, $violations);
		$this->checkLength($record, 'delete_id', $deleteId, 1024, $violations);

		if ($legacyId !== $id) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'The post id changed; note and activity ids are derived from it.',
				$legacyId,
				$id,
			);
		}

		if (array_key_exists($id, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate post id in the export.',
				null,
				$id,
			);
		}

		if (!array_key_exists($authorId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'author_id',
				'Post points at an account that is not in the export.',
				'a known local_user_id',
				$authorId,
			);
		}

		try {
			$visibility = Visibility::fromString($visibilityValue);
		} catch (InvalidArgumentException $exception) {
			$violations[] = new MigrationViolation(
				$record,
				'visibility',
				$exception->getMessage(),
				null,
				$visibilityValue,
			);

			return;
		}

		$publishedAt = $this->timestamp($publishedValue, $record, 'published_at', $violations);
		if ($publishedAt === null) {
			return;
		}

		$deletedAt = null;
		if ($deletedValue !== null) {
			$deletedAt = $this->timestamp($deletedValue, $record, 'deleted_at', $violations);
			if ($deletedAt === null) {
				return;
			}
		}

		$post = new Post(
			id: $id,
			authorId: $authorId,
			content: $content,
			visibility: $visibility,
			publishedAt: $publishedAt,
			contentWarning: $contentWarning,
			deletedAt: $deletedAt,
		);

		$this->compare(
			$record,
			'note_url',
			'Post URL does not match the URL derived from the post id.',
			$activities->noteId($post),
			$noteUrl,
			$violations,
		);
		$this->compare(
			$record,
			'create_id',
			'Create activity id does not match the post URL.',
			$activities->createNote($post)['id'],
			$createId,
			$violations,
		);
		$this->compare(
			$record,
			'delete_id',
			'Delete activity id does not match the post URL.',
			$activities->deleteNote($post, $deletedAt ?? $publishedAt)['id'],
			$deleteId,
			$violations,
		);

		$postIds[$id] = true;
		$postMeta[$id] = [
			'record' => $record,
			'revision' => $this->postRevision($row, $record, $violations),
			'attachment_ids' => $this->attachmentIds($row, $record, $violations),
		];
		$createIds[$createId] = $id;
		$deleteIds[$deleteId] = $id;
	}

	/**
	 * @param array<string, mixed>  $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true>   $followerIds
	 * @param array<string, true>   $followerPairs
	 */
	private function validateFollower(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$followerIds,
		array &$followerPairs,
	): void {
		// Follower row ids are internal: no federation identity is derived from
		// them, so a host may choose new stable ids. `legacy_id` stays in the
		// export for traceability and schema compatibility, not as an identity
		// assertion.
		$this->requiredString($row, 'legacy_id', $record);
		$id = $this->requiredString($row, 'id', $record);
		$localUserId = $this->requiredString($row, 'local_user_id', $record);
		$actorId = $this->requiredString($row, 'actor_id', $record);
		$inboxUrl = $this->requiredString($row, 'inbox_url', $record);
		$followedValue = $this->requiredString($row, 'followed_at', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'actor_id', $actorId, 255, $violations);
		$this->checkLength($record, 'inbox_url', $inboxUrl, 512, $violations);

		if (array_key_exists($id, $followerIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate follower row id in the export.',
				null,
				$id,
			);
		}

		if (!array_key_exists($localUserId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'local_user_id',
				'Follower points at an account that is not in the export.',
				'a known local_user_id',
				$localUserId,
			);
		}

		$this->requireHttpUrl($record, 'actor_id', $actorId, $violations);
		$this->requireHttpUrl($record, 'inbox_url', $inboxUrl, $violations);
		$this->timestamp($followedValue, $record, 'followed_at', $violations);

		$pair = $localUserId . "\0" . $actorId;
		if (array_key_exists($pair, $followerPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'actor_id',
				'Duplicate (local_user_id, actor_id) follower pair in the export.',
				null,
				$actorId,
			);
		}

		$followerIds[$id] = true;
		$followerPairs[$pair] = true;
	}

	/**
	 * @param array<string, mixed>  $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true>   $followingIds
	 * @param array<string, true>   $followingPairs
	 * @param array<string, string> $followIds
	 * @param array<string, string> $undoIds
	 */
	private function validateFollowing(
		ActivityFactory $activities,
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$followingIds,
		array &$followingPairs,
		array &$followIds,
		array &$undoIds,
	): void {
		$legacyId = $this->requiredString($row, 'legacy_id', $record);
		$id = $this->requiredString($row, 'id', $record);
		$localUserId = $this->requiredString($row, 'local_user_id', $record);
		$actorId = $this->requiredString($row, 'actor_id', $record);
		$inboxUrl = $this->requiredString($row, 'inbox_url', $record);
		$followedValue = $this->requiredString($row, 'followed_at', $record);
		$followId = $this->requiredString($row, 'follow_id', $record);
		$undoId = $this->requiredString($row, 'undo_id', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'actor_id', $actorId, 255, $violations);
		$this->checkLength($record, 'inbox_url', $inboxUrl, 512, $violations);
		$this->checkLength($record, 'follow_id', $followId, 1024, $violations);
		$this->checkLength($record, 'undo_id', $undoId, 1024, $violations);

		if ($legacyId !== $id) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'The outgoing follow row id changed; a later Undo will not match the accepted Follow.',
				$legacyId,
				$id,
			);
		}

		if (array_key_exists($id, $followingIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate outgoing follow row id in the export.',
				null,
				$id,
			);
		}

		if (!array_key_exists($localUserId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'local_user_id',
				'Following edge points at an account that is not in the export.',
				'a known local_user_id',
				$localUserId,
			);
		}

		$this->requireHttpUrl($record, 'actor_id', $actorId, $violations);
		$this->requireHttpUrl($record, 'inbox_url', $inboxUrl, $violations);
		$followedAt = $this->timestamp($followedValue, $record, 'followed_at', $violations);
		if ($followedAt === null) {
			return;
		}

		$followed = new FollowedActor(
			id: $id,
			localUserId: $localUserId,
			actorId: $actorId,
			inboxUrl: $inboxUrl,
			followedAt: $followedAt,
		);

		$this->compare(
			$record,
			'follow_id',
			'Follow activity id does not match the following row id.',
			$activities->followId($followed->id),
			$followId,
			$violations,
		);
		$this->compare(
			$record,
			'undo_id',
			'Undo activity id does not match the following row id.',
			$activities->undoFollow($localUserId, $followed)['id'],
			$undoId,
			$violations,
		);

		$pair = $localUserId . "\0" . $actorId;
		if (array_key_exists($pair, $followingPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'actor_id',
				'Duplicate (local_user_id, actor_id) following pair in the export.',
				null,
				$actorId,
			);
		}

		$followingIds[$id] = true;
		$followingPairs[$pair] = true;
		$followIds[$followId] = $id;
		$undoIds[$undoId] = $id;
	}

	/**
	 * @param array<string, mixed>  $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true>   $queueIds
	 * @param array<string, string> $createIds
	 * @param array<string, string> $deleteIds
	 * @param array<string, string> $followIds
	 * @param array<string, string> $undoIds
	 * @param bool $warnOnDeadJob whether version-2 semantics may add warnings
	 */
	private function validateQueue(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$queueIds,
		array $createIds,
		array $deleteIds,
		array $followIds,
		array 		$undoIds,
		bool $warnOnDeadJob = false,
	): void {
		$id = $this->requiredString($row, 'id', $record);
		$type = $this->requiredString($row, 'type', $record);
		$activityType = $this->requiredString($row, 'activity_type', $record);
		$activityId = $this->requiredString($row, 'activity_id', $record);
		$inbox = $this->requiredString($row, 'inbox', $record);
		$keyId = $this->requiredString($row, 'key_id', $record);
		$availableValue = $this->requiredString($row, 'available_at', $record);
		$attempts = $this->requiredInt($row, 'attempts', $record);
		$deadValue = $this->nullableString($row, 'dead_at', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'activity_id', $activityId, 1024, $violations);
		$this->checkLength($record, 'inbox', $inbox, 512, $violations);
		$this->checkLength($record, 'key_id', $keyId, 512, $violations);

		if (array_key_exists($id, $queueIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate queue job id in the export.',
				null,
				$id,
			);
		}

		if ($type !== JobType::FEDERATION_DELIVER) {
			$violations[] = new MigrationViolation(
				$record,
				'type',
				'Queue job type is not handled by the core.',
				JobType::FEDERATION_DELIVER,
				$type,
			);
		}

		$this->requireHttpUrl($record, 'inbox', $inbox, $violations);
		$this->requireHttpUrl($record, 'key_id', $keyId, $violations);

		if (!in_array($keyId, $accountKeys, true)) {
			$violations[] = new MigrationViolation(
				$record,
				'key_id',
				'Queue job points at a key id that is not in the export.',
				'an exported account key_id',
				$keyId,
			);
		}

		$this->timestamp($availableValue, $record, 'available_at', $violations);
		if ($deadValue !== null) {
			$this->timestamp($deadValue, $record, 'dead_at', $violations);

			if ($warnOnDeadJob) {
				$violations[] = new MigrationViolation(
					$record,
					'dead_at',
					'The job is dead-lettered; the cutover will not retry it and the peer never received it.',
					'a live job, or an explicit decision to abandon this delivery',
					$deadValue,
					MigrationViolation::WARN,
				);
			}
		}

		if ($attempts < 0) {
			$violations[] = new MigrationViolation(
				$record,
				'attempts',
				'Queue attempts cannot be negative.',
				0,
				$attempts,
			);
		}

		$queueIds[$id] = true;

		if (!in_array($activityType, self::ACTIVITY_TYPES, true)) {
			$violations[] = new MigrationViolation(
				$record,
				'activity_type',
				'Queue job has an unsupported activity type.',
				implode(', ', self::ACTIVITY_TYPES),
				$activityType,
			);

			return;
		}

		$knownIds = match ($activityType) {
			'Create' => $createIds,
			'Delete' => $deleteIds,
			'Follow' => $followIds,
			'Undo' => $undoIds,
			'Accept' => null,
		};

		if ($knownIds !== null && !array_key_exists($activityId, $knownIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'activity_id',
				'Queue job activity id does not belong to an exported post or following edge.',
				'a known ' . $activityType . ' activity id',
				$activityId,
			);
		}
	}

	/**
	 * @param array<string, mixed>     $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true>      $activityIds
	 */
	private function validateActivityLog(
		array $row,
		string $record,
		array &$violations,
		array &$activityIds,
	): void {
		$activityId = $this->requiredString($row, 'activity_id', $record);
		$seenValue = $this->requiredString($row, 'seen_at', $record);

		$this->checkLength($record, 'activity_id', $activityId, 512, $violations);

		if (array_key_exists($activityId, $activityIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'activity_id',
				'Duplicate activity log id in the export.',
				null,
				$activityId,
			);
		}

		$this->timestamp($seenValue, $record, 'seen_at', $violations);
		$activityIds[$activityId] = true;
	}

	/**
	 * The optional version-2 sections.
	 *
	 * They are optional so a host can adopt them per feature; whatever is
	 * present is cross-checked, and a declared count is only compared when the
	 * matching section exists. Nothing here changes a version-1 result.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, array{record: string, revision: ?int, attachment_ids: list<string>}> $postMeta
	 * @param array<string, int> $counts accumulated declared-count actuals, extended in place
	 */
	private function validateVersionTwo(
		array $dataset,
		array &$violations,
		array $postIds,
		array $postMeta,
		array &$counts,
		bool $mediaPostOptional = false,
	): void {
		/** @var array<string, array<int, string>> $revisionsByPost */
		$revisionsByPost = [];
		$revisionRows = 0;
		foreach ($this->optionalRecords($dataset, 'revisions') as $index => $entry) {
			$revisionRows++;
			$this->validateRevision(
				$this->record($entry, 'revisions[' . $index . ']'),
				'revisions[' . $index . ']',
				$violations,
				$postIds,
				$revisionsByPost,
			);
		}

		/** @var array<string, ?string> $mediaIds attachment id => owning post id (null when post-less, v23) */
		$mediaIds = [];
		$mediaRows = 0;
		foreach ($this->optionalRecords($dataset, 'media') as $index => $entry) {
			$mediaRows++;
			$this->validateMedia(
				$this->record($entry, 'media[' . $index . ']'),
				'media[' . $index . ']',
				$violations,
				$postIds,
				$mediaIds,
				$mediaPostOptional,
			);
		}

		/** @var array<string, true> $reactionIds */
		$reactionIds = [];
		/** @var array<string, true> $reactionKeys */
		$reactionKeys = [];
		$reactionRows = 0;
		foreach ($this->optionalRecords($dataset, 'reactions') as $index => $entry) {
			$reactionRows++;
			$this->validateReaction(
				$this->record($entry, 'reactions[' . $index . ']'),
				'reactions[' . $index . ']',
				$violations,
				$reactionIds,
				$reactionKeys,
			);
		}

		/** @var array<string, true> $quotedPosts */
		$quotedPosts = [];
		$quoteRows = 0;
		foreach ($this->optionalRecords($dataset, 'quotes') as $index => $entry) {
			$quoteRows++;
			$this->validateQuote(
				$this->record($entry, 'quotes[' . $index . ']'),
				'quotes[' . $index . ']',
				$violations,
				$postIds,
				$quotedPosts,
			);
		}

		$this->validateRevisionBaselines($postMeta, $revisionsByPost, $violations);
		$this->validateMediaBaselines($postMeta, $mediaIds, $violations);

		$counts['revisions'] = $revisionRows;
		$counts['media'] = $mediaRows;
		$counts['reactions'] = $reactionRows;
		$counts['quotes'] = $quoteRows;
	}

	/**
	 * The live revision of a post, when the export declares one.
	 *
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 */
	private function postRevision(array $row, string $record, array &$violations): ?int
	{
		if (!array_key_exists('revision', $row) || $row['revision'] === null) {
			return null;
		}

		$value = $row['revision'];
		if (!is_int($value) || $value < 1) {
			$violations[] = new MigrationViolation(
				$record,
				'revision',
				'A live revision must be an integer starting at one.',
				'>= 1',
				$value,
			);

			return null;
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 *
	 * @return list<string>
	 */
	private function attachmentIds(array $row, string $record, array &$violations): array
	{
		if (!array_key_exists('attachment_ids', $row) || $row['attachment_ids'] === null) {
			return [];
		}

		$value = $row['attachment_ids'];
		if (!is_array($value) || !array_is_list($value)) {
			$violations[] = new MigrationViolation(
				$record,
				'attachment_ids',
				'Attachment ids must be a JSON array of strings.',
				'list of attachment ids',
				$value,
			);

			return [];
		}

		$ids = [];
		foreach ($value as $id) {
			if (!is_string($id) || trim($id) === '') {
				$violations[] = new MigrationViolation(
					$record,
					'attachment_ids',
					'Attachment ids must be non-empty strings.',
					'non-empty string',
					$id,
				);
				continue;
			}

			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, array<int, string>> $revisionsByPost
	 */
	private function validateRevision(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array &$revisionsByPost,
	): void {
		$postId = $this->requiredString($row, 'post_id', $record);
		$revision = $this->requiredInt($row, 'revision', $record);
		$content = $this->stringValue($row, 'content', $record);
		$warning = $this->nullableString($row, 'content_warning', $record);
		$editedValue = $this->requiredString($row, 'edited_at', $record);

		if (!array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Revision points at a post that is not in the export.',
				'a known post id',
				$postId,
			);
		}

		if ($revision < 1) {
			$violations[] = new MigrationViolation(
				$record,
				'revision',
				'A stored revision number starts at one.',
				'>= 1',
				$revision,
			);
		} elseif (array_key_exists($revision, $revisionsByPost[$postId] ?? [])) {
			$violations[] = new MigrationViolation(
				$record,
				'revision',
				'Duplicate revision number for this post.',
				'a revision number that is not stored yet',
				$revision,
			);
		} else {
			$revisionsByPost[$postId][$revision] = trim($editedValue);
		}

		if (trim($content) === '') {
			$violations[] = new MigrationViolation(
				$record,
				'content',
				'A superseded version with empty content could not have been created.',
				'non-empty content',
				$content,
			);
		}

		if ($warning !== null && mb_strlen($warning) > 200) {
			$violations[] = new MigrationViolation(
				$record,
				'content_warning',
				'A content warning may be at most 200 characters long.',
				'<= 200 characters',
				mb_strlen($warning) . ' characters',
			);
		}

		$this->timestamp($editedValue, $record, 'edited_at', $violations);
	}

	/**
	 * Version 3 sections: boosts and bookmarks. Both are local-user rows
	 * referencing exported posts, so every reference must resolve and the
	 * (user, post) pair must be unique — a duplicate pair would double
	 * the count a cutover publishes, a dangling reference would lose it.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionThree(
		array $dataset,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$counts,
	): void {
		/** @var array<string, true> $boostIds */
		$boostIds = [];
		/** @var array<string, true> $boostPairs */
		$boostPairs = [];
		$boostRows = 0;
		foreach ($this->optionalRecords($dataset, 'boosts') as $index => $entry) {
			$boostRows++;
			$this->validateBoost(
				$this->record($entry, 'boosts[' . $index . ']'),
				'boosts[' . $index . ']',
				$violations,
				$postIds,
				$accountKeys,
				$boostIds,
				$boostPairs,
			);
		}

		/** @var array<string, true> $bookmarkPairs */
		$bookmarkPairs = [];
		$bookmarkRows = 0;
		foreach ($this->optionalRecords($dataset, 'bookmarks') as $index => $entry) {
			$bookmarkRows++;
			$this->validateBookmark(
				$this->record($entry, 'bookmarks[' . $index . ']'),
				'bookmarks[' . $index . ']',
				$violations,
				$postIds,
				$accountKeys,
				$bookmarkPairs,
			);
		}

		$counts['boosts'] = $boostRows;
		$counts['bookmarks'] = $bookmarkRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $boostIds
	 * @param array<string, true> $boostPairs
	 */
	private function validateBoost(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$boostIds,
		array &$boostPairs,
	): void {
		$id = $this->requiredString($row, 'id', $record);
		$userId = $this->requiredString($row, 'user_id', $record);
		$postId = $this->requiredString($row, 'post_id', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'id', $id, 512, $violations);
		$this->requireHttpUrl($record, 'id', $id, $violations);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Boost points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}

		if (!array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Boost points at a post that is not in the export.',
				'a known post id',
				$postId,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		if (array_key_exists($id, $boostIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate boost activity id in the export.',
				'unique boost id',
				$id,
			);
		}

		$pair = $userId . "\\0" . $postId;
		if (array_key_exists($pair, $boostPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'The same account already boosts this post in the export.',
				'one boost per account and post',
				$userId . ' -> ' . $postId,
			);
		}

		$boostIds[$id] = true;
		$boostPairs[$pair] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $bookmarkPairs
	 */
	private function validateBookmark(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$bookmarkPairs,
	): void {
		$userId = $this->requiredString($row, 'user_id', $record);
		$postId = $this->requiredString($row, 'post_id', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'user_id', $userId, 255, $violations);
		$this->checkLength($record, 'post_id', $postId, 64, $violations);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Bookmark points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}

		if (!array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Bookmark points at a post that is not in the export.',
				'a known post id',
				$postId,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		$pair = $userId . "\\0" . $postId;
		if (array_key_exists($pair, $bookmarkPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'The same account already bookmarks this post in the export.',
				'one bookmark per account and post',
				$userId . ' -> ' . $postId,
			);
		}

		$bookmarkPairs[$pair] = true;
	}

	/**
	 * Version 4 sections: polls and profile pins. A poll belongs to one
	 * exported post and must satisfy the domain rules the Poll value
	 * object enforces (2-4 titled options, non-negative counts, voters
	 * never exceeding votes). A pin belongs to one exported account and
	 * post; per user the positions must be exactly 1..n so the derived
	 * featured collection keeps its order across the cutover.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionFour(
		array $dataset,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, true> $polledPosts */
		$polledPosts = [];
		$pollRows = 0;
		foreach ($this->optionalRecords($dataset, 'polls') as $index => $entry) {
			$pollRows++;
			$this->validatePoll(
				$this->record($entry, 'polls[' . $index . ']'),
				'polls[' . $index . ']',
				$violations,
				$postIds,
				$polledPosts,
			);
		}

		/** @var array<string, true> $pinPairs */
		$pinPairs = [];
		/** @var array<string, list<int>> $positionsByUser */
		$positionsByUser = [];
		$pinRows = 0;
		foreach ($this->optionalRecords($dataset, 'post_pins') as $index => $entry) {
			$pinRows++;
			$this->validatePostPin(
				$this->record($entry, 'post_pins[' . $index . ']'),
				'post_pins[' . $index . ']',
				$violations,
				$postIds,
				$accountKeys,
				$pinPairs,
				$positionsByUser,
			);
		}

		$this->validatePinBaselines($positionsByUser, $violations);

		$counts['polls'] = $pollRows;
		$counts['post_pins'] = $pinRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, true> $polledPosts
	 */
	private function validatePoll(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array &$polledPosts,
	): void
	{
		$postId = $this->requiredString($row, 'post_id', $record);
		$options = $row['options'] ?? null;
		$multiple = $row['multiple'] ?? null;
		$hideTotals = $row['hide_totals'] ?? null;
		$expiresValue = $this->requiredString($row, 'expires_at', $record);
		$votesCount = $this->requiredInt($row, 'votes_count', $record);
		$votersCount = $this->requiredInt($row, 'voters_count', $record);

		if (!array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Poll points at a post that is not in the export.',
				'a known post id',
				$postId,
			);
		}

		if (array_key_exists($postId, $polledPosts)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'A post can have at most one poll in the export.',
				'one poll per post',
				$postId,
			);
		}
		$polledPosts[$postId] = true;

		$optionVotes = 0;
		if (!is_array($options) || !array_is_list($options)) {
			$violations[] = new MigrationViolation(
				$record,
				'options',
				'Poll options must be a list.',
				'a list of options',
				is_array($options) ? 'not a list' : gettype($options),
			);
		} else {
			$optionCount = count($options);
			if ($optionCount < 2 || $optionCount > 4) {
				$violations[] = new MigrationViolation(
					$record,
					'options',
					'A poll needs between 2 and 4 options.',
					'2..4 options',
					$optionCount . ' options',
				);
			}
			foreach ($options as $optionIndex => $optionEntry) {
				$optionRecord = $record . '.options[' . $optionIndex . ']';
				$optionRow = $this->record($optionEntry, $optionRecord);
				$title = trim($this->stringValue($optionRow, 'title', $optionRecord));
				if ($title === '') {
					$violations[] = new MigrationViolation(
						$optionRecord,
						'title',
						'A poll option needs a title.',
						'a non-empty title',
						$title,
					);
				} elseif (mb_strlen($title) > 50) {
					$violations[] = new MigrationViolation(
						$optionRecord,
						'title',
						'A poll option title may be at most 50 characters long.',
						'<= 50 characters',
						mb_strlen($title) . ' characters',
					);
				}
				$optionVotesCount = $this->requiredInt($optionRow, 'votes_count', $optionRecord);
				if ($optionVotesCount < 0) {
					$violations[] = new MigrationViolation(
						$optionRecord,
						'votes_count',
						'Option vote counts cannot be negative.',
						'>= 0',
						$optionVotesCount,
					);
				} else {
					$optionVotes += $optionVotesCount;
				}
			}
		}

		if (!is_bool($multiple)) {
			$violations[] = new MigrationViolation(
				$record,
				'multiple',
				'The multiple flag must be a boolean.',
				'true or false',
				gettype($multiple),
			);
		}

		if (!is_bool($hideTotals)) {
			$violations[] = new MigrationViolation(
				$record,
				'hide_totals',
				'The hide_totals flag must be a boolean.',
				'true or false',
				gettype($hideTotals),
			);
		}

		$this->timestamp($expiresValue, $record, 'expires_at', $violations);

		if ($votesCount < 0 || $votersCount < 0) {
			$violations[] = new MigrationViolation(
				$record,
				'votes_count',
				'Poll counts cannot be negative.',
				'>= 0',
				$votesCount . '/' . $votersCount,
			);
		} elseif ($votersCount > $votesCount) {
			$violations[] = new MigrationViolation(
				$record,
				'voters_count',
				'A poll cannot have more voters than votes.',
				'voters_count <= votes_count',
				$votersCount . ' > ' . $votesCount,
			);
		}

		if ($optionVotes !== $votesCount) {
			$violations[] = new MigrationViolation(
				$record,
				'votes_count',
				'The option vote counts do not add up to the poll total.',
				'options summing to votes_count',
				$optionVotes . ' != ' . $votesCount,
				MigrationViolation::WARN,
			);
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $pinPairs
	 * @param array<string, list<int>> $positionsByUser
	 */
	private function validatePostPin(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$pinPairs,
		array &$positionsByUser,
	): void
	{
		$userId = $this->requiredString($row, 'user_id', $record);
		$postId = $this->requiredString($row, 'post_id', $record);
		$position = $this->requiredInt($row, 'position', $record);
		$pinnedValue = $this->requiredString($row, 'pinned_at', $record);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Pin points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}

		if (!array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Pin points at a post that is not in the export.',
				'a known post id',
				$postId,
			);
		}

		if ($position < 1 || $position > 5) {
			$violations[] = new MigrationViolation(
				$record,
				'position',
				'A pin position must be between one and five.',
				'1..5',
				$position,
			);
		}

		$this->timestamp($pinnedValue, $record, 'pinned_at', $violations);

		$pair = $userId . "\0" . $postId;
		if (array_key_exists($pair, $pinPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'The same account already pins this post in the export.',
				'one pin per account and post',
				$userId . ' -> ' . $postId,
			);
		}
		$pinPairs[$pair] = true;
		$positionsByUser[$userId][] = $position;
	}

	/**
	 * @param array<string, list<int>> $positionsByUser
	 * @param list<MigrationViolation> $violations
	 */
	private function validatePinBaselines(array $positionsByUser, array &$violations): void
	{
		foreach ($positionsByUser as $userId => $positions) {
			sort($positions);
			if ($positions !== range(1, count($positions))) {
				$violations[] = new MigrationViolation(
					'post_pins',
					'position',
					'Pin positions per account must be contiguous from one.',
					'1..' . count($positions),
					$userId . ': ' . implode(',', $positions),
				);
			}
		}
	}

	/**
	 * Version 5 sections: blocks and mutes. Both are per-account rows
	 * keyed by the (user, actor) pair — the schemas enforce it with a
	 * unique index / primary key — so duplicates, unknown owners and
	 * non-URL actors are failures here rather than silent policy loss
	 * after the move.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionFive(
		array $dataset,
		array &$violations,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, true> $blockIds */
		$blockIds = [];
		/** @var array<string, true> $blockPairs */
		$blockPairs = [];
		$blockRows = 0;
		foreach ($this->optionalRecords($dataset, 'blocks') as $index => $entry) {
			$blockRows++;
			$this->validateBlock(
				$this->record($entry, 'blocks[' . $index . ']'),
				'blocks[' . $index . ']',
				$violations,
				$accountKeys,
				$blockIds,
				$blockPairs,
			);
		}

		/** @var array<string, true> $mutePairs */
		$mutePairs = [];
		$muteRows = 0;
		foreach ($this->optionalRecords($dataset, 'mutes') as $index => $entry) {
			$muteRows++;
			$this->validateMute(
				$this->record($entry, 'mutes[' . $index . ']'),
				'mutes[' . $index . ']',
				$violations,
				$accountKeys,
				$mutePairs,
			);
		}

		$counts['blocks'] = $blockRows;
		$counts['mutes'] = $muteRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $blockIds
	 * @param array<string, true> $blockPairs
	 */
	private function validateBlock(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$blockIds,
		array &$blockPairs,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$userId = $this->requiredString($row, 'local_user_id', $record);
		$actorId = $this->requiredString($row, 'actor_id', $record);
		$blockedValue = $this->requiredString($row, 'blocked_at', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'local_user_id', $userId, 255, $violations);
		$this->checkLength($record, 'actor_id', $actorId, 255, $violations);
		$this->requireHttpUrl($record, 'actor_id', $actorId, $violations);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'local_user_id',
				'Block points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}

		$this->timestamp($blockedValue, $record, 'blocked_at', $violations);

		if (array_key_exists($id, $blockIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate block row id in the export.',
				'unique block id',
				$id,
			);
		}

		$pair = $userId . "\0" . $actorId;
		if (array_key_exists($pair, $blockPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'actor_id',
				'The same account already blocks this actor in the export.',
				'one block per account and actor',
				$userId . ' -> ' . $actorId,
			);
		}

		$blockIds[$id] = true;
		$blockPairs[$pair] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $mutePairs
	 */
	private function validateMute(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$mutePairs,
	): void
	{
		$userId = $this->requiredString($row, 'user_id', $record);
		$actorId = $this->requiredString($row, 'actor_id', $record);
		$notifications = $row['notifications'] ?? null;
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$expiresValue = $this->nullableString($row, 'expires_at', $record);

		$this->checkLength($record, 'user_id', $userId, 255, $violations);
		$this->checkLength($record, 'actor_id', $actorId, 512, $violations);
		$this->requireHttpUrl($record, 'actor_id', $actorId, $violations);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Mute points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}

		if (!is_bool($notifications)) {
			$violations[] = new MigrationViolation(
				$record,
				'notifications',
				'The notifications flag must be a boolean.',
				'true or false',
				gettype($notifications),
			);
		}

		$createdAt = $this->timestamp($createdValue, $record, 'created_at', $violations);
		$expiresAt = $expiresValue === null ? null : $this->timestamp($expiresValue, $record, 'expires_at', $violations);

		if ($createdAt !== null && $expiresAt !== null && $expiresAt < $createdAt) {
			$violations[] = new MigrationViolation(
				$record,
				'expires_at',
				'A mute cannot expire before it was created.',
				'expires_at >= created_at',
				$expiresValue . ' < ' . $createdValue,
			);
		}

		$pair = $userId . "\0" . $actorId;
		if (array_key_exists($pair, $mutePairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'actor_id',
				'The same account already mutes this actor in the export.',
				'one mute per account and actor',
				$userId . ' -> ' . $actorId,
			);
		}

		$mutePairs[$pair] = true;
	}

	/**
	 * Version 6 sections: account lists with their members, and followed
	 * hashtags. A list belongs to one exported local account; members
	 * reference exported lists (member accounts may be local ids or
	 * remote actor URLs, so only shape and pair uniqueness are checked).
	 * Hashtags must already be normalized the way the domain object
	 * requires, so a `#`-prefixed or punctuated tag is a failure.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionSix(
		array $dataset,
		array &$violations,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, true> $listIds */
		$listIds = [];
		$listRows = 0;
		foreach ($this->optionalRecords($dataset, 'account_lists') as $index => $entry) {
			$listRows++;
			$this->validateAccountList(
				$this->record($entry, 'account_lists[' . $index . ']'),
				'account_lists[' . $index . ']',
				$violations,
				$accountKeys,
				$listIds,
			);
		}

		/** @var array<string, true> $memberPairs */
		$memberPairs = [];
		$memberRows = 0;
		foreach ($this->optionalRecords($dataset, 'account_list_members') as $index => $entry) {
			$memberRows++;
			$this->validateAccountListMember(
				$this->record($entry, 'account_list_members[' . $index . ']'),
				'account_list_members[' . $index . ']',
				$violations,
				$listIds,
				$memberPairs,
			);
		}

		/** @var array<string, true> $hashtagPairs */
		$hashtagPairs = [];
		$hashtagRows = 0;
		foreach ($this->optionalRecords($dataset, 'followed_hashtags') as $index => $entry) {
			$hashtagRows++;
			$this->validateFollowedHashtag(
				$this->record($entry, 'followed_hashtags[' . $index . ']'),
				'followed_hashtags[' . $index . ']',
				$violations,
				$accountKeys,
				$hashtagPairs,
			);
		}

		$counts['account_lists'] = $listRows;
		$counts['account_list_members'] = $memberRows;
		$counts['followed_hashtags'] = $hashtagRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $listIds
	 */
	private function validateAccountList(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$listIds,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$userId = $this->requiredString($row, 'user_id', $record);
		$title = trim($this->stringValue($row, 'title', $record));
		$policy = $this->requiredString($row, 'replies_policy', $record);
		$exclusive = $row['exclusive'] ?? null;
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$updatedValue = $this->requiredString($row, 'updated_at', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'user_id', $userId, 255, $violations);

		if ($title === '' || mb_strlen($title) > 255) {
			$violations[] = new MigrationViolation(
				$record,
				'title',
				'A list needs a title of at most 255 characters.',
				'a non-empty title up to 255 characters',
				$title === '' ? '(empty)' : mb_strlen($title) . ' characters',
			);
		}

		if (!in_array($policy, ['followed', 'list', 'none'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'replies_policy',
				'Unsupported replies policy.',
				'followed, list or none',
				$policy,
			);
		}

		if (!is_bool($exclusive)) {
			$violations[] = new MigrationViolation(
				$record,
				'exclusive',
				'The exclusive flag must be a boolean.',
				'true or false',
				gettype($exclusive),
			);
		}

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'List points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);
		$this->timestamp($updatedValue, $record, 'updated_at', $violations);

		if (array_key_exists($id, $listIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate account list id in the export.',
				'unique list id',
				$id,
			);
		}
		$listIds[$id] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $listIds
	 * @param array<string, true> $memberPairs
	 */
	private function validateAccountListMember(
		array $row,
		string $record,
		array &$violations,
		array $listIds,
		array &$memberPairs,
	): void
	{
		$listId = $this->requiredString($row, 'list_id', $record);
		$accountId = $this->requiredString($row, 'account_id', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'account_id', $accountId, 255, $violations);

		if (!array_key_exists($listId, $listIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'list_id',
				'List membership points at a list that is not in the export.',
				'a known list id',
				$listId,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		$pair = $listId . "\0" . $accountId;
		if (array_key_exists($pair, $memberPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'account_id',
				'The same account is already a member of this list in the export.',
				'one membership per list and account',
				$listId . ' -> ' . $accountId,
			);
		}
		$memberPairs[$pair] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $hashtagPairs
	 */
	private function validateFollowedHashtag(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$hashtagPairs,
	): void
	{
		$userId = $this->requiredString($row, 'user_id', $record);
		$tag = $this->requiredString($row, 'hashtag', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'user_id', $userId, 255, $violations);

		if (mb_strlen($tag) > 100 || preg_match('/^[\p{L}\p{N}_]+$/u', $tag) !== 1) {
			$violations[] = new MigrationViolation(
				$record,
				'hashtag',
				'A followed hashtag must be normalized (lower-case, no leading #) and use only letters, digits and underscores.',
				'a normalized tag of at most 100 characters',
				$tag,
			);
		}

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Followed hashtag points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		$pair = $userId . "\0" . $tag;
		if (array_key_exists($pair, $hashtagPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'hashtag',
				'The same account already follows this hashtag in the export.',
				'one follow per account and tag',
				$userId . ' -> ' . $tag,
			);
		}
		$hashtagPairs[$pair] = true;
	}

	/**
	 * Version 7 section: notifications. Recipients must be exported
	 * accounts; a local post reference must be an exported post (remote
	 * object URLs are accepted as-is, like reaction object ids). The
	 * type/post presence rules mirror the Notification domain object:
	 * follows carry no post, every other type must carry one.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionSeven(
		array $dataset,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, true> $notificationIds */
		$notificationIds = [];
		$notificationRows = 0;
		foreach ($this->optionalRecords($dataset, 'notifications') as $index => $entry) {
			$notificationRows++;
			$this->validateNotification(
				$this->record($entry, 'notifications[' . $index . ']'),
				'notifications[' . $index . ']',
				$violations,
				$postIds,
				$accountKeys,
				$notificationIds,
			);
		}

		$counts['notifications'] = $notificationRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $notificationIds
	 */
	private function validateNotification(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$notificationIds,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$recipientId = $this->requiredString($row, 'recipient_id', $record);
		$actorId = $this->requiredString($row, 'actor_id', $record);
		$type = $this->requiredString($row, 'type', $record);
		$postId = $this->nullableString($row, 'post_id', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$readAtValue = $this->nullableString($row, 'read_at', $record);
		$status = $this->nullableString($row, 'status', $record);
		$conversationId = $this->nullableString($row, 'conversation_id', $record);
		$policyCategory = $this->nullableString($row, 'policy_category', $record);
		$policyAction = $this->nullableString($row, 'policy_action', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'recipient_id', $recipientId, 255, $violations);
		$this->checkLength($record, 'actor_id', $actorId, 255, $violations);

		if (!in_array($type, ['favourite', 'follow', 'mention', 'reblog'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'type',
				'Unsupported notification type.',
				'favourite, follow, mention or reblog',
				$type,
			);
		}

		if ($type === 'follow' && $postId !== null) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'A follow notification cannot point at a post.',
				'no post_id on a follow',
				$postId,
			);
		} elseif ($type !== 'follow' && $postId === null && in_array($type, ['favourite', 'mention', 'reblog'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'This notification type needs a post.',
				'a post_id',
				null,
			);
		}

		if ($postId !== null && $postId !== '') {
			$this->checkLength($record, 'post_id', $postId, 1024, $violations);
			if (!$this->isHttpUrl($postId) && !array_key_exists($postId, $postIds)) {
				$violations[] = new MigrationViolation(
					$record,
					'post_id',
					'Notification points at a local post that is not in the export.',
					'a known post id or a remote object URL',
					$postId,
				);
			}
		}

		if (!array_key_exists($recipientId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'recipient_id',
				'Notification points at an account that is not in the export.',
				'a known local_user_id',
				$recipientId,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);
		if ($readAtValue !== null) {
			$this->timestamp($readAtValue, $record, 'read_at', $violations);
		}

		if ($status !== null && !in_array($status, ['visible', 'held', 'dropped'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'status',
				'Unsupported notification record status.',
				'visible, held or dropped',
				$status,
			);
		}

		if ($conversationId !== null) {
			$this->checkLength($record, 'conversation_id', $conversationId, 512, $violations);
		}

		if ($policyCategory !== null && !in_array($policyCategory, ['mutual', 'following', 'follower', 'new', 'stranger'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'policy_category',
				'Unsupported notification sender category.',
				'mutual, following, follower, new or stranger',
				$policyCategory,
			);
		}

		if ($policyAction !== null && !in_array($policyAction, ['allow', 'hold', 'drop'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'policy_action',
				'Unsupported notification policy action.',
				'allow, hold or drop',
				$policyAction,
			);
		}

		if (array_key_exists($id, $notificationIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate notification id in the export.',
				'unique notification id',
				$id,
			);
		}
		$notificationIds[$id] = true;
	}

	/**
	 * Version 8 section: scheduled posts. The author must be an exported
	 * account; the reserved post id is unique across schedules (schema
	 * unique index) and must not collide with an exported post unless
	 * the schedule is published. Content, visibility, language,
	 * attachment/recipient lists and the optional poll spec mirror the
	 * ScheduledPost/ScheduledPoll domain rules.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionEight(
		array $dataset,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$counts,
	): void
	{
		$mediaIds = null;
		if (array_key_exists('media', $dataset)) {
			$mediaIds = [];
			foreach ($this->optionalRecords($dataset, 'media') as $entry) {
				if (is_array($entry) && is_string($entry['attachment_id'] ?? null)) {
					$mediaIds[$entry['attachment_id']] = true;
				}
			}
		}

		/** @var array<string, true> $scheduledIds */
		$scheduledIds = [];
		/** @var array<string, true> $reservedPostIds */
		$reservedPostIds = [];
		$scheduledRows = 0;
		foreach ($this->optionalRecords($dataset, 'scheduled_posts') as $index => $entry) {
			$scheduledRows++;
			$this->validateScheduledPost(
				$this->record($entry, 'scheduled_posts[' . $index . ']'),
				'scheduled_posts[' . $index . ']',
				$violations,
				$postIds,
				$accountKeys,
				$mediaIds,
				$scheduledIds,
				$reservedPostIds,
			);
		}

		$counts['scheduled_posts'] = $scheduledRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, true>|null $mediaIds known media ids, or null when the export has no media section
	 * @param array<string, true> $scheduledIds
	 * @param array<string, true> $reservedPostIds
	 */
	private function validateScheduledPost(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array $accountKeys,
		?array $mediaIds,
		array &$scheduledIds,
		array &$reservedPostIds,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$authorId = $this->requiredString($row, 'author_id', $record);
		$postId = $this->requiredString($row, 'post_id', $record);
		$content = $this->stringValue($row, 'content', $record);
		$contentWarning = $this->nullableString($row, 'content_warning', $record);
		$language = $this->nullableString($row, 'language', $record);
		$visibility = $this->requiredString($row, 'visibility', $record);
		$state = $this->requiredString($row, 'state', $record);
		$scheduledValue = $this->requiredString($row, 'scheduled_at', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$publishedValue = $this->nullableString($row, 'published_at', $record);
		$leaseValue = $this->nullableString($row, 'lease_until', $record);
		$failureReason = $this->nullableString($row, 'failure_reason', $record);
		$inReplyToId = $this->nullableString($row, 'in_reply_to_id', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'author_id', $authorId, 255, $violations);
		$this->checkLength($record, 'post_id', $postId, 64, $violations);

		if (!array_key_exists($authorId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'author_id',
				'Scheduled post points at an account that is not in the export.',
				'a known local_user_id',
				$authorId,
			);
		}

		if (trim($content) === '') {
			$violations[] = new MigrationViolation(
				$record,
				'content',
				'A scheduled post needs content.',
				'non-empty content',
				'(empty)',
			);
		} elseif (TextLength::mastodonWeighted($content) > 5000) {
			$violations[] = new MigrationViolation(
				$record,
				'content',
				'The scheduled content is too long.',
				'<= 5000 weighted characters',
				TextLength::mastodonWeighted($content) . ' characters',
			);
		}

		if ($contentWarning !== null) {
			$this->checkLength($record, 'content_warning', $contentWarning, 200, $violations);
		}

		if ($language !== null && (mb_strlen($language) > 35 || preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/D', $language) !== 1)) {
			$violations[] = new MigrationViolation(
				$record,
				'language',
				'A scheduled post language must be a valid BCP 47 language tag.',
				'a BCP 47 tag of at most 35 characters',
				$language,
			);
		}

		if (!in_array($visibility, ['public', 'unlisted', 'followers', 'direct'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'visibility',
				'Unsupported scheduled post visibility.',
				'public, unlisted, followers or direct',
				$visibility,
			);
		}

		if (!in_array($state, ['scheduled', 'publishing', 'published', 'cancelled', 'failed'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'state',
				'Unsupported scheduled post state.',
				'scheduled, publishing, published, cancelled or failed',
				$state,
			);
		}

		$attachmentIds = $this->scheduledIdList($row, 'attachment_ids', $record, $violations);
		if (count($attachmentIds) > 10) {
			$violations[] = new MigrationViolation(
				$record,
				'attachment_ids',
				'A scheduled post has too many attachments.',
				'<= 10 attachments',
				count($attachmentIds) . ' attachments',
			);
		}
		if ($mediaIds !== null) {
			foreach ($attachmentIds as $attachmentId) {
				if (!array_key_exists($attachmentId, $mediaIds)) {
					$violations[] = new MigrationViolation(
						$record,
						'attachment_ids',
						'Scheduled attachment is not in the exported media section.',
						'a known media attachment id',
						$attachmentId,
					);
				}
			}
		}

		$recipientIds = $this->scheduledIdList($row, 'recipient_ids', $record, $violations);
		if ($recipientIds !== [] && $visibility !== 'direct') {
			$violations[] = new MigrationViolation(
				$record,
				'recipient_ids',
				'Only a direct scheduled post carries recipients.',
				'recipients only when visibility is direct',
				implode(',', $recipientIds),
			);
		}

		if ($inReplyToId !== null && trim($inReplyToId) === '') {
			$violations[] = new MigrationViolation(
				$record,
				'in_reply_to_id',
				'A reply target needs an id.',
				'a non-empty reply target or null',
				$inReplyToId,
			);
		}

		$this->timestamp($scheduledValue, $record, 'scheduled_at', $violations);
		$this->timestamp($createdValue, $record, 'created_at', $violations);
		if ($publishedValue !== null) {
			$this->timestamp($publishedValue, $record, 'published_at', $violations);
		}
		if ($leaseValue !== null) {
			$this->timestamp($leaseValue, $record, 'lease_until', $violations);
		}

		if ($failureReason !== null) {
			$this->checkLength($record, 'failure_reason', $failureReason, 500, $violations);
		}

		if (array_key_exists($id, $scheduledIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate scheduled post id in the export.',
				'unique schedule id',
				$id,
			);
		}
		$scheduledIds[$id] = true;

		if (array_key_exists($postId, $reservedPostIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Two schedules reserve the same post id in the export.',
				'one schedule per reserved post id',
				$postId,
			);
		}
		$reservedPostIds[$postId] = true;

		if ($state === 'published' && !array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'A published schedule must have its post in the export.',
				'the reserved post id among the exported posts',
				$postId,
			);
		} elseif ($state !== 'published' && array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'The reserved post id already exists as an exported post, but the schedule is not published.',
				'a reserved id outside the exported posts unless published',
				$postId,
			);
		}

		if (array_key_exists('poll', $row) && $row['poll'] !== null) {
			$this->validateScheduledPoll($this->record($row['poll'], $record . '.poll'), $record . '.poll', $violations);
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @return list<string>
	 */
	private function scheduledIdList(array $row, string $field, string $record, array &$violations): array
	{
		$value = $row[$field] ?? null;
		if (!is_array($value) || !array_is_list($value)) {
			$violations[] = new MigrationViolation(
				$record,
				$field,
				'Scheduled id lists must be lists.',
				'a list of ids',
				is_array($value) ? 'not a list' : gettype($value),
			);

			return [];
		}

		$ids = [];
		foreach ($value as $entry) {
			if (!is_string($entry) || $entry === '') {
				$violations[] = new MigrationViolation(
					$record,
					$field,
					'A scheduled id must be a non-empty string.',
					'non-empty string ids',
					is_string($entry) ? $entry : gettype($entry),
				);
				continue;
			}
			$ids[] = $entry;
		}

		return $ids;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 */
	private function validateScheduledPoll(array $row, string $record, array &$violations): void
	{
		$options = $row['options'] ?? null;
		if (!is_array($options) || !array_is_list($options)) {
			$violations[] = new MigrationViolation(
				$record,
				'options',
				'A scheduled poll needs a list of option titles.',
				'a list of 2..4 titles',
				is_array($options) ? 'not a list' : gettype($options),
			);
		} else {
			$optionCount = count($options);
			if ($optionCount < 2 || $optionCount > 4) {
				$violations[] = new MigrationViolation(
					$record,
					'options',
					'A scheduled poll needs between 2 and 4 options.',
					'2..4 options',
					$optionCount . ' options',
				);
			}
			foreach ($options as $optionIndex => $title) {
				$optionRecord = $record . '.options[' . $optionIndex . ']';
				if (!is_string($title) || trim($title) === '') {
					$violations[] = new MigrationViolation(
						$optionRecord,
						'title',
						'A scheduled poll option needs a title.',
						'a non-empty title',
						is_string($title) ? $title : gettype($title),
					);
				} elseif (mb_strlen(trim($title)) > 50) {
					$violations[] = new MigrationViolation(
						$optionRecord,
						'title',
						'A scheduled poll option title may be at most 50 characters long.',
						'<= 50 characters',
						mb_strlen(trim($title)) . ' characters',
					);
				}
			}
		}

		foreach (['multiple', 'hide_totals'] as $flag) {
			$value = $row[$flag] ?? null;
			if (!is_bool($value)) {
				$violations[] = new MigrationViolation(
					$record,
					$flag,
					'The scheduled poll flag must be a boolean.',
					'true or false',
					gettype($value),
				);
			}
		}

		$expiresIn = $row['expires_in'] ?? null;
		$expiresAt = $row['expires_at'] ?? null;
		if (($expiresIn === null) === ($expiresAt === null)) {
			$violations[] = new MigrationViolation(
				$record,
				'expires_in',
				'A scheduled poll needs exactly one expiry.',
				'exactly one of expires_in or expires_at',
				($expiresIn === null ? 'expires_at' : 'expires_in') . ' set',
			);
		}
		if ($expiresIn !== null && (!is_int($expiresIn) || $expiresIn < 300 || $expiresIn > 604800)) {
			$violations[] = new MigrationViolation(
				$record,
				'expires_in',
				'A scheduled poll expires_in must be between 300 and 604800 seconds.',
				'300..604800',
				is_int($expiresIn) ? (string) $expiresIn : gettype($expiresIn),
			);
		}
		if ($expiresAt !== null) {
			if (!is_string($expiresAt)) {
				$violations[] = new MigrationViolation(
					$record,
					'expires_at',
					'A scheduled poll expires_at must be a timestamp.',
					'a timestamp',
					gettype($expiresAt),
				);
			} else {
				$this->timestamp($expiresAt, $record, 'expires_at', $violations);
			}
		}
	}

	/**
	 * Version 9 sections: stories with their private audience rows
	 * (views, reactions, replies). A local story's owner must be an
	 * exported account; a remote story's owner is an actor URL. Object
	 * ids are unique (schema UNIQUE) because peers address Deletes by
	 * them. Audience rows reference exported stories only; viewer and
	 * author ids may be local ids or remote actor URLs, so only shape
	 * and pair uniqueness are checked.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionNine(
		array $dataset,
		array &$violations,
		array $accountKeys,
		array &$counts,
	): void
	{
		$mediaIds = null;
		if (array_key_exists('media', $dataset)) {
			$mediaIds = [];
			foreach ($this->optionalRecords($dataset, 'media') as $entry) {
				if (is_array($entry) && is_string($entry['attachment_id'] ?? null)) {
					$mediaIds[$entry['attachment_id']] = true;
				}
			}
		}

		/** @var array<string, true> $storyIds */
		$storyIds = [];
		/** @var array<string, true> $storyObjectIds */
		$storyObjectIds = [];
		$storyRows = 0;
		foreach ($this->optionalRecords($dataset, 'stories') as $index => $entry) {
			$storyRows++;
			$this->validateStory(
				$this->record($entry, 'stories[' . $index . ']'),
				'stories[' . $index . ']',
				$violations,
				$accountKeys,
				$mediaIds,
				$storyIds,
				$storyObjectIds,
			);
		}

		/** @var array<string, true> $viewPairs */
		$viewPairs = [];
		$viewRows = 0;
		foreach ($this->optionalRecords($dataset, 'story_views') as $index => $entry) {
			$viewRows++;
			$this->validateStoryView(
				$this->record($entry, 'story_views[' . $index . ']'),
				'story_views[' . $index . ']',
				$violations,
				$storyIds,
				$viewPairs,
			);
		}

		/** @var array<string, true> $reactionKeys */
		$reactionKeys = [];
		$reactionRows = 0;
		foreach ($this->optionalRecords($dataset, 'story_reactions') as $index => $entry) {
			$reactionRows++;
			$this->validateStoryReaction(
				$this->record($entry, 'story_reactions[' . $index . ']'),
				'story_reactions[' . $index . ']',
				$violations,
				$storyIds,
				$reactionKeys,
			);
		}

		/** @var array<string, true> $replyIds */
		$replyIds = [];
		$replyRows = 0;
		foreach ($this->optionalRecords($dataset, 'story_replies') as $index => $entry) {
			$replyRows++;
			$this->validateStoryReply(
				$this->record($entry, 'story_replies[' . $index . ']'),
				'story_replies[' . $index . ']',
				$violations,
				$storyIds,
				$replyIds,
			);
		}

		$counts['stories'] = $storyRows;
		$counts['story_views'] = $viewRows;
		$counts['story_reactions'] = $reactionRows;
		$counts['story_replies'] = $replyRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true>|null $mediaIds
	 * @param array<string, true> $storyIds
	 * @param array<string, true> $storyObjectIds
	 */
	private function validateStory(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		?array $mediaIds,
		array &$storyIds,
		array &$storyObjectIds,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$ownerId = $this->requiredString($row, 'owner_id', $record);
		$local = $row['local'] ?? null;
		$objectId = $this->requiredString($row, 'object_id', $record);
		$caption = $this->stringValue($row, 'caption', $record);
		$publishedValue = $this->requiredString($row, 'published_at', $record);
		$expiresValue = $this->requiredString($row, 'expires_at', $record);
		$deletedValue = $this->nullableString($row, 'deleted_at', $record);
		$attachmentId = $this->nullableString($row, 'attachment_id', $record);
		$remoteMediaUrl = $this->nullableString($row, 'remote_media_url', $record);

		$this->checkLength($record, 'id', $id, 512, $violations);
		$this->checkLength($record, 'owner_id', $ownerId, 512, $violations);
		$this->checkLength($record, 'object_id', $objectId, 512, $violations);
		$this->checkLength($record, 'caption', $caption, 2000, $violations);

		if (!is_bool($local)) {
			$violations[] = new MigrationViolation(
				$record,
				'local',
				'The local flag must be a boolean.',
				'true or false',
				gettype($local),
			);
		} elseif ($local && !array_key_exists($ownerId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'owner_id',
				'Local story points at an account that is not in the export.',
				'a known local_user_id',
				$ownerId,
			);
		} elseif (!$local) {
			$this->requireHttpUrl($record, 'owner_id', $ownerId, $violations);
		}

		if (($attachmentId === null) === ($remoteMediaUrl === null)) {
			$violations[] = new MigrationViolation(
				$record,
				'attachment_id',
				'A story needs exactly one media reference.',
				'exactly one of attachment_id or remote_media_url',
				($attachmentId === null ? 'remote_media_url' : 'attachment_id') . ' set',
			);
		}
		if ($attachmentId !== null) {
			$this->checkLength($record, 'attachment_id', $attachmentId, 64, $violations);
			if ($mediaIds !== null && !array_key_exists($attachmentId, $mediaIds)) {
				$violations[] = new MigrationViolation(
					$record,
					'attachment_id',
					'Story attachment is not in the exported media section.',
					'a known media attachment id',
					$attachmentId,
				);
			}
		}
		if ($remoteMediaUrl !== null) {
			$this->checkLength($record, 'remote_media_url', $remoteMediaUrl, 2048, $violations);
			$this->requireHttpUrl($record, 'remote_media_url', $remoteMediaUrl, $violations);
		}

		$publishedAt = $this->timestamp($publishedValue, $record, 'published_at', $violations);
		$expiresAt = $this->timestamp($expiresValue, $record, 'expires_at', $violations);
		if ($publishedAt !== null && $expiresAt !== null && $expiresAt <= $publishedAt) {
			$violations[] = new MigrationViolation(
				$record,
				'expires_at',
				'A story must expire after it was published.',
				'expires_at after published_at',
				$expiresValue . ' <= ' . $publishedValue,
			);
		}

		if ($deletedValue !== null) {
			$deletedAt = $this->timestamp($deletedValue, $record, 'deleted_at', $violations);
			if ($deletedAt !== null && $publishedAt !== null && $deletedAt < $publishedAt) {
				$violations[] = new MigrationViolation(
					$record,
					'deleted_at',
					'A story cannot be deleted before it was published.',
					'deleted_at >= published_at',
					$deletedValue . ' < ' . $publishedValue,
				);
			}
		}

		if (array_key_exists($id, $storyIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate story id in the export.',
				'unique story id',
				$id,
			);
		}
		$storyIds[$id] = true;

		if (array_key_exists($objectId, $storyObjectIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'object_id',
				'Duplicate story object id in the export.',
				'unique object id',
				$objectId,
			);
		}
		$storyObjectIds[$objectId] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $storyIds
	 * @param array<string, true> $viewPairs
	 */
	private function validateStoryView(
		array $row,
		string $record,
		array &$violations,
		array $storyIds,
		array &$viewPairs,
	): void
	{
		$storyId = $this->requiredString($row, 'story_id', $record);
		$viewerId = $this->requiredString($row, 'viewer_id', $record);
		$viewedValue = $this->requiredString($row, 'viewed_at', $record);

		$this->checkLength($record, 'viewer_id', $viewerId, 512, $violations);

		if (!array_key_exists($storyId, $storyIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'story_id',
				'Story view points at a story that is not in the export.',
				'a known story id',
				$storyId,
			);
		}

		$this->timestamp($viewedValue, $record, 'viewed_at', $violations);

		$pair = $storyId . "\0" . $viewerId;
		if (array_key_exists($pair, $viewPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'viewer_id',
				'The same viewer already viewed this story in the export.',
				'one view receipt per story and viewer',
				$storyId . ' -> ' . $viewerId,
			);
		}
		$viewPairs[$pair] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $storyIds
	 * @param array<string, true> $reactionKeys
	 */
	private function validateStoryReaction(
		array $row,
		string $record,
		array &$violations,
		array $storyIds,
		array &$reactionKeys,
	): void
	{
		$storyId = $this->requiredString($row, 'story_id', $record);
		$userId = $this->requiredString($row, 'user_id', $record);
		$emoji = $this->stringValue($row, 'emoji', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'user_id', $userId, 512, $violations);

		if (!array_key_exists($storyId, $storyIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'story_id',
				'Story reaction points at a story that is not in the export.',
				'a known story id',
				$storyId,
			);
		}

		if ($emoji === '' || mb_strlen($emoji) > 64) {
			$violations[] = new MigrationViolation(
				$record,
				'emoji',
				'A story reaction emoji is invalid.',
				'a non-empty emoji of at most 64 characters',
				$emoji === '' ? '(empty)' : mb_strlen($emoji) . ' characters',
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		$key = $storyId . "\0" . $userId . "\0" . $emoji;
		if (array_key_exists($key, $reactionKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'emoji',
				'The same user already reacted to this story with this emoji in the export.',
				'one reaction per story, user and emoji',
				$storyId . ' -> ' . $userId . ' ' . $emoji,
			);
		}
		$reactionKeys[$key] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $storyIds
	 * @param array<string, true> $replyIds
	 */
	private function validateStoryReply(
		array $row,
		string $record,
		array &$violations,
		array $storyIds,
		array &$replyIds,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$storyId = $this->requiredString($row, 'story_id', $record);
		$authorId = $this->requiredString($row, 'author_id', $record);
		$content = $this->stringValue($row, 'content', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'author_id', $authorId, 512, $violations);

		if (!array_key_exists($storyId, $storyIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'story_id',
				'Story reply points at a story that is not in the export.',
				'a known story id',
				$storyId,
			);
		}

		if ($content === '' || mb_strlen($content) > 2000) {
			$violations[] = new MigrationViolation(
				$record,
				'content',
				'A story reply content is invalid.',
				'1..2000 characters',
				$content === '' ? '(empty)' : mb_strlen($content) . ' characters',
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		if (array_key_exists($id, $replyIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate story reply id in the export.',
				'unique reply id',
				$id,
			);
		}
		$replyIds[$id] = true;
	}

	/**
	 * Version 10 sections: media collections and their items. An item
	 * may only reference the collection owner's own exported posts
	 * (the service refuses other authors, archived posts and posts
	 * without image/video attachments), positions are unique per
	 * collection and bounded by the domain maximum. Positions are not
	 * required to be contiguous: removing an item leaves a gap by
	 * design, unlike profile pins.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionTen(
		array $dataset,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, string> $postAuthors */
		$postAuthors = [];
		/** @var array<string, true> $archivedPosts */
		$archivedPosts = [];
		/** @var array<string, true> $postsWithMedia */
		$postsWithMedia = [];
		foreach ($this->optionalRecords($dataset, 'posts') as $entry) {
			if (!is_array($entry) || !is_string($entry['id'] ?? null)) {
				continue;
			}
			if (is_string($entry['author_id'] ?? null)) {
				$postAuthors[$entry['id']] = $entry['author_id'];
			}
			if (($entry['archived_at'] ?? null) !== null) {
				$archivedPosts[$entry['id']] = true;
			}
			if (is_array($entry['attachment_ids'] ?? null) && $entry['attachment_ids'] !== []) {
				$postsWithMedia[$entry['id']] = true;
			}
		}

		/** @var array<string, true> $collectionIds */
		$collectionIds = [];
		/** @var array<string, string> $collectionOwners */
		$collectionOwners = [];
		$collectionRows = 0;
		foreach ($this->optionalRecords($dataset, 'media_collections') as $index => $entry) {
			$collectionRows++;
			$this->validateMediaCollection(
				$this->record($entry, 'media_collections[' . $index . ']'),
				'media_collections[' . $index . ']',
				$violations,
				$accountKeys,
				$collectionIds,
				$collectionOwners,
			);
		}

		/** @var array<string, true> $itemPairs */
		$itemPairs = [];
		/** @var array<string, true> $itemPositions */
		$itemPositions = [];
		/** @var array<string, int> $itemCounts */
		$itemCounts = [];
		$itemRows = 0;
		foreach ($this->optionalRecords($dataset, 'media_collection_items') as $index => $entry) {
			$itemRows++;
			$this->validateMediaCollectionItem(
				$this->record($entry, 'media_collection_items[' . $index . ']'),
				'media_collection_items[' . $index . ']',
				$violations,
				$postIds,
				$collectionOwners,
				$postAuthors,
				$archivedPosts,
				$postsWithMedia,
				$itemPairs,
				$itemPositions,
				$itemCounts,
			);
		}

		foreach ($itemCounts as $collectionId => $count) {
			if ($count > 200) {
				$violations[] = new MigrationViolation(
					'media_collection_items',
					'items',
					'A collection can contain at most 200 posts.',
					'<= 200 items',
					$collectionId . ': ' . $count . ' items',
				);
			}
		}

		$counts['media_collections'] = $collectionRows;
		$counts['media_collection_items'] = $itemRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $collectionIds
	 * @param array<string, string> $collectionOwners
	 */
	private function validateMediaCollection(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$collectionIds,
		array &$collectionOwners,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$ownerId = $this->requiredString($row, 'owner_id', $record);
		$title = trim($this->stringValue($row, 'title', $record));
		$description = $this->stringValue($row, 'description', $record);
		$audience = $this->requiredString($row, 'audience', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$updatedValue = $this->requiredString($row, 'updated_at', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'owner_id', $ownerId, 255, $violations);

		if ($title === '' || mb_strlen($title) > 100) {
			$violations[] = new MigrationViolation(
				$record,
				'title',
				'A collection needs a bounded title.',
				'a non-empty title up to 100 characters',
				$title === '' ? '(empty)' : mb_strlen($title) . ' characters',
			);
		}
		$this->checkLength($record, 'description', $description, 1000, $violations);

		if ($audience === 'direct') {
			$violations[] = new MigrationViolation(
				$record,
				'audience',
				'A collection cannot be direct.',
				'public, unlisted or followers',
				$audience,
			);
		} elseif (!in_array($audience, ['public', 'unlisted', 'followers'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'audience',
				'Unsupported collection audience.',
				'public, unlisted or followers',
				$audience,
			);
		}

		if (!array_key_exists($ownerId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'owner_id',
				'Collection points at an account that is not in the export.',
				'a known local_user_id',
				$ownerId,
			);
		}

		$createdAt = $this->timestamp($createdValue, $record, 'created_at', $violations);
		$updatedAt = $this->timestamp($updatedValue, $record, 'updated_at', $violations);
		if ($createdAt !== null && $updatedAt !== null && $updatedAt < $createdAt) {
			$violations[] = new MigrationViolation(
				$record,
				'updated_at',
				'A collection cannot be updated before it was created.',
				'updated_at >= created_at',
				$updatedValue . ' < ' . $createdValue,
			);
		}

		if (array_key_exists($id, $collectionIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate media collection id in the export.',
				'unique collection id',
				$id,
			);
		}
		$collectionIds[$id] = true;
		$collectionOwners[$id] = $ownerId;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $collectionOwners
	 * @param array<string, string> $postAuthors
	 * @param array<string, true> $archivedPosts
	 * @param array<string, true> $postsWithMedia
	 * @param array<string, true> $itemPairs
	 * @param array<string, true> $itemPositions
	 * @param array<string, int> $itemCounts
	 */
	private function validateMediaCollectionItem(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array $collectionOwners,
		array $postAuthors,
		array $archivedPosts,
		array $postsWithMedia,
		array &$itemPairs,
		array &$itemPositions,
		array &$itemCounts,
	): void
	{
		$collectionId = $this->requiredString($row, 'collection_id', $record);
		$postId = $this->requiredString($row, 'post_id', $record);
		$position = $this->requiredInt($row, 'position', $record);
		$addedValue = $this->requiredString($row, 'added_at', $record);

		$this->checkLength($record, 'post_id', $postId, 64, $violations);

		if (!array_key_exists($collectionId, $collectionOwners)) {
			$violations[] = new MigrationViolation(
				$record,
				'collection_id',
				'Collection item points at a collection that is not in the export.',
				'a known collection id',
				$collectionId,
			);
		}

		if (!array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Collection item points at a post that is not in the export.',
				'a known post id',
				$postId,
			);
		} else {
			$ownerId = $collectionOwners[$collectionId] ?? null;
			if ($ownerId !== null && ($postAuthors[$postId] ?? null) !== $ownerId) {
				$violations[] = new MigrationViolation(
					$record,
					'post_id',
					'A collection can only contain the owner\'s own posts.',
					'a post by the collection owner',
					$postId,
				);
			}
			if (isset($archivedPosts[$postId])) {
				$violations[] = new MigrationViolation(
					$record,
					'post_id',
					'An archived post cannot be in a collection.',
					'a non-archived post',
					$postId,
				);
			}
			if (!isset($postsWithMedia[$postId])) {
				$violations[] = new MigrationViolation(
					$record,
					'post_id',
					'A collection item needs an image or video attachment.',
					'a post with media attachments',
					$postId,
				);
			}
		}

		if ($position < 1) {
			$violations[] = new MigrationViolation(
				$record,
				'position',
				'A collection item position starts at one.',
				'>= 1',
				$position,
			);
		}

		$this->timestamp($addedValue, $record, 'added_at', $violations);

		$pair = $collectionId . "\0" . $postId;
		if (array_key_exists($pair, $itemPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'The same post is already in this collection in the export.',
				'one membership per collection and post',
				$collectionId . ' -> ' . $postId,
			);
		}
		$itemPairs[$pair] = true;

		$positionKey = $collectionId . "\0" . $position;
		if (array_key_exists($positionKey, $itemPositions)) {
			$violations[] = new MigrationViolation(
				$record,
				'position',
				'Two items share one position in this collection in the export.',
				'unique position per collection',
				$collectionId . '#' . $position,
			);
		}
		$itemPositions[$positionKey] = true;
		$itemCounts[$collectionId] = ($itemCounts[$collectionId] ?? 0) + 1;
	}

	/**
	 * Version 11 section: per-reader keyword filters. Owners resolve
	 * against the exported accounts; name, action, context and
	 * keyword rules mirror the FilterRule domain object, including
	 * keyword normalization for duplicate detection (case-folded and
	 * trimmed; the domain additionally compatibility-normalizes,
	 * which only widens duplicate detection for exotic spellings).
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionEleven(
		array $dataset,
		array &$violations,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, true> $filterIds */
		$filterIds = [];
		/** @var array<string, int> $rulesByUser */
		$rulesByUser = [];
		$filterRows = 0;
		foreach ($this->optionalRecords($dataset, 'keyword_filters') as $index => $entry) {
			$filterRows++;
			$this->validateKeywordFilter(
				$this->record($entry, 'keyword_filters[' . $index . ']'),
				'keyword_filters[' . $index . ']',
				$violations,
				$accountKeys,
				$filterIds,
				$rulesByUser,
			);
		}

		foreach ($rulesByUser as $userId => $count) {
			if ($count > 100) {
				$violations[] = new MigrationViolation(
					'keyword_filters',
					'user_id',
					'An account has more filter rules than the domain allows.',
					'<= 100 rules per account',
					$userId . ': ' . $count . ' rules',
				);
			}
		}

		$counts['keyword_filters'] = $filterRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $filterIds
	 * @param array<string, int> $rulesByUser
	 */
	private function validateKeywordFilter(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$filterIds,
		array &$rulesByUser,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$userId = $this->requiredString($row, 'user_id', $record);
		$name = trim($this->stringValue($row, 'name', $record));
		$action = $this->requiredString($row, 'action', $record);
		$contexts = $row['contexts'] ?? null;
		$keywords = $row['keywords'] ?? null;
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$expiresValue = $this->nullableString($row, 'expires_at', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'user_id', $userId, 255, $violations);

		if ($name === '' || mb_strlen($name) > 100) {
			$violations[] = new MigrationViolation(
				$record,
				'name',
				'A filter needs a bounded title.',
				'a non-empty name up to 100 characters',
				$name === '' ? '(empty)' : mb_strlen($name) . ' characters',
			);
		}

		if (!in_array(strtolower(trim($action)), ['hide', 'warn'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'action',
				'Unsupported filter action.',
				'hide or warn',
				$action,
			);
		}

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Filter points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}

		if (!is_array($contexts) || !array_is_list($contexts) || $contexts === []) {
			$violations[] = new MigrationViolation(
				$record,
				'contexts',
				'A filter needs at least one context.',
				'a non-empty list of contexts',
				is_array($contexts) ? count($contexts) . ' contexts' : gettype($contexts),
			);
		} else {
			$seenContexts = [];
			foreach ($contexts as $contextIndex => $context) {
				$contextRecord = $record . '.contexts[' . $contextIndex . ']';
				if (!is_string($context) || !in_array(strtolower(trim($context)), ['home', 'public', 'notifications', 'thread', 'account'], true)) {
					$violations[] = new MigrationViolation(
						$contextRecord,
						'context',
						'Unknown filter context.',
						'home, public, notifications, thread or account',
						is_string($context) ? $context : gettype($context),
					);
					continue;
				}
				$normalizedContext = strtolower(trim($context));
				if (isset($seenContexts[$normalizedContext])) {
					$violations[] = new MigrationViolation(
						$contextRecord,
						'context',
						'A filter cannot repeat a context.',
						'each context once',
						$context,
					);
				}
				$seenContexts[$normalizedContext] = true;
			}
		}

		if (!is_array($keywords) || !array_is_list($keywords) || $keywords === []) {
			$violations[] = new MigrationViolation(
				$record,
				'keywords',
				'A filter needs at least one keyword.',
				'a non-empty list of keywords',
				is_array($keywords) ? count($keywords) . ' keywords' : gettype($keywords),
			);
		} else {
			if (count($keywords) > 20) {
				$violations[] = new MigrationViolation(
					$record,
					'keywords',
					'A filter has too many keywords.',
					'<= 20 keywords',
					count($keywords) . ' keywords',
				);
			}
			$seenKeywords = [];
			foreach ($keywords as $keywordIndex => $keywordEntry) {
				$keywordRecord = $record . '.keywords[' . $keywordIndex . ']';
				$keywordRow = $this->record($keywordEntry, $keywordRecord);
				$text = trim($this->stringValue($keywordRow, 'text', $keywordRecord));
				$wholeWord = $keywordRow['whole_word'] ?? null;
				if ($text === '' || mb_strlen($text) > 100 || preg_match('/[\x00-\x1F\x7F]/u', $text) === 1) {
					$violations[] = new MigrationViolation(
						$keywordRecord,
						'text',
						'A filter keyword is invalid.',
						'a non-empty keyword of at most 100 characters without control characters',
						$text === '' ? '(empty)' : mb_strlen($text) . ' characters',
					);
				}
				if (!is_bool($wholeWord)) {
					$violations[] = new MigrationViolation(
						$keywordRecord,
						'whole_word',
						'The whole_word flag must be a boolean.',
						'true or false',
						gettype($wholeWord),
					);
				}
				$normalizedKeyword = mb_strtolower($text, 'UTF-8');
				if (isset($seenKeywords[$normalizedKeyword])) {
					$violations[] = new MigrationViolation(
						$keywordRecord,
						'text',
						'A filter cannot repeat a keyword.',
						'each normalized keyword once',
						$text,
					);
				}
				$seenKeywords[$normalizedKeyword] = true;
			}
		}

		$createdAt = $this->timestamp($createdValue, $record, 'created_at', $violations);
		if ($expiresValue !== null) {
			$expiresAt = $this->timestamp($expiresValue, $record, 'expires_at', $violations);
			if ($createdAt !== null && $expiresAt !== null && $expiresAt <= $createdAt) {
				$violations[] = new MigrationViolation(
					$record,
					'expires_at',
					'A filter expiry must be after its creation.',
					'expires_at after created_at',
					$expiresValue . ' <= ' . $createdValue,
				);
			}
		}

		if (array_key_exists($id, $filterIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate keyword filter id in the export.',
				'unique filter id',
				$id,
			);
		}
		$filterIds[$id] = true;
		$rulesByUser[$userId] = ($rulesByUser[$userId] ?? 0) + 1;
	}

	/**
	 * Version 12 section: account moves. The event id is the Move
	 * activity id and therefore unique; actor and inbox URLs are
	 * bounded by the domain object. Processed-edge lists are resume
	 * state: every id must reference an exported following/follower
	 * row, without duplicates, so an interrupted migration resumes
	 * exactly where it stopped instead of re-applying edges.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, int> $counts
	 */
	private function validateVersionTwelve(
		array $dataset,
		array &$violations,
		array &$counts,
	): void
	{
		/** @var array<string, true> $followingIds */
		$followingIds = [];
		foreach ($this->optionalRecords($dataset, 'following') as $entry) {
			if (is_array($entry) && is_string($entry['id'] ?? null)) {
				$followingIds[$entry['id']] = true;
			}
		}
		/** @var array<string, true> $followerIds */
		$followerIds = [];
		foreach ($this->optionalRecords($dataset, 'followers') as $entry) {
			if (is_array($entry) && is_string($entry['id'] ?? null)) {
				$followerIds[$entry['id']] = true;
			}
		}

		/** @var array<string, true> $eventIds */
		$eventIds = [];
		$moveRows = 0;
		foreach ($this->optionalRecords($dataset, 'account_moves') as $index => $entry) {
			$moveRows++;
			$this->validateAccountMove(
				$this->record($entry, 'account_moves[' . $index . ']'),
				'account_moves[' . $index . ']',
				$violations,
				$followingIds,
				$followerIds,
				$eventIds,
			);
		}

		$counts['account_moves'] = $moveRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $followingIds
	 * @param array<string, true> $followerIds
	 * @param array<string, true> $eventIds
	 */
	private function validateAccountMove(
		array $row,
		string $record,
		array &$violations,
		array $followingIds,
		array $followerIds,
		array &$eventIds,
	): void
	{
		$eventId = $this->requiredString($row, 'event_id', $record);
		$originActor = $this->requiredString($row, 'origin_actor', $record);
		$targetActor = $this->requiredString($row, 'target_actor', $record);
		$targetInbox = $this->requiredString($row, 'target_inbox', $record);
		$direction = $this->requiredString($row, 'direction', $record);
		$state = $this->requiredString($row, 'state', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$updatedValue = $this->requiredString($row, 'updated_at', $record);

		$this->checkLength($record, 'event_id', $eventId, 512, $violations);
		$this->checkLength($record, 'origin_actor', $originActor, 512, $violations);
		$this->checkLength($record, 'target_actor', $targetActor, 512, $violations);
		$this->checkLength($record, 'target_inbox', $targetInbox, 512, $violations);
		$this->requireHttpUrl($record, 'event_id', $eventId, $violations);
		$this->requireHttpUrl($record, 'origin_actor', $originActor, $violations);
		$this->requireHttpUrl($record, 'target_actor', $targetActor, $violations);
		$this->requireHttpUrl($record, 'target_inbox', $targetInbox, $violations);

		if ($originActor === $targetActor) {
			$violations[] = new MigrationViolation(
				$record,
				'target_actor',
				'An account move cannot target its own origin actor.',
				'a different target actor',
				$targetActor,
			);
		}

		if (!in_array($direction, ['inbound', 'outbound'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'direction',
				'Unsupported account move direction.',
				'inbound or outbound',
				$direction,
			);
		}

		if (!in_array($state, ['pending', 'completed'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'state',
				'Unsupported account move state.',
				'pending or completed',
				$state,
			);
		}

		$processedOutgoing = $this->moveProcessedIds($row, 'processed_outgoing_ids', $record, $violations);
		foreach ($processedOutgoing as $processedId) {
			if (!array_key_exists($processedId, $followingIds)) {
				$violations[] = new MigrationViolation(
					$record,
					'processed_outgoing_ids',
					'Processed outgoing id does not reference an exported following row.',
					'a known following id',
					$processedId,
				);
			}
		}

		$processedFollowers = $this->moveProcessedIds($row, 'processed_follower_ids', $record, $violations);
		foreach ($processedFollowers as $processedId) {
			if (!array_key_exists($processedId, $followerIds)) {
				$violations[] = new MigrationViolation(
					$record,
					'processed_follower_ids',
					'Processed follower id does not reference an exported follower row.',
					'a known follower id',
					$processedId,
				);
			}
		}

		$createdAt = $this->timestamp($createdValue, $record, 'created_at', $violations);
		$updatedAt = $this->timestamp($updatedValue, $record, 'updated_at', $violations);
		if ($createdAt !== null && $updatedAt !== null && $updatedAt < $createdAt) {
			$violations[] = new MigrationViolation(
				$record,
				'updated_at',
				'An account move cannot be updated before it was created.',
				'updated_at >= created_at',
				$updatedValue . ' < ' . $createdValue,
			);
		}

		if (array_key_exists($eventId, $eventIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'event_id',
				'Duplicate account move event id in the export.',
				'unique event id',
				$eventId,
			);
		}
		$eventIds[$eventId] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @return list<string>
	 */
	private function moveProcessedIds(array $row, string $field, string $record, array &$violations): array
	{
		$value = $row[$field] ?? null;
		if ($value === null) {
			return [];
		}
		if (!is_array($value) || !array_is_list($value)) {
			$violations[] = new MigrationViolation(
				$record,
				$field,
				'Processed id lists must be lists.',
				'a list of ids',
				is_array($value) ? 'not a list' : gettype($value),
			);

			return [];
		}

		$ids = [];
		$seen = [];
		foreach ($value as $entry) {
			if (!is_string($entry) || $entry === '') {
				$violations[] = new MigrationViolation(
					$record,
					$field,
					'A processed id must be a non-empty string.',
					'non-empty string ids',
					is_string($entry) ? $entry : gettype($entry),
				);
				continue;
			}
			if (isset($seen[$entry])) {
				$violations[] = new MigrationViolation(
					$record,
					$field,
					'A processed id list cannot repeat an id.',
					'each id once',
					$entry,
				);
				continue;
			}
			$seen[$entry] = true;
			$ids[] = $entry;
		}

		return $ids;
	}

	/**
	 * Version 13 sections: moderation reports, actions and held posts.
	 * Report status/decision combinations mirror the domain state
	 * machine (open reports carry no decision, pending reports are
	 * unclaimed, finished reports name a moderator, resolved ones a
	 * decision). Actions reference exported reports when they carry
	 * one. Held posts resolve their author against the exported
	 * accounts and, once approved, their published post.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionThirteen(
		array $dataset,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, true> $reportIds */
		$reportIds = [];
		$reportRows = 0;
		foreach ($this->optionalRecords($dataset, 'reports') as $index => $entry) {
			$reportRows++;
			$this->validateReport(
				$this->record($entry, 'reports[' . $index . ']'),
				'reports[' . $index . ']',
				$violations,
				$postIds,
				$accountKeys,
				$reportIds,
			);
		}

		/** @var array<string, true> $actionIds */
		$actionIds = [];
		$actionRows = 0;
		foreach ($this->optionalRecords($dataset, 'moderation_actions') as $index => $entry) {
			$actionRows++;
			$this->validateModerationAction(
				$this->record($entry, 'moderation_actions[' . $index . ']'),
				'moderation_actions[' . $index . ']',
				$violations,
				$accountKeys,
				$reportIds,
				$actionIds,
			);
		}

		/** @var array<string, true> $heldPostIds */
		$heldPostIds = [];
		$heldPostRows = 0;
		foreach ($this->optionalRecords($dataset, 'held_posts') as $index => $entry) {
			$heldPostRows++;
			$this->validateHeldPost(
				$this->record($entry, 'held_posts[' . $index . ']'),
				'held_posts[' . $index . ']',
				$violations,
				$postIds,
				$accountKeys,
				$heldPostIds,
			);
		}

		$counts['reports'] = $reportRows;
		$counts['moderation_actions'] = $actionRows;
		$counts['held_posts'] = $heldPostRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $reportIds
	 */
	private function validateReport(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$reportIds,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$reporterId = $this->requiredString($row, 'reporter_id', $record);
		$targetType = $this->requiredString($row, 'target_type', $record);
		$targetId = $this->requiredString($row, 'target_id', $record);
		$reason = $this->requiredString($row, 'reason', $record);
		$comment = $this->nullableString($row, 'comment', $record);
		$evidence = $row['evidence'] ?? [];
		$status = $this->requiredString($row, 'status', $record);
		$decision = $this->nullableString($row, 'decision', $record);
		$moderatorId = $this->nullableString($row, 'moderator_id', $record);
		$resolution = $this->nullableString($row, 'resolution', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$updatedValue = $this->requiredString($row, 'updated_at', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'reporter_id', $reporterId, 512, $violations);
		$this->checkLength($record, 'target_id', $targetId, 512, $violations);
		if ($comment !== null) {
			$this->checkLength($record, 'comment', $comment, 2000, $violations);
		}
		if ($resolution !== null) {
			$this->checkLength($record, 'resolution', $resolution, 2000, $violations);
		}
		if ($moderatorId !== null) {
			$this->checkLength($record, 'moderator_id', $moderatorId, 255, $violations);
		}

		if (!in_array($targetType, ['post', 'actor', 'domain'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'target_type',
				'Unsupported report target type.',
				'post, actor or domain',
				$targetType,
			);
		} elseif ($targetType === 'post' && !$this->isHttpUrl($targetId) && !array_key_exists($targetId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'target_id',
				'Report points at a local post that is not in the export.',
				'a known post id or a remote object URL',
				$targetId,
			);
		}

		if (!in_array($reason, ['spam', 'harassment', 'hate', 'violence', 'misinformation', 'legal', 'other'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'reason',
				'Unsupported report reason.',
				'spam, harassment, hate, violence, misinformation, legal or other',
				$reason,
			);
		}

		if (!is_array($evidence) || !array_is_list($evidence)) {
			$violations[] = new MigrationViolation(
				$record,
				'evidence',
				'Report evidence must be a list.',
				'a list of evidence strings',
				is_array($evidence) ? 'not a list' : gettype($evidence),
			);
		} else {
			if (count($evidence) > 20) {
				$violations[] = new MigrationViolation(
					$record,
					'evidence',
					'A report has too many evidence entries.',
					'<= 20 entries',
					count($evidence) . ' entries',
				);
			}
			foreach ($evidence as $evidenceIndex => $entry) {
				$evidenceActual = is_string($entry) ? mb_strlen($entry) . ' characters' : gettype($entry);
				if (!is_string($entry) || mb_strlen($entry) > 2000) {
					$violations[] = new MigrationViolation(
						$record . '.evidence[' . $evidenceIndex . ']',
						'evidence',
						'A report evidence entry is invalid.',
						'a string of at most 2000 characters',
						$evidenceActual,
					);
				}
			}
		}

		$isOpen = in_array($status, ['pending', 'reviewing'], true);
		if (!in_array($status, ['pending', 'reviewing', 'resolved', 'rejected'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'status',
				'Unsupported report status.',
				'pending, reviewing, resolved or rejected',
				$status,
			);
		} else {
			if ($isOpen && $decision !== null) {
				$violations[] = new MigrationViolation(
					$record,
					'decision',
					'An open report cannot have a decision.',
					'no decision while open',
					$decision,
				);
			}
			if ($status === 'pending' && $moderatorId !== null) {
				$violations[] = new MigrationViolation(
					$record,
					'moderator_id',
					'A pending report cannot be claimed.',
					'no moderator while pending',
					$moderatorId,
				);
			}
			if (!$isOpen && $moderatorId === null) {
				$violations[] = new MigrationViolation(
					$record,
					'moderator_id',
					'A finished report needs a moderator.',
					'a moderator_id',
					null,
				);
			}
			if ($status === 'resolved' && $decision === null) {
				$violations[] = new MigrationViolation(
					$record,
					'decision',
					'A resolved report needs a decision.',
					'a decision',
					null,
				);
			}
		}

		if ($decision !== null && !in_array($decision, ['no_action', 'silence_actor', 'suspend_actor', 'block_domain'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'decision',
				'Unsupported moderation decision.',
				'no_action, silence_actor, suspend_actor or block_domain',
				$decision,
			);
		}

		if ($moderatorId !== null && !array_key_exists($moderatorId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'moderator_id',
				'Report moderator is not an exported account.',
				'a known local_user_id',
				$moderatorId,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);
		$this->timestamp($updatedValue, $record, 'updated_at', $violations);

		if (array_key_exists($id, $reportIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate report id in the export.',
				'unique report id',
				$id,
			);
		}
		$reportIds[$id] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $reportIds
	 * @param array<string, true> $actionIds
	 */
	private function validateModerationAction(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array $reportIds,
		array &$actionIds,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$kind = $this->requiredString($row, 'kind', $record);
		$target = $this->requiredString($row, 'target', $record);
		$reportId = $this->nullableString($row, 'report_id', $record);
		$moderatorId = $this->requiredString($row, 'moderator_id', $record);
		$note = $this->nullableString($row, 'note', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$reversedValue = $this->nullableString($row, 'reversed_at', $record);
		$reversedBy = $this->nullableString($row, 'reversed_by', $record);
		$reversalNote = $this->nullableString($row, 'reversal_note', $record);
		$publicComment = $this->nullableString($row, 'public_comment', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'target', $target, 512, $violations);
		$this->checkLength($record, 'moderator_id', $moderatorId, 255, $violations);
		if ($note !== null) {
			$this->checkLength($record, 'note', $note, 2000, $violations);
		}
		if ($publicComment !== null) {
			$this->checkLength($record, 'public_comment', $publicComment, 500, $violations);
		}
		if ($reversalNote !== null) {
			$this->checkLength($record, 'reversal_note', $reversalNote, 2000, $violations);
		}

		if (!in_array($kind, ['silence_actor', 'suspend_actor', 'block_domain'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'kind',
				'Unsupported moderation action kind.',
				'silence_actor, suspend_actor or block_domain',
				$kind,
			);
		}

		if (!array_key_exists($moderatorId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'moderator_id',
				'Action moderator is not an exported account.',
				'a known local_user_id',
				$moderatorId,
			);
		}

		if ($reportId !== null && !array_key_exists($reportId, $reportIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'report_id',
				'Action references a report that is not in the export.',
				'a known report id',
				$reportId,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);
		if ($reversedValue !== null) {
			$this->timestamp($reversedValue, $record, 'reversed_at', $violations);
		}
		if (($reversedValue === null) !== ($reversedBy === null)) {
			$violations[] = new MigrationViolation(
				$record,
				'reversed_at',
				'A moderation reversal needs a time and an actor.',
				'reversed_at and reversed_by together',
				($reversedValue === null ? 'reversed_by only' : 'reversed_at only'),
			);
		}

		if (array_key_exists($id, $actionIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate moderation action id in the export.',
				'unique action id',
				$id,
			);
		}
		$actionIds[$id] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $heldPostIds
	 */
	private function validateHeldPost(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$heldPostIds,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$authorId = $this->requiredString($row, 'author_id', $record);
		$reason = $this->requiredString($row, 'reason', $record);
		$status = $this->requiredString($row, 'status', $record);
		$postId = $this->nullableString($row, 'post_id', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$reviewedBy = $this->nullableString($row, 'reviewed_by', $record);
		$reviewedValue = $this->nullableString($row, 'reviewed_at', $record);
		$reviewNote = $this->nullableString($row, 'review_note', $record);
		$this->record($row['draft'] ?? null, $record . '.draft');

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'author_id', $authorId, 255, $violations);
		$this->checkLength($record, 'reason', $reason, 200, $violations);
		if ($reviewNote !== null) {
			$this->checkLength($record, 'review_note', $reviewNote, 2000, $violations);
		}
		if ($reviewedBy !== null) {
			$this->checkLength($record, 'reviewed_by', $reviewedBy, 255, $violations);
		}

		if (!array_key_exists($authorId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'author_id',
				'Held post points at an account that is not in the export.',
				'a known local_user_id',
				$authorId,
			);
		}

		if (!in_array($status, ['pending', 'reviewing', 'approved', 'rejected'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'status',
				'Unsupported held post status.',
				'pending, reviewing, approved or rejected',
				$status,
			);
		} else {
			if ($status === 'approved') {
				if ($postId === null || $postId === '') {
					$violations[] = new MigrationViolation(
						$record,
						'post_id',
						'An approved held post must name its published post.',
						'the published post id',
						null,
					);
				} elseif (!array_key_exists($postId, $postIds)) {
					$violations[] = new MigrationViolation(
						$record,
						'post_id',
						'Approved held post points at a post that is not in the export.',
						'a known post id',
						$postId,
					);
				}
			} elseif ($postId !== null) {
				$violations[] = new MigrationViolation(
					$record,
					'post_id',
					'An unapproved held post must not name a published post.',
					'no post_id unless approved',
					$postId,
				);
			}
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);
		if ($reviewedValue !== null) {
			$this->timestamp($reviewedValue, $record, 'reviewed_at', $violations);
		}
		if (($reviewedBy === null) !== ($reviewedValue === null)) {
			$violations[] = new MigrationViolation(
				$record,
				'reviewed_by',
				'A held post review needs a moderator and a time.',
				'reviewed_by and reviewed_at together',
				($reviewedBy === null ? 'reviewed_at only' : 'reviewed_by only'),
			);
		}

		if (array_key_exists($id, $heldPostIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate held post id in the export.',
				'unique held post id',
				$id,
			);
		}
		$heldPostIds[$id] = true;
	}

	/**
	 * Version 14 section: per-account profile metadata. One profile
	 * per exported account; names, summary, URLs and fields mirror
	 * the LocalActorProfile domain rules (absolute http(s) URLs only,
	 * bounded lengths and counts), so presentation survives the move
	 * instead of silently resetting to instance defaults.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionFourteen(
		array $dataset,
		array &$violations,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, true> $profiledUsers */
		$profiledUsers = [];
		$profileRows = 0;
		foreach ($this->optionalRecords($dataset, 'profile_metadata') as $index => $entry) {
			$profileRows++;
			$this->validateProfileMetadata(
				$this->record($entry, 'profile_metadata[' . $index . ']'),
				'profile_metadata[' . $index . ']',
				$violations,
				$accountKeys,
				$profiledUsers,
			);
		}

		$counts['profile_metadata'] = $profileRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $profiledUsers
	 */
	private function validateProfileMetadata(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$profiledUsers,
	): void
	{
		$userId = $this->requiredString($row, 'user_id', $record);
		$displayName = trim($this->stringValue($row, 'display_name', $record));
		$summary = $this->stringValue($row, 'summary', $record);
		$avatarUrl = $this->nullableString($row, 'avatar', $record);
		$headerUrl = $this->nullableString($row, 'header', $record);
		$attachments = $row['attachments'] ?? [];
		$fields = $row['fields'] ?? [];
		$locked = $row['locked'] ?? null;
		$hideCollections = $row['hide_collections'] ?? null;
		$createdValue = $this->nullableString($row, 'created_at', $record);
		$updatedValue = $this->requiredString($row, 'updated_at', $record);

		$this->checkLength($record, 'user_id', $userId, 255, $violations);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Profile points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}
		if (array_key_exists($userId, $profiledUsers)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'An account has more than one profile row in the export.',
				'one profile per account',
				$userId,
			);
		}
		$profiledUsers[$userId] = true;

		if ($displayName === '' || mb_strlen($displayName) > 255) {
			$violations[] = new MigrationViolation(
				$record,
				'display_name',
				'A local profile needs a bounded display name.',
				'a non-empty name up to 255 characters',
				$displayName === '' ? '(empty)' : mb_strlen($displayName) . ' characters',
			);
		}
		$this->checkLength($record, 'summary', $summary, 5000, $violations);

		foreach (['avatar' => $avatarUrl, 'header' => $headerUrl] as $field => $url) {
			if ($url !== null) {
				$this->profileUrl($url, $record, $field, $violations);
			}
		}

		if (!is_array($attachments) || !array_is_list($attachments)) {
			$violations[] = new MigrationViolation(
				$record,
				'attachments',
				'Profile attachments must be a list.',
				'a list of URLs',
				is_array($attachments) ? 'not a list' : gettype($attachments),
			);
		} else {
			if (count($attachments) > 8) {
				$violations[] = new MigrationViolation(
					$record,
					'attachments',
					'A local profile carries too many attachments.',
					'<= 8 attachments',
					count($attachments) . ' attachments',
				);
			}
			foreach ($attachments as $attachmentIndex => $attachmentUrl) {
				if (!is_string($attachmentUrl)) {
					$violations[] = new MigrationViolation(
						$record . '.attachments[' . $attachmentIndex . ']',
						'attachments',
						'A profile attachment needs an absolute URL.',
						'an absolute http(s) URL',
						gettype($attachmentUrl),
					);
					continue;
				}
				$this->profileUrl($attachmentUrl, $record . '.attachments[' . $attachmentIndex . ']', 'attachments', $violations);
			}
		}

		if (!is_array($fields) || !array_is_list($fields)) {
			$violations[] = new MigrationViolation(
				$record,
				'fields',
				'Profile fields must be a list.',
				'a list of fields',
				is_array($fields) ? 'not a list' : gettype($fields),
			);
		} else {
			if (count($fields) > 4) {
				$violations[] = new MigrationViolation(
					$record,
					'fields',
					'A local profile carries too many fields.',
					'<= 4 fields',
					count($fields) . ' fields',
				);
			}
			foreach ($fields as $fieldIndex => $fieldEntry) {
				$fieldRecord = $record . '.fields[' . $fieldIndex . ']';
				$fieldRow = $this->record($fieldEntry, $fieldRecord);
				$fieldName = trim($this->stringValue($fieldRow, 'name', $fieldRecord));
				$fieldValue = trim($this->stringValue($fieldRow, 'value', $fieldRecord));
				$verified = $fieldRow['verified'] ?? null;
				if ($fieldName === '' || mb_strlen($fieldName) > 255) {
					$violations[] = new MigrationViolation(
						$fieldRecord,
						'name',
						'A profile field needs a bounded name.',
						'a non-empty name up to 255 characters',
						$fieldName === '' ? '(empty)' : mb_strlen($fieldName) . ' characters',
					);
				}
				if ($fieldValue === '' || mb_strlen($fieldValue) > 1024) {
					$violations[] = new MigrationViolation(
						$fieldRecord,
						'value',
						'A profile field needs a bounded value.',
						'a non-empty value up to 1024 characters',
						$fieldValue === '' ? '(empty)' : mb_strlen($fieldValue) . ' characters',
					);
				}
				if (!is_bool($verified)) {
					$violations[] = new MigrationViolation(
						$fieldRecord,
						'verified',
						'The verified flag must be a boolean.',
						'true or false',
						gettype($verified),
					);
				}
			}
		}

		foreach (['locked' => $locked, 'hide_collections' => $hideCollections] as $flag => $value) {
			if (!is_bool($value)) {
				$violations[] = new MigrationViolation(
					$record,
					$flag,
					'The profile flag must be a boolean.',
					'true or false',
					gettype($value),
				);
			}
		}

		$this->timestamp($updatedValue, $record, 'updated_at', $violations);
		if ($createdValue !== null) {
			$this->timestamp($createdValue, $record, 'created_at', $violations);
		}
	}

	/**
	 * @param list<MigrationViolation> $violations
	 */
	private function profileUrl(string $url, string $record, string $field, array &$violations): void
	{
		$url = trim($url);
		if ($url === '' || mb_strlen($url) > 512) {
			$violations[] = new MigrationViolation(
				$record,
				$field,
				'A profile URL is empty or too long.',
				'a bounded absolute http(s) URL',
				$url === '' ? '(empty)' : mb_strlen($url) . ' characters',
			);

			return;
		}
		$this->requireHttpUrl($record, $field, $url, $violations);
	}

	/**
	 * Version 15 section: post-upload media processing state, one row
	 * per attachment. When the export carries a media section every
	 * row must reference one of its attachments; state, attempt count
	 * and error mirror the Attachment domain fields, so a queued
	 * poster/HLS pipeline resumes instead of resetting to ready.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, int> $counts
	 */
	private function validateVersionFifteen(
		array $dataset,
		array &$violations,
		array &$counts,
	): void
	{
		$mediaIds = null;
		if (array_key_exists('media', $dataset)) {
			$mediaIds = [];
			foreach ($this->optionalRecords($dataset, 'media') as $entry) {
				if (is_array($entry) && is_string($entry['attachment_id'] ?? null)) {
					$mediaIds[$entry['attachment_id']] = true;
				}
			}
		}

		/** @var array<string, true> $processedAttachments */
		$processedAttachments = [];
		$processingRows = 0;
		foreach ($this->optionalRecords($dataset, 'media_processing') as $index => $entry) {
			$processingRows++;
			$this->validateMediaProcessing(
				$this->record($entry, 'media_processing[' . $index . ']'),
				'media_processing[' . $index . ']',
				$violations,
				$mediaIds,
				$processedAttachments,
			);
		}

		$counts['media_processing'] = $processingRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true>|null $mediaIds known media ids, or null when the export has no media section
	 * @param array<string, true> $processedAttachments
	 */
	private function validateMediaProcessing(
		array $row,
		string $record,
		array &$violations,
		?array $mediaIds,
		array &$processedAttachments,
	): void
	{
		$attachmentId = $this->requiredString($row, 'attachment_id', $record);
		$state = $this->requiredString($row, 'state', $record);
		$attempts = $this->requiredInt($row, 'attempts', $record);
		$error = $this->nullableString($row, 'error', $record);

		$this->checkLength($record, 'attachment_id', $attachmentId, 512, $violations);
		if ($error !== null) {
			$this->checkLength($record, 'error', $error, 255, $violations);
		}

		if (!in_array($state, ['pending', 'processing', 'ready', 'failed', 'cancelled'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'state',
				'Unsupported media processing state.',
				'pending, processing, ready, failed or cancelled',
				$state,
			);
		}

		if ($attempts < 0) {
			$violations[] = new MigrationViolation(
				$record,
				'attempts',
				'Processing attempts cannot be negative.',
				'>= 0',
				$attempts,
			);
		}

		if ($mediaIds !== null && !array_key_exists($attachmentId, $mediaIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'attachment_id',
				'Processing state points at an attachment that is not in the exported media section.',
				'a known media attachment id',
				$attachmentId,
			);
		}

		if (array_key_exists($attachmentId, $processedAttachments)) {
			$violations[] = new MigrationViolation(
				$record,
				'attachment_id',
				'Duplicate processing row for this attachment in the export.',
				'one processing row per attachment',
				$attachmentId,
			);
		}
		$processedAttachments[$attachmentId] = true;
	}

	/**
	 * Version 16 sections: recommendation preferences, explicit
	 * feedback and consented interaction signals. Preferences are
	 * one row per exported account; feedback pairs are unique per
	 * schema primary key. Signals additionally require the exported
	 * behavioral consent of their owner whenever a preference row
	 * exists: signals recorded without consent must not cross over.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionSixteen(
		array $dataset,
		array &$violations,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, bool> $consentByUser */
		$consentByUser = [];
		$preferenceRows = 0;
		foreach ($this->optionalRecords($dataset, 'recommendation_preferences') as $index => $entry) {
			$preferenceRows++;
			$this->validateRecommendationPreference(
				$this->record($entry, 'recommendation_preferences[' . $index . ']'),
				'recommendation_preferences[' . $index . ']',
				$violations,
				$accountKeys,
				$consentByUser,
			);
		}

		/** @var array<string, true> $feedbackPairs */
		$feedbackPairs = [];
		$feedbackRows = 0;
		foreach ($this->optionalRecords($dataset, 'recommendation_feedback') as $index => $entry) {
			$feedbackRows++;
			$this->validateRecommendationFeedback(
				$this->record($entry, 'recommendation_feedback[' . $index . ']'),
				'recommendation_feedback[' . $index . ']',
				$violations,
				$accountKeys,
				$feedbackPairs,
			);
		}

		/** @var array<string, true> $signalIds */
		$signalIds = [];
		$signalRows = 0;
		foreach ($this->optionalRecords($dataset, 'recommendation_signals') as $index => $entry) {
			$signalRows++;
			$this->validateRecommendationSignal(
				$this->record($entry, 'recommendation_signals[' . $index . ']'),
				'recommendation_signals[' . $index . ']',
				$violations,
				$accountKeys,
				$consentByUser,
				$signalIds,
			);
		}

		$counts['recommendation_preferences'] = $preferenceRows;
		$counts['recommendation_feedback'] = $feedbackRows;
		$counts['recommendation_signals'] = $signalRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, bool> $consentByUser
	 */
	private function validateRecommendationPreference(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$consentByUser,
	): void
	{
		$userId = $this->requiredString($row, 'user_id', $record);
		$enabled = $row['enabled'] ?? null;
		$consent = $row['behavioral_consent'] ?? null;
		$interests = $row['interests'] ?? [];
		$languages = $row['languages'] ?? [];
		$updatedValue = $this->requiredString($row, 'updated_at', $record);

		$this->checkLength($record, 'user_id', $userId, 255, $violations);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Preference points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}
		if (array_key_exists($userId, $consentByUser)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'An account has more than one recommendation preference row in the export.',
				'one preference per account',
				$userId,
			);
		}

		foreach (['enabled' => $enabled, 'behavioral_consent' => $consent] as $flag => $value) {
			if (!is_bool($value)) {
				$violations[] = new MigrationViolation(
					$record,
					$flag,
					'The recommendation flag must be a boolean.',
					'true or false',
					gettype($value),
				);
			}
		}
		$consentByUser[$userId] = $consent === true;

		if (!is_array($interests) || !array_is_list($interests)) {
			$violations[] = new MigrationViolation(
				$record,
				'interests',
				'Recommendation interests must be a list.',
				'a list of interests',
				is_array($interests) ? 'not a list' : gettype($interests),
			);
		} else {
			if (count($interests) > 20) {
				$violations[] = new MigrationViolation(
					$record,
					'interests',
					'Recommendation interests are invalid.',
					'<= 20 interests',
					count($interests) . ' interests',
				);
			}
			$seenInterests = [];
			foreach ($interests as $interestIndex => $interest) {
				$interestRecord = $record . '.interests[' . $interestIndex . ']';
				if (!is_string($interest) || $interest === '' || mb_strlen($interest) > 100 || preg_match('/^[\p{L}\p{N}_]+$/u', $interest) !== 1) {
					$violations[] = new MigrationViolation(
						$interestRecord,
						'interests',
						'A recommendation interest is invalid.',
						'a normalized tag of at most 100 characters',
						is_string($interest) ? $interest : gettype($interest),
					);
					continue;
				}
				if (isset($seenInterests[$interest])) {
					$violations[] = new MigrationViolation(
						$interestRecord,
						'interests',
						'A recommendation cannot repeat an interest.',
						'each interest once',
						$interest,
					);
				}
				$seenInterests[$interest] = true;
			}
		}

		if (!is_array($languages) || !array_is_list($languages)) {
			$violations[] = new MigrationViolation(
				$record,
				'languages',
				'Recommendation languages must be a list.',
				'a list of language tags',
				is_array($languages) ? 'not a list' : gettype($languages),
			);
		} else {
			if (count($languages) > 10) {
				$violations[] = new MigrationViolation(
					$record,
					'languages',
					'Recommendation languages are invalid.',
					'<= 10 languages',
					count($languages) . ' languages',
				);
			}
			$seenLanguages = [];
			foreach ($languages as $languageIndex => $language) {
				$languageRecord = $record . '.languages[' . $languageIndex . ']';
				if (!is_string($language) || preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/D', $language) !== 1) {
					$violations[] = new MigrationViolation(
						$languageRecord,
						'languages',
						'A recommendation language tag is invalid.',
						'a lowercase BCP-47 tag',
						is_string($language) ? $language : gettype($language),
					);
					continue;
				}
				if (isset($seenLanguages[$language])) {
					$violations[] = new MigrationViolation(
						$languageRecord,
						'languages',
						'A recommendation cannot repeat a language.',
						'each language once',
						$language,
					);
				}
				$seenLanguages[$language] = true;
			}
		}

		$this->timestamp($updatedValue, $record, 'updated_at', $violations);
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $feedbackPairs
	 */
	private function validateRecommendationFeedback(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array &$feedbackPairs,
	): void
	{
		$userId = $this->requiredString($row, 'user_id', $record);
		$candidateId = $this->requiredString($row, 'candidate_id', $record);
		$action = $this->requiredString($row, 'action', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'user_id', $userId, 255, $violations);
		$this->checkLength($record, 'candidate_id', $candidateId, 700, $violations);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Feedback points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}

		if (!in_array($action, ['more', 'less', 'hide'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'action',
				'Unsupported recommendation feedback action.',
				'more, less or hide',
				$action,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		$pair = $userId . "\0" . $candidateId;
		if (array_key_exists($pair, $feedbackPairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'candidate_id',
				'The same account already gave feedback on this candidate in the export.',
				'one feedback per account and candidate',
				$userId . ' -> ' . $candidateId,
			);
		}
		$feedbackPairs[$pair] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, bool> $consentByUser
	 * @param array<string, true> $signalIds
	 */
	private function validateRecommendationSignal(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array $consentByUser,
		array &$signalIds,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$userId = $this->requiredString($row, 'user_id', $record);
		$kind = $this->requiredString($row, 'kind', $record);
		$candidateId = $this->requiredString($row, 'candidate_id', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'user_id', $userId, 255, $violations);
		$this->checkLength($record, 'candidate_id', $candidateId, 700, $violations);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Signal points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		} elseif (array_key_exists($userId, $consentByUser) && !$consentByUser[$userId]) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Signal was recorded without the owner\'s behavioral consent.',
				'behavioral_consent in the exported preference',
				$userId,
			);
		}

		if (!in_array($kind, ['impression', 'click', 'like', 'reply', 'repost', 'bookmark'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'kind',
				'Unsupported recommendation signal kind.',
				'impression, click, like, reply, repost or bookmark',
				$kind,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		if (array_key_exists($id, $signalIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate recommendation signal id in the export.',
				$id,
			);
		}
		$signalIds[$id] = true;
	}

	/**
	 * Version 17 section: AT Protocol publications — the mapping from
	 * one local post to the record it became on a linked PDS identity.
	 * The (local user, DID, post) triple is the primary key and
	 * (DID, record key) is unique, so both are duplicate-checked;
	 * the URI must be the at://did/collection/rkey of exactly that
	 * DID and record key, because peers address records by it.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionSeventeen(
		array $dataset,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, true> $publicationTriples */
		$publicationTriples = [];
		/** @var array<string, true> $publicationRecordKeys */
		$publicationRecordKeys = [];
		$publicationRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_publications') as $index => $entry) {
			$publicationRows++;
			$this->validateAtprotoPublication(
				$this->record($entry, 'atproto_publications[' . $index . ']'),
				'atproto_publications[' . $index . ']',
				$violations,
				$postIds,
				$accountKeys,
				$publicationTriples,
				$publicationRecordKeys,
			);
		}

		$counts['atproto_publications'] = $publicationRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $publicationTriples
	 * @param array<string, true> $publicationRecordKeys
	 */
	private function validateAtprotoPublication(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$publicationTriples,
		array &$publicationRecordKeys,
	): void
	{
		$userId = $this->requiredString($row, 'local_user_id', $record);
		$postId = $this->requiredString($row, 'post_id', $record);
		$accountDid = $this->requiredString($row, 'account_did', $record);
		$rkey = $this->requiredString($row, 'rkey', $record);
		$uri = $this->requiredString($row, 'uri', $record);
		$cid = $this->nullableString($row, 'cid', $record);
		$pdsUrl = $this->nullableString($row, 'pds_url', $record);
		$publishedValue = $this->requiredString($row, 'published_at', $record);

		$this->checkLength($record, 'local_user_id', $userId, 255, $violations);
		$this->checkLength($record, 'post_id', $postId, 64, $violations);
		$this->checkLength($record, 'account_did', $accountDid, 512, $violations);
		$this->checkLength($record, 'rkey', $rkey, 13, $violations);
		$this->checkLength($record, 'uri', $uri, 512, $violations);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'local_user_id',
				'Publication points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}

		if (!array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Publication points at a post that is not in the export.',
				'a known post id',
				$postId,
			);
		}

		if (preg_match('/^did:[a-z0-9]+:[A-Za-z0-9._:%-]+$/', $accountDid) !== 1) {
			$violations[] = new MigrationViolation(
				$record,
				'account_did',
				'An AT Protocol publication needs a valid DID.',
				'a did:method:identifier value',
				$accountDid,
			);
		}

		$expectedPrefix = 'at://' . $accountDid . '/';
		$uriRemainder = str_starts_with($uri, $expectedPrefix) ? substr($uri, strlen($expectedPrefix)) : null;
		if ($uriRemainder === null || !str_ends_with($uriRemainder, '/' . $rkey) || substr_count($uriRemainder, '/') !== 1) {
			$violations[] = new MigrationViolation(
				$record,
				'uri',
				'The publication URI must be the record URI for its DID and record key.',
				'at://<account_did>/<collection>/<rkey>',
				$uri,
			);
		}

		if ($cid !== null && ($cid === '' || trim($cid) !== $cid)) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'An AT Protocol publication needs a valid CID when one is available.',
				'a non-empty CID without surrounding whitespace',
				$cid,
			);
		} elseif ($cid !== null) {
			$this->checkLength($record, 'cid', $cid, 256, $violations);
		}

		if ($pdsUrl !== null) {
			$this->checkLength($record, 'pds_url', $pdsUrl, 512, $violations);
			$parts = parse_url($pdsUrl);
			if ($parts === false
				|| !isset($parts['scheme'], $parts['host'])
				|| !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
				|| (string) $parts['host'] === ''
				|| isset($parts['user'])
				|| isset($parts['pass'])
				|| isset($parts['query'])
				|| isset($parts['fragment'])
			) {
				$violations[] = new MigrationViolation(
					$record,
					'pds_url',
					'An AT Protocol publication needs a valid PDS URL.',
					'an absolute http(s) URL without credentials, query or fragment',
					$pdsUrl,
				);
			}
		}

		$this->timestamp($publishedValue, $record, 'published_at', $violations);

		$triple = $userId . "\0" . $accountDid . "\0" . $postId;
		if (array_key_exists($triple, $publicationTriples)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Duplicate publication for this account, DID and post in the export.',
				'one publication per account, DID and post',
				$userId . ' -> ' . $postId,
			);
		}
		$publicationTriples[$triple] = true;

		$recordKey = $accountDid . "\0" . $rkey;
		if (array_key_exists($recordKey, $publicationRecordKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'rkey',
				'Two publications share one DID record key in the export.',
				'one record per DID and record key',
				$accountDid . '/' . $rkey,
			);
		}
		$publicationRecordKeys[$recordKey] = true;
	}

	/**
	 * Version 18 sections: inbound AT Protocol sync state. One
	 * checkpoint per source, remote records keyed by (source, URI)
	 * with the URI derived from its DID/collection/rkey (the domain
	 * object's own rule), and one remote account row per (source,
	 * DID) whose active flag must match its availability status.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, int> $counts
	 */
	private function validateVersionEighteen(
		array $dataset,
		array &$violations,
		array &$counts,
	): void
	{
		/** @var array<string, true> $checkpointSources */
		$checkpointSources = [];
		$checkpointRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_sync_checkpoints') as $index => $entry) {
			$checkpointRows++;
			$this->validateSyncCheckpoint(
				$this->record($entry, 'atproto_sync_checkpoints[' . $index . ']'),
				'atproto_sync_checkpoints[' . $index . ']',
				$violations,
				$checkpointSources,
			);
		}

		/** @var array<string, true> $remoteRecordKeys */
		$remoteRecordKeys = [];
		$remoteRecordRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_remote_records') as $index => $entry) {
			$remoteRecordRows++;
			$this->validateRemoteRecord(
				$this->record($entry, 'atproto_remote_records[' . $index . ']'),
				'atproto_remote_records[' . $index . ']',
				$violations,
				$remoteRecordKeys,
			);
		}

		/** @var array<string, true> $remoteAccountKeys */
		$remoteAccountKeys = [];
		/** @var array<string, true> $remoteHandles */
		$remoteHandles = [];
		$remoteAccountRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_remote_accounts') as $index => $entry) {
			$remoteAccountRows++;
			$this->validateRemoteAccount(
				$this->record($entry, 'atproto_remote_accounts[' . $index . ']'),
				'atproto_remote_accounts[' . $index . ']',
				$violations,
				$remoteAccountKeys,
				$remoteHandles,
			);
		}

		$counts['atproto_sync_checkpoints'] = $checkpointRows;
		$counts['atproto_remote_records'] = $remoteRecordRows;
		$counts['atproto_remote_accounts'] = $remoteAccountRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $checkpointSources
	 */
	private function validateSyncCheckpoint(
		array $row,
		string $record,
		array &$violations,
		array &$checkpointSources,
	): void
	{
		$source = $this->requiredString($row, 'source', $record);
		$cursor = $this->nullableString($row, 'cursor', $record);
		$lastSequence = $row['last_sequence'] ?? null;
		$lastEventValue = $this->nullableString($row, 'last_event_at', $record);
		$lastAttemptValue = $this->requiredString($row, 'last_attempt_at', $record);
		$lastError = $this->nullableString($row, 'last_error', $record);
		$stale = $row['stale'] ?? null;
		$reconcileRequired = $row['reconcile_required'] ?? null;

		$this->checkLength($record, 'source', $source, 64, $violations);
		if ($cursor !== null && ($cursor === '' || mb_strlen($cursor) > 2048)) {
			$violations[] = new MigrationViolation(
				$record,
				'cursor',
				'A sync cursor is invalid.',
				'null or a bounded non-empty cursor',
				$cursor === '' ? '(empty)' : mb_strlen($cursor) . ' characters',
			);
		}
		if ($lastError !== null && ($lastError === '' || mb_strlen($lastError) > 500)) {
			$violations[] = new MigrationViolation(
				$record,
				'last_error',
				'A sync error message is invalid.',
				'null or a bounded non-empty message',
				$lastError === '' ? '(empty)' : mb_strlen($lastError) . ' characters',
			);
		}
		if ($lastSequence !== null && (!is_int($lastSequence) || $lastSequence < 0)) {
			$violations[] = new MigrationViolation(
				$record,
				'last_sequence',
				'A sync sequence cannot be negative.',
				'>= 0 or null',
				is_int($lastSequence) ? $lastSequence : gettype($lastSequence),
			);
		}

		foreach (['stale' => $stale, 'reconcile_required' => $reconcileRequired] as $flag => $value) {
			if (!is_bool($value)) {
				$violations[] = new MigrationViolation(
					$record,
					$flag,
					'The checkpoint flag must be a boolean.',
					'true or false',
					gettype($value),
				);
			}
		}

		if ($lastEventValue !== null) {
			$this->timestamp($lastEventValue, $record, 'last_event_at', $violations);
		}
		$this->timestamp($lastAttemptValue, $record, 'last_attempt_at', $violations);

		if (array_key_exists($source, $checkpointSources)) {
			$violations[] = new MigrationViolation(
				$record,
				'source',
				'Duplicate sync checkpoint source in the export.',
				'one checkpoint per source',
				$source,
			);
		}
		$checkpointSources[$source] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $remoteRecordKeys
	 */
	private function validateRemoteRecord(
		array $row,
		string $record,
		array &$violations,
		array &$remoteRecordKeys,
	): void
	{
		$source = $this->requiredString($row, 'source', $record);
		$did = $this->requiredString($row, 'did', $record);
		$collection = $this->requiredString($row, 'collection', $record);
		$rkey = $this->requiredString($row, 'rkey', $record);
		$uri = $this->requiredString($row, 'uri', $record);
		$cid = $this->nullableString($row, 'cid', $record);
		$rev = $this->nullableString($row, 'rev', $record);
		$sequence = $row['sequence'] ?? null;
		$recordBody = $row['record'] ?? null;
		$deleted = $row['deleted'] ?? null;
		$publishedValue = $this->nullableString($row, 'published_at', $record);
		$receivedValue = $this->requiredString($row, 'received_at', $record);
		$updatedValue = $this->requiredString($row, 'updated_at', $record);
		$labels = $row['labels'] ?? [];

		$this->checkLength($record, 'source', $source, 64, $violations);
		$this->checkLength($record, 'did', $did, 512, $violations);
		$this->checkLength($record, 'collection', $collection, 128, $violations);
		$this->checkLength($record, 'rkey', $rkey, 512, $violations);
		$this->checkLength($record, 'uri', $uri, 512, $violations);

		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A remote record needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		}
		if (!AtprotoIdentifiers::isCollection($collection)) {
			$violations[] = new MigrationViolation(
				$record,
				'collection',
				'A remote record needs a valid collection.',
				'a dotted collection NSID',
				$collection,
			);
		}
		if (!AtprotoIdentifiers::isRkey($rkey)) {
			$violations[] = new MigrationViolation(
				$record,
				'rkey',
				'A remote record needs a valid record key.',
				'a bounded record key',
				$rkey,
			);
		}
		if ($uri !== AtprotoIdentifiers::uri($did, $collection, $rkey)) {
			$violations[] = new MigrationViolation(
				$record,
				'uri',
				'A remote record URI must match its repository identifiers.',
				AtprotoIdentifiers::uri($did, $collection, $rkey),
				$uri,
			);
		}

		if ($cid !== null && ($cid === '' || trim($cid) !== $cid || mb_strlen($cid) > 256)) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'A remote record CID is invalid.',
				'null or a bounded CID without surrounding whitespace',
				$cid,
			);
		}
		if ($rev !== null) {
			$this->checkLength($record, 'rev', $rev, 64, $violations);
		}
		if ($sequence !== null && (!is_int($sequence) || $sequence < 0)) {
			$violations[] = new MigrationViolation(
				$record,
				'sequence',
				'A remote record sequence cannot be negative.',
				'>= 0 or null',
				is_int($sequence) ? $sequence : gettype($sequence),
			);
		}

		if (!is_bool($deleted)) {
			$violations[] = new MigrationViolation(
				$record,
				'deleted',
				'The deleted flag must be a boolean.',
				'true or false',
				gettype($deleted),
			);
		} elseif (!$deleted && (!is_array($recordBody) || $recordBody === [])) {
			$violations[] = new MigrationViolation(
				$record,
				'record',
				'A live remote record needs a body.',
				'a non-empty record object unless deleted',
				is_array($recordBody) ? '(empty)' : gettype($recordBody),
			);
		}

		if (!is_array($labels) || !array_is_list($labels)) {
			$violations[] = new MigrationViolation(
				$record,
				'labels',
				'Remote record labels must be a list.',
				'a list of labels',
				is_array($labels) ? 'not a list' : gettype($labels),
			);
		} else {
			foreach ($labels as $labelIndex => $labelEntry) {
				$labelRecord = $record . '.labels[' . $labelIndex . ']';
				$labelRow = $this->record($labelEntry, $labelRecord);
				$labelValue = trim($this->stringValue($labelRow, 'value', $labelRecord));
				$labelerDid = $this->requiredString($labelRow, 'labeler_did', $labelRecord);
				if ($labelValue === '' || mb_strlen($labelValue) > 64) {
					$violations[] = new MigrationViolation(
						$labelRecord,
						'value',
						'An AT Protocol label needs a bounded value.',
						'a non-empty value up to 64 characters',
						$labelValue === '' ? '(empty)' : mb_strlen($labelValue) . ' characters',
					);
				}
				if (!AtprotoIdentifiers::isDid($labelerDid)) {
					$violations[] = new MigrationViolation(
						$labelRecord,
						'labeler_did',
						'An AT Protocol label needs a valid labeler DID.',
						'a did:method:identifier value',
						$labelerDid,
					);
				}
				$subject = $this->nullableString($labelRow, 'subject', $labelRecord);
				if ($subject !== null && !AtprotoIdentifiers::isAtUri($subject) && !AtprotoIdentifiers::isDid($subject)) {
					$violations[] = new MigrationViolation(
						$labelRecord,
						'subject',
						'An AT Protocol label subject must be an AT URI or a DID.',
						'an AT URI or DID',
						$subject,
					);
				}
				$negated = $labelRow['negated'] ?? false;
				if (!is_bool($negated)) {
					$violations[] = new MigrationViolation(
						$labelRecord,
						'negated',
						'The negated flag must be a boolean.',
						'true or false',
						gettype($negated),
					);
				}
				$labelExpires = $this->nullableString($labelRow, 'expires_at', $labelRecord);
				if ($labelExpires !== null) {
					$this->timestamp($labelExpires, $labelRecord, 'expires_at', $violations);
				}
			}
		}

		if ($publishedValue !== null) {
			$this->timestamp($publishedValue, $record, 'published_at', $violations);
		}
		$this->timestamp($receivedValue, $record, 'received_at', $violations);
		$this->timestamp($updatedValue, $record, 'updated_at', $violations);

		$key = $source . "\0" . $uri;
		if (array_key_exists($key, $remoteRecordKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'uri',
				'Duplicate remote record for this source and URI in the export.',
				'one record per source and URI',
				$source . ' ' . $uri,
			);
		}
		$remoteRecordKeys[$key] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $remoteAccountKeys
	 * @param array<string, true> $remoteHandles
	 */
	private function validateRemoteAccount(
		array $row,
		string $record,
		array &$violations,
		array &$remoteAccountKeys,
		array &$remoteHandles,
	): void
	{
		$source = $this->requiredString($row, 'source', $record);
		$did = $this->requiredString($row, 'did', $record);
		$handle = $this->nullableString($row, 'handle', $record);
		$status = $this->requiredString($row, 'status', $record);
		$active = $row['active'] ?? null;
		$updatedValue = $this->requiredString($row, 'updated_at', $record);

		$this->checkLength($record, 'source', $source, 64, $violations);
		$this->checkLength($record, 'did', $did, 512, $violations);

		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A remote account needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		}
		if ($handle !== null && !AtprotoIdentifiers::isHandle($handle)) {
			$violations[] = new MigrationViolation(
				$record,
				'handle',
				'A remote account handle is invalid.',
				'a dotted handle of at most 253 characters',
				$handle,
			);
		}

		if (!in_array($status, ['active', 'deactivated', 'suspended', 'deleted', 'takedown'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'status',
				'Unsupported remote account status.',
				'active, deactivated, suspended, deleted or takedown',
				$status,
			);
		} elseif (!is_bool($active)) {
			$violations[] = new MigrationViolation(
				$record,
				'active',
				'The active flag must be a boolean.',
				'true or false',
				gettype($active),
			);
		} elseif ($active !== ($status === 'active')) {
			$violations[] = new MigrationViolation(
				$record,
				'active',
				'A remote account active flag must match its status.',
				'active exactly when status is active',
				$status . ' / ' . ($active ? 'true' : 'false'),
			);
		}

		$this->timestamp($updatedValue, $record, 'updated_at', $violations);

		$key = $source . "\0" . $did;
		if (array_key_exists($key, $remoteAccountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'Duplicate remote account for this source and DID in the export.',
				'one account row per source and DID',
				$source . ' ' . $did,
			);
		}
		$remoteAccountKeys[$key] = true;

		if ($handle !== null) {
			$handleKey = $source . "\0" . $handle;
			if (array_key_exists($handleKey, $remoteHandles)) {
				$violations[] = new MigrationViolation(
					$record,
					'handle',
					'Two remote accounts share one handle for this source in the export.',
					'one account per source and handle',
					$source . ' ' . $handle,
				);
			}
			$remoteHandles[$handleKey] = true;
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<int, true> $eventSeqs
	 */
	private function validatePdsEvent(
		array $row,
		string $record,
		array &$violations,
		array &$eventSeqs,
	): void
	{
		$seq = $this->requiredInt($row, 'seq', $record);
		$did = $this->requiredString($row, 'did', $record);
		$commitCid = $this->stringValue($row, 'commit_cid', $record);
		$rev = $this->stringValue($row, 'rev', $record);
		$sinceRev = $this->stringValue($row, 'since_rev', $record);
		$ops = $row['ops'] ?? [];
		$blocks = $row['blocks'] ?? '';
		$blobs = $row['blobs'] ?? [];
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'did', $did, 255, $violations);
		$this->checkLength($record, 'commit_cid', $commitCid, 255, $violations);
		$this->checkLength($record, 'rev', $rev, 64, $violations);
		$this->checkLength($record, 'since_rev', $sinceRev, 64, $violations);

		if ($seq < 0) {
			$violations[] = new MigrationViolation(
				$record,
				'seq',
				'A firehose sequence cannot be negative.',
				'>= 0',
				$seq,
			);
		}
		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A firehose event needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		}

		if ($rev === '' && ($commitCid !== '' || $sinceRev !== 'deleted' || $ops !== [] || $blocks !== '' || $blobs !== [])) {
			$violations[] = new MigrationViolation(
				$record,
				'rev',
				'An account deletion event has an invalid payload.',
				'empty commit fields with deleted since_rev',
				$rev,
			);
		}
		if ($rev !== '' && $commitCid === '') {
			$violations[] = new MigrationViolation(
				$record,
				'commit_cid',
				'A repository commit event needs a commit CID.',
				'a commit CID',
				$commitCid,
			);
		}
		if ($commitCid !== '') {
			$this->requireCid($commitCid, $record, 'commit_cid', $violations);
		}

		if (!is_array($ops) || !array_is_list($ops)) {
			$violations[] = new MigrationViolation(
				$record,
				'ops',
				'Firehose ops must be a list.',
				'a list of operations',
				is_array($ops) ? 'not a list' : gettype($ops),
			);
		} else {
			foreach ($ops as $opIndex => $opEntry) {
				$opRecord = $record . '.ops[' . $opIndex . ']';
				$opRow = $this->record($opEntry, $opRecord);
				$this->requiredString($opRow, 'action', $opRecord);
				$this->requiredString($opRow, 'path', $opRecord);
				$opCid = $this->nullableString($opRow, 'cid', $opRecord);
				if ($opCid !== null) {
					$this->requireCid($opCid, $opRecord, 'cid', $violations);
				}
			}
		}

		if (!is_string($blocks)) {
			$violations[] = new MigrationViolation(
				$record,
				'blocks',
				'Firehose blocks must be a base64 string.',
				'base64-encoded CAR bytes',
				gettype($blocks),
			);
		} elseif ($blocks !== '' && base64_decode($blocks, true) === false) {
			$violations[] = new MigrationViolation(
				$record,
				'blocks',
				'Firehose blocks must be base64.',
				'base64-encoded CAR bytes',
				'not base64',
			);
		}

		if (!is_array($blobs) || !array_is_list($blobs)) {
			$violations[] = new MigrationViolation(
				$record,
				'blobs',
				'Firehose blobs must be a list.',
				'a list of blob CIDs',
				is_array($blobs) ? 'not a list' : gettype($blobs),
			);
		} else {
			foreach ($blobs as $blobIndex => $blobCid) {
				if (!is_string($blobCid)) {
					$violations[] = new MigrationViolation(
						$record . '.blobs[' . $blobIndex . ']',
						'blobs',
						'A firehose blob reference must be a CID string.',
						'a CID string',
						gettype($blobCid),
					);
				} else {
					$this->requireCid($blobCid, $record . '.blobs[' . $blobIndex . ']', 'blobs', $violations);
				}
			}
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		if (array_key_exists($seq, $eventSeqs)) {
			$violations[] = new MigrationViolation(
				$record,
				'seq',
				'Duplicate firehose sequence in the export.',
				'unique sequence',
				$seq,
			);
		}
		$eventSeqs[$seq] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $sequenceNames
	 */
	private function validatePdsSequence(
		array $row,
		string $record,
		array &$violations,
		array &$sequenceNames,
	): void
	{
		$name = $this->requiredString($row, 'name', $record);
		$value = $this->requiredInt($row, 'value', $record);

		$this->checkLength($record, 'name', $name, 32, $violations);
		if ($value < 0) {
			$violations[] = new MigrationViolation(
				$record,
				'value',
				'A sequence value cannot be negative.',
				'>= 0',
				$value,
			);
		}

		if (array_key_exists($name, $sequenceNames)) {
			$violations[] = new MigrationViolation(
				$record,
				'name',
				'Duplicate PDS sequence name in the export.',
				'unique sequence name',
				$name,
			);
		}
		$sequenceNames[$name] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true>|null $identityDids
	 * @param array<string, true> $plcKeys
	 * @param array<string, true> $plcSeqs
	 */
	private function validatePdsPlcOperation(
		array $row,
		string $record,
		array &$violations,
		?array $identityDids,
		array &$plcKeys,
		array &$plcSeqs,
	): void
	{
		$did = $this->requiredString($row, 'did', $record);
		$cid = $this->requiredString($row, 'cid', $record);
		$seq = $this->requiredInt($row, 'seq', $record);
		$cbor = $this->requiredString($row, 'operation_cbor', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'did', $did, 255, $violations);
		$this->checkLength($record, 'cid', $cid, 255, $violations);
		$this->requireCid($cid, $record, 'cid', $violations);

		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A PLC operation needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		} elseif ($identityDids !== null && !array_key_exists($did, $identityDids)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'PLC operation points at a DID that is not in the exported identities.',
				'an exported identity DID',
				$did,
			);
		}

		if ($seq < 0) {
			$violations[] = new MigrationViolation(
				$record,
				'seq',
				'A PLC operation sequence cannot be negative.',
				'>= 0',
				$seq,
			);
		}

		$decoded = base64_decode($cbor, true);
		if ($decoded === false || $decoded === '') {
			$violations[] = new MigrationViolation(
				$record,
				'operation_cbor',
				'A PLC operation body must be non-empty base64.',
				'base64-encoded operation bytes',
				$cbor === '' ? '(empty)' : 'not base64',
			);
		} elseif (Cid::forData($decoded)->toString() !== $cid) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'The PLC operation CID does not match its exported bytes.',
				'the CID of operation_cbor',
				$cid,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		$key = $did . "\0" . $cid;
		if (array_key_exists($key, $plcKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'Duplicate PLC operation for this DID and CID in the export.',
				'one operation per DID and CID',
				$did . ' ' . $cid,
			);
		}
		$plcKeys[$key] = true;

		$seqKey = $did . "\0" . $seq;
		if (array_key_exists($seqKey, $plcSeqs)) {
			$violations[] = new MigrationViolation(
				$record,
				'seq',
				'Two PLC operations share one sequence for this DID in the export.',
				'one operation per DID and sequence',
				$did . '#' . $seq,
			);
		}
		$plcSeqs[$seqKey] = true;
	}

	/**
	 * @param list<MigrationViolation> $violations
	 */
	private function requireCid(string $cid, string $record, string $field, array &$violations): void
	{
		try {
			Cid::fromString($cid);
		} catch (\Throwable) {
			$violations[] = new MigrationViolation(
				$record,
				$field,
				'Not a parseable CID.',
				'a CID string',
				$cid,
			);
		}
	}

	/**
	 * Version 19 sections: native PDS state. Identities resolve their
	 * local user; keys, records, commits and blobs resolve their DID
	 * against the exported identities when that section is present.
	 * Record/commit/PLC-operation CIDs must be the content hash of
	 * their exported bytes, commit chains must link by sequence, and
	 * blob references must resolve to exported blobs and records.
	 * Sealed private keys are shape-checked only — never unsealed.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionNineteen(
		array $dataset,
		array &$violations,
		array $accountKeys,
		array &$counts,
	): void
	{
		$identityDids = array_key_exists('atproto_pds_identities', $dataset) ? [] : null;
		$identityUsers = [];
		$identityHandles = [];
		$identityCount = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_pds_identities') as $index => $entry) {
			$identityCount++;
			$this->validatePdsIdentity(
				$this->record($entry, 'atproto_pds_identities[' . $index . ']'),
				'atproto_pds_identities[' . $index . ']',
				$violations,
				$accountKeys,
				$identityDids,
				$identityUsers,
				$identityHandles,
			);
		}

		/** @var array<string, array{did: string, role: string}>|null $keysById */
		$keysById = null;
		if (array_key_exists('atproto_pds_keys', $dataset)) {
			$keysById = [];
			foreach ($this->optionalRecords($dataset, 'atproto_pds_keys') as $entry) {
				if (is_array($entry) && is_string($entry['id'] ?? null) && is_string($entry['did'] ?? null) && is_string($entry['role'] ?? null)) {
					$keysById[$entry['id']] = ['did' => $entry['did'], 'role' => $entry['role']];
				}
			}
		}
		if ($identityDids !== null && $keysById !== null) {
			foreach ($this->optionalRecords($dataset, 'atproto_pds_identities') as $entry) {
				if (!is_array($entry)) {
					continue;
				}
				$didValue = is_string($entry['did'] ?? null) ? $entry['did'] : '';
				foreach (['signing_key_id', 'rotation_key_id'] as $keyField) {
					$keyId = $entry[$keyField] ?? null;
					if (is_string($keyId) && $keyId !== '') {
						$known = $keysById[$keyId] ?? null;
						$expectedRole = $keyField === 'signing_key_id' ? 'signing' : 'rotation';
						if ($known === null || $known['did'] !== $didValue || $known['role'] !== $expectedRole) {
							$violations[] = new MigrationViolation(
								'atproto_pds_identities',
								$keyField,
								'Identity key id does not reference an exported key for this DID and role.',
								'a signing/rotation key of this DID',
								$keyId,
							);
						}
					}
				}
			}
		}

		$keyIds = [];
		$keyRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_pds_keys') as $index => $entry) {
			$keyRows++;
			$this->validatePdsKey(
				$this->record($entry, 'atproto_pds_keys[' . $index . ']'),
				'atproto_pds_keys[' . $index . ']',
				$violations,
				$accountKeys,
				$identityDids,
				$keyIds,
			);
		}

		$recordKeys = [];
		/** @var array<string, string> $recordCids */
		$recordCids = [];
		$recordRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_pds_records') as $index => $entry) {
			$recordRows++;
			$this->validatePdsRecord(
				$this->record($entry, 'atproto_pds_records[' . $index . ']'),
				'atproto_pds_records[' . $index . ']',
				$violations,
				$identityDids,
				$recordKeys,
				$recordCids,
			);
		}

		/** @var array<string, true> $commitKeys */
		$commitKeys = [];
		/** @var array<string, true> $commitSeqs */
		$commitSeqs = [];
		/** @var array<string, list<array{seq: int, cid: string, prev: ?string, record: string}>> $commitsByDid */
		$commitsByDid = [];
		$commitRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_pds_commits') as $index => $entry) {
			$commitRows++;
			$this->validatePdsCommit(
				$this->record($entry, 'atproto_pds_commits[' . $index . ']'),
				'atproto_pds_commits[' . $index . ']',
				$violations,
				$identityDids,
				$keysById,
				$commitKeys,
				$commitSeqs,
				$commitsByDid,
			);
		}
		$this->validatePdsCommitChains($commitsByDid, $violations);

		/** @var array<string, true> $blobKeys */
		$blobKeys = [];
		$blobRows = 0;
		$hasBlobs = array_key_exists('atproto_pds_blobs', $dataset);
		foreach ($this->optionalRecords($dataset, 'atproto_pds_blobs') as $index => $entry) {
			$blobRows++;
			$this->validatePdsBlob(
				$this->record($entry, 'atproto_pds_blobs[' . $index . ']'),
				'atproto_pds_blobs[' . $index . ']',
				$violations,
				$identityDids,
				$blobKeys,
			);
		}

		/** @var array<string, true> $blobRefKeys */
		$blobRefKeys = [];
		$blobRefRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_pds_blob_refs') as $index => $entry) {
			$blobRefRows++;
			$this->validatePdsBlobReference(
				$this->record($entry, 'atproto_pds_blob_refs[' . $index . ']'),
				'atproto_pds_blob_refs[' . $index . ']',
				$violations,
				$hasBlobs ? $blobKeys : null,
				$recordCids,
				$blobRefKeys,
			);
		}

		/** @var array<int, true> $eventSeqs */
		$eventSeqs = [];
		$eventRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_pds_events') as $index => $entry) {
			$eventRows++;
			$this->validatePdsEvent(
				$this->record($entry, 'atproto_pds_events[' . $index . ']'),
				'atproto_pds_events[' . $index . ']',
				$violations,
				$eventSeqs,
			);
		}

		/** @var array<string, true> $sequenceNames */
		$sequenceNames = [];
		$sequenceRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_pds_sequences') as $index => $entry) {
			$sequenceRows++;
			$this->validatePdsSequence(
				$this->record($entry, 'atproto_pds_sequences[' . $index . ']'),
				'atproto_pds_sequences[' . $index . ']',
				$violations,
				$sequenceNames,
			);
		}

		/** @var array<string, true> $plcKeys */
		$plcKeys = [];
		/** @var array<string, true> $plcSeqs */
		$plcSeqs = [];
		$plcRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_pds_plc_operations') as $index => $entry) {
			$plcRows++;
			$this->validatePdsPlcOperation(
				$this->record($entry, 'atproto_pds_plc_operations[' . $index . ']'),
				'atproto_pds_plc_operations[' . $index . ']',
				$violations,
				$identityDids,
				$plcKeys,
				$plcSeqs,
			);
		}

		$counts['atproto_pds_identities'] = $identityCount;
		$counts['atproto_pds_keys'] = $keyRows;
		$counts['atproto_pds_records'] = $recordRows;
		$counts['atproto_pds_commits'] = $commitRows;
		$counts['atproto_pds_blobs'] = $blobRows;
		$counts['atproto_pds_blob_refs'] = $blobRefRows;
		$counts['atproto_pds_events'] = $eventRows;
		$counts['atproto_pds_sequences'] = $sequenceRows;
		$counts['atproto_pds_plc_operations'] = $plcRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true>|null $identityDids exported identity DIDs, or null when the section is absent
	 * @param array<string, true> $identityUsers
	 * @param array<string, true> $identityHandles
	 */
	private function validatePdsIdentity(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		?array &$identityDids,
		array &$identityUsers,
		array &$identityHandles,
	): void
	{
		$userId = $this->requiredString($row, 'local_user_id', $record);
		$did = $this->requiredString($row, 'did', $record);
		$handle = $this->requiredString($row, 'handle', $record);
		$signingKeyId = $this->requiredString($row, 'signing_key_id', $record);
		$rotationKeyId = $this->requiredString($row, 'rotation_key_id', $record);
		$headCid = $this->nullableString($row, 'head_cid', $record);
		$headRev = $this->nullableString($row, 'head_rev', $record);
		$seq = $this->requiredInt($row, 'seq', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$updatedValue = $this->requiredString($row, 'updated_at', $record);

		$this->checkLength($record, 'local_user_id', $userId, 255, $violations);
		$this->checkLength($record, 'did', $did, 255, $violations);
		$this->checkLength($record, 'handle', $handle, 253, $violations);
		$this->checkLength($record, 'signing_key_id', $signingKeyId, 64, $violations);
		$this->checkLength($record, 'rotation_key_id', $rotationKeyId, 64, $violations);
		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'local_user_id',
				'PDS identity points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}
		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A PDS identity needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		}
		if (!AtprotoIdentifiers::isHandle($handle)) {
			$violations[] = new MigrationViolation(
				$record,
				'handle',
				'A PDS identity needs a valid handle.',
				'a dotted handle',
				$handle,
			);
		}
		if ($seq < 0) {
			$violations[] = new MigrationViolation(
				$record,
				'seq',
				'A PDS identity sequence cannot be negative.',
				'>= 0',
				$seq,
			);
		}
		if (($headCid === null) !== ($headRev === null)) {
			$violations[] = new MigrationViolation(
				$record,
				'head_cid',
				'A PDS identity head needs a CID and a revision together.',
				'head_cid and head_rev together',
				($headCid === null ? 'head_rev only' : 'head_cid only'),
			);
		}
		if ($headCid !== null) {
			$this->checkLength($record, 'head_cid', $headCid, 255, $violations);
			$this->requireCid($headCid, $record, 'head_cid', $violations);
		}
		if ($headRev !== null) {
			$this->checkLength($record, 'head_rev', $headRev, 64, $violations);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);
		$this->timestamp($updatedValue, $record, 'updated_at', $violations);

		if (array_key_exists($userId, $identityUsers)) {
			$violations[] = new MigrationViolation(
				$record,
				'local_user_id',
				'Duplicate PDS identity for this account in the export.',
				'one identity per local user',
				$userId,
			);
		}
		$identityUsers[$userId] = true;
		if ($identityDids !== null && array_key_exists($did, $identityDids)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'Duplicate PDS identity DID in the export.',
				'unique DID',
				$did,
			);
		}
		if ($identityDids !== null) {
			$identityDids[$did] = true;
		}
		if (array_key_exists($handle, $identityHandles)) {
			$violations[] = new MigrationViolation(
				$record,
				'handle',
				'Duplicate PDS identity handle in the export.',
				'unique handle',
				$handle,
			);
		}
		$identityHandles[$handle] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true>|null $identityDids
	 * @param array<string, true> $keyIds
	 */
	private function validatePdsKey(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		?array $identityDids,
		array &$keyIds,
	): void
	{
		$id = $this->requiredString($row, 'id', $record);
		$userId = $this->requiredString($row, 'local_user_id', $record);
		$did = $this->requiredString($row, 'did', $record);
		$role = $this->requiredString($row, 'role', $record);
		$sealed = $this->requiredString($row, 'sealed_private_key', $record);
		$publicKey = $this->requiredString($row, 'public_key', $record);
		$multibase = $this->requiredString($row, 'public_key_multibase', $record);
		$active = $row['active'] ?? null;
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$retiredValue = $this->nullableString($row, 'retired_at', $record);

		$this->checkLength($record, 'id', $id, 64, $violations);
		$this->checkLength($record, 'local_user_id', $userId, 255, $violations);
		$this->checkLength($record, 'did', $did, 255, $violations);
		$this->checkLength($record, 'public_key_multibase', $multibase, 512, $violations);

		if (!in_array($role, ['signing', 'rotation'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'role',
				'A PDS key role must be signing or rotation.',
				'signing or rotation',
				$role,
			);
		}
		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'local_user_id',
				'PDS key points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}
		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A PDS key needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		} elseif ($identityDids !== null && !array_key_exists($did, $identityDids)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'PDS key points at a DID that is not in the exported identities.',
				'an exported identity DID',
				$did,
			);
		}

		if (!is_bool($active)) {
			$violations[] = new MigrationViolation(
				$record,
				'active',
				'The active flag must be a boolean.',
				'true or false',
				gettype($active),
			);
		}
		$this->timestamp($createdValue, $record, 'created_at', $violations);
		if ($retiredValue !== null) {
			$this->timestamp($retiredValue, $record, 'retired_at', $violations);
			if ($active === true) {
				$violations[] = new MigrationViolation(
					$record,
					'retired_at',
					'A retired PDS key cannot still be active.',
					'retired keys are inactive',
					$retiredValue,
				);
			}
		}

		if (array_key_exists($id, $keyIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'id',
				'Duplicate PDS key id in the export.',
				'unique key id',
				$id,
			);
		}
		$keyIds[$id] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true>|null $identityDids
	 * @param array<string, true> $recordKeys
	 * @param array<string, string> $recordCids "did\0collection\0rkey" => cid
	 */
	private function validatePdsRecord(
		array $row,
		string $record,
		array &$violations,
		?array $identityDids,
		array &$recordKeys,
		array &$recordCids,
	): void
	{
		$did = $this->requiredString($row, 'did', $record);
		$collection = $this->requiredString($row, 'collection', $record);
		$rkey = $this->requiredString($row, 'rkey', $record);
		$cid = $this->requiredString($row, 'cid', $record);
		$cbor = $this->requiredString($row, 'record_cbor', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$updatedValue = $this->requiredString($row, 'updated_at', $record);

		$this->checkLength($record, 'did', $did, 255, $violations);
		$this->checkLength($record, 'collection', $collection, 128, $violations);
		$this->checkLength($record, 'rkey', $rkey, 512, $violations);
		$this->checkLength($record, 'cid', $cid, 255, $violations);
		$this->requireCid($cid, $record, 'cid', $violations);

		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A PDS record needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		} elseif ($identityDids !== null && !array_key_exists($did, $identityDids)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'PDS record points at a DID that is not in the exported identities.',
				'an exported identity DID',
				$did,
			);
		}
		if (!AtprotoIdentifiers::isCollection($collection)) {
			$violations[] = new MigrationViolation(
				$record,
				'collection',
				'A PDS record needs a valid collection.',
				'a dotted collection NSID',
				$collection,
			);
		}
		if (!AtprotoIdentifiers::isRkey($rkey)) {
			$violations[] = new MigrationViolation(
				$record,
				'rkey',
				'A PDS record needs a valid record key.',
				'a bounded record key',
				$rkey,
			);
		}

		$decoded = base64_decode($cbor, true);
		if ($decoded === false || $decoded === '') {
			$violations[] = new MigrationViolation(
				$record,
				'record_cbor',
				'A PDS record body must be non-empty base64.',
				'base64-encoded record bytes',
				$cbor === '' ? '(empty)' : 'not base64',
			);
		} elseif (!AtprotoIdentifiers::isDid($did) || Cid::forData($decoded)->toString() !== $cid) {
			if (AtprotoIdentifiers::isDid($did)) {
				$violations[] = new MigrationViolation(
					$record,
					'cid',
					'The record CID does not match its exported bytes.',
					'the CID of record_cbor',
					$cid,
				);
			}
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);
		$this->timestamp($updatedValue, $record, 'updated_at', $violations);

		$key = $did . "\0" . $collection . "\0" . $rkey;
		if (array_key_exists($key, $recordKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'rkey',
				'Duplicate PDS record for this DID, collection and record key in the export.',
				'one record per DID, collection and record key',
				$did . '/' . $collection . '/' . $rkey,
			);
		}
		$recordKeys[$key] = true;
		$recordCids[$key] = $cid;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true>|null $identityDids
	 * @param array<string, array{did: string, role: string}>|null $keysById
	 * @param array<string, true> $commitKeys
	 * @param array<string, true> $commitSeqs
	 * @param array<string, list<array{seq: int, cid: string, prev: ?string, record: string}>> $commitsByDid
	 */
	private function validatePdsCommit(
		array $row,
		string $record,
		array &$violations,
		?array $identityDids,
		?array $keysById,
		array &$commitKeys,
		array &$commitSeqs,
		array &$commitsByDid,
	): void
	{
		$did = $this->requiredString($row, 'did', $record);
		$cid = $this->requiredString($row, 'cid', $record);
		$seq = $this->requiredInt($row, 'seq', $record);
		$rev = $this->requiredString($row, 'rev', $record);
		$dataCid = $this->requiredString($row, 'data_cid', $record);
		$previousCid = $this->nullableString($row, 'prev_cid', $record);
		$signingKeyId = $this->requiredString($row, 'signing_key_id', $record);
		$cbor = $this->requiredString($row, 'commit_cbor', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'did', $did, 255, $violations);
		$this->checkLength($record, 'cid', $cid, 255, $violations);
		$this->checkLength($record, 'rev', $rev, 64, $violations);
		$this->checkLength($record, 'data_cid', $dataCid, 255, $violations);
		$this->checkLength($record, 'signing_key_id', $signingKeyId, 64, $violations);
		$this->requireCid($cid, $record, 'cid', $violations);
		$this->requireCid($dataCid, $record, 'data_cid', $violations);
		if ($previousCid !== null) {
			$this->checkLength($record, 'prev_cid', $previousCid, 255, $violations);
			$this->requireCid($previousCid, $record, 'prev_cid', $violations);
		}

		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A PDS commit needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		} elseif ($identityDids !== null && !array_key_exists($did, $identityDids)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'PDS commit points at a DID that is not in the exported identities.',
				'an exported identity DID',
				$did,
			);
		}

		if ($seq < 0) {
			$violations[] = new MigrationViolation(
				$record,
				'seq',
				'A PDS commit sequence cannot be negative.',
				'>= 0',
				$seq,
			);
		}

		if ($keysById !== null) {
			$signingKey = $keysById[$signingKeyId] ?? null;
			if ($signingKey === null || $signingKey['did'] !== $did || $signingKey['role'] !== 'signing') {
				$violations[] = new MigrationViolation(
					$record,
					'signing_key_id',
					'Commit signing key does not reference an exported signing key of this DID.',
					'a signing key of this DID',
					$signingKeyId,
				);
			}
		}

		$decoded = base64_decode($cbor, true);
		if ($decoded === false || $decoded === '') {
			$violations[] = new MigrationViolation(
				$record,
				'commit_cbor',
				'A PDS commit body must be non-empty base64.',
				'base64-encoded commit bytes',
				$cbor === '' ? '(empty)' : 'not base64',
			);
		} elseif (Cid::forData($decoded)->toString() !== $cid) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'The commit CID does not match its exported bytes.',
				'the CID of commit_cbor',
				$cid,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		$key = $did . "\0" . $cid;
		if (array_key_exists($key, $commitKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'Duplicate PDS commit for this DID and CID in the export.',
				'one commit per DID and CID',
				$did . ' ' . $cid,
			);
		}
		$commitKeys[$key] = true;

		$seqKey = $did . "\0" . $seq;
		if (array_key_exists($seqKey, $commitSeqs)) {
			$violations[] = new MigrationViolation(
				$record,
				'seq',
				'Two commits share one sequence for this DID in the export.',
				'one commit per DID and sequence',
				$did . '#' . $seq,
			);
		}
		$commitSeqs[$seqKey] = true;
		$commitsByDid[$did][] = ['seq' => $seq, 'cid' => $cid, 'prev' => $previousCid, 'record' => $record];
	}

	/**
	 * @param array<string, list<array{seq: int, cid: string, prev: ?string, record: string}>> $commitsByDid
	 * @param list<MigrationViolation> $violations
	 */
	private function validatePdsCommitChains(array $commitsByDid, array &$violations): void
	{
		foreach ($commitsByDid as $commits) {
			usort($commits, static fn (array $a, array $b): int => $a['seq'] <=> $b['seq']);
			$previousCid = null;
			foreach ($commits as $commit) {
				if ($commit['prev'] !== $previousCid) {
					$violations[] = new MigrationViolation(
						$commit['record'],
						'prev_cid',
						'PDS commit chain does not link to the previous commit.',
						'the previous commit CID in sequence order',
						$commit['prev'] ?? '(genesis)',
					);
				}
				$previousCid = $commit['cid'];
			}
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true>|null $identityDids
	 * @param array<string, true> $blobKeys
	 */
	private function validatePdsBlob(
		array $row,
		string $record,
		array &$violations,
		?array $identityDids,
		array &$blobKeys,
	): void
	{
		$did = $this->requiredString($row, 'did', $record);
		$cid = $this->requiredString($row, 'cid', $record);
		$mimeType = $this->requiredString($row, 'mime_type', $record);
		$size = $this->requiredInt($row, 'size', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'did', $did, 255, $violations);
		$this->checkLength($record, 'cid', $cid, 255, $violations);
		$this->checkLength($record, 'mime_type', $mimeType, 255, $violations);
		$this->requireCid($cid, $record, 'cid', $violations);

		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A PDS blob needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		} elseif ($identityDids !== null && !array_key_exists($did, $identityDids)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'PDS blob points at a DID that is not in the exported identities.',
				'an exported identity DID',
				$did,
			);
		}

		if ($size < 0) {
			$violations[] = new MigrationViolation(
				$record,
				'size',
				'A PDS blob size cannot be negative.',
				'>= 0',
				$size,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		$key = $did . "\0" . $cid;
		if (array_key_exists($key, $blobKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'Duplicate PDS blob for this DID and CID in the export.',
				'one blob per DID and CID',
				$did . ' ' . $cid,
			);
		}
		$blobKeys[$key] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true>|null $blobKeys exported blob (did,cid) keys, or null when the blobs section is absent
	 * @param array<string, string> $recordCids "did\0collection\0rkey" => cid for exported records
	 * @param array<string, true> $blobRefKeys
	 */
	private function validatePdsBlobReference(
		array $row,
		string $record,
		array &$violations,
		?array $blobKeys,
		array $recordCids,
		array &$blobRefKeys,
	): void
	{
		$did = $this->requiredString($row, 'did', $record);
		$cid = $this->requiredString($row, 'cid', $record);
		$collection = $this->requiredString($row, 'collection', $record);
		$rkey = $this->requiredString($row, 'rkey', $record);
		$recordUri = $this->requiredString($row, 'record_uri', $record);
		$recordCid = $this->requiredString($row, 'record_cid', $record);

		$this->checkLength($record, 'did', $did, 255, $violations);
		$this->checkLength($record, 'cid', $cid, 255, $violations);
		$this->checkLength($record, 'collection', $collection, 128, $violations);
		$this->checkLength($record, 'rkey', $rkey, 512, $violations);
		$this->checkLength($record, 'record_uri', $recordUri, 1024, $violations);
		$this->checkLength($record, 'record_cid', $recordCid, 255, $violations);
		$this->requireCid($cid, $record, 'cid', $violations);
		$this->requireCid($recordCid, $record, 'record_cid', $violations);

		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A PDS blob reference needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		}
		if (!AtprotoIdentifiers::isCollection($collection)) {
			$violations[] = new MigrationViolation(
				$record,
				'collection',
				'A PDS blob reference needs a valid collection.',
				'a dotted collection NSID',
				$collection,
			);
		}
		if (!AtprotoIdentifiers::isRkey($rkey)) {
			$violations[] = new MigrationViolation(
				$record,
				'rkey',
				'A PDS blob reference needs a valid record key.',
				'a bounded record key',
				$rkey,
			);
		}
		if ($recordUri !== AtprotoIdentifiers::uri($did, $collection, $rkey)) {
			$violations[] = new MigrationViolation(
				$record,
				'record_uri',
				'The blob reference record URI must match its repository identifiers.',
				AtprotoIdentifiers::uri($did, $collection, $rkey),
				$recordUri,
			);
		}

		if ($blobKeys !== null && !array_key_exists($did . "\0" . $cid, $blobKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'Blob reference points at a blob that is not in the exported blobs.',
				'an exported blob CID for this DID',
				$cid,
			);
		}

		$recordKey = $did . "\0" . $collection . "\0" . $rkey;
		if (array_key_exists($recordKey, $recordCids) && $recordCids[$recordKey] !== $recordCid) {
			$violations[] = new MigrationViolation(
				$record,
				'record_cid',
				'Blob reference record CID does not match the exported record.',
				'the CID of the referenced record',
				$recordCid,
			);
		}

		$key = $did . "\0" . $cid . "\0" . $collection . "\0" . $rkey;
		if (array_key_exists($key, $blobRefKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'Duplicate PDS blob reference in the export.',
				'one reference per DID, CID, collection and record key',
				$did . ' ' . $cid,
			);
		}
		$blobRefKeys[$key] = true;
	}

	/**
	 * Version 20 section: native PDS blocks. Each block's CID must be
	 * the content hash of its exported bytes (repository blocks are
	 * DAG-CBOR), so an importer can recreate identities and replay
	 * commits from the export alone. DIDs resolve against the exported
	 * identities when that section is present.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, int> $counts
	 */
	private function validateVersionTwenty(
		array $dataset,
		array &$violations,
		array &$counts,
	): void
	{
		$identityDids = null;
		if (array_key_exists('atproto_pds_identities', $dataset)) {
			$identityDids = [];
			foreach ($this->optionalRecords($dataset, 'atproto_pds_identities') as $entry) {
				if (is_array($entry) && is_string($entry['did'] ?? null)) {
					$identityDids[$entry['did']] = true;
				}
			}
		}

		/** @var array<string, true> $blockKeys */
		$blockKeys = [];
		$blockRows = 0;
		foreach ($this->optionalRecords($dataset, 'atproto_pds_blocks') as $index => $entry) {
			$blockRows++;
			$this->validatePdsBlock(
				$this->record($entry, 'atproto_pds_blocks[' . $index . ']'),
				'atproto_pds_blocks[' . $index . ']',
				$violations,
				$identityDids,
				$blockKeys,
			);
		}

		$counts['atproto_pds_blocks'] = $blockRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true>|null $identityDids
	 * @param array<string, true> $blockKeys
	 */
	private function validatePdsBlock(
		array $row,
		string $record,
		array &$violations,
		?array $identityDids,
		array &$blockKeys,
	): void
	{
		$did = $this->requiredString($row, 'did', $record);
		$cid = $this->requiredString($row, 'cid', $record);
		$cbor = $this->requiredString($row, 'block_cbor', $record);

		$this->checkLength($record, 'did', $did, 255, $violations);
		$this->checkLength($record, 'cid', $cid, 255, $violations);
		$this->requireCid($cid, $record, 'cid', $violations);

		if (!AtprotoIdentifiers::isDid($did)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'A PDS block needs a valid DID.',
				'a did:method:identifier value',
				$did,
			);
		} elseif ($identityDids !== null && !array_key_exists($did, $identityDids)) {
			$violations[] = new MigrationViolation(
				$record,
				'did',
				'PDS block points at a DID that is not in the exported identities.',
				'an exported identity DID',
				$did,
			);
		}

		$decoded = base64_decode($cbor, true);
		if ($decoded === false || $decoded === '') {
			$violations[] = new MigrationViolation(
				$record,
				'block_cbor',
				'A PDS block body must be non-empty base64.',
				'base64-encoded block bytes',
				$cbor === '' ? '(empty)' : 'not base64',
			);
		} elseif (Cid::forData($decoded)->toString() !== $cid) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'The block CID does not match its exported bytes.',
				'the CID of block_cbor',
				$cid,
			);
		}

		$key = $did . "\0" . $cid;
		if (array_key_exists($key, $blockKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'cid',
				'Duplicate PDS block for this DID and CID in the export.',
				'one block per DID and CID',
				$did . ' ' . $cid,
			);
		}
		$blockKeys[$key] = true;
	}

	/**
	 * Version 21 section: the optional full job payload on queue rows.
	 * The flattened v1 fields cannot reconstruct a runnable job, so
	 * an importer restores only rows that carry their payload; when
	 * present it must be an array (its contents are the queue's own
	 * contract, validated again by the job handler at run time).
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 */
	private function validateVersionTwentyOne(array $dataset, array &$violations): void
	{
		foreach ($this->optionalRecords($dataset, 'queue') as $index => $entry) {
			$record = 'queue[' . $index . ']';
			$row = $this->record($entry, $record);
			if (!array_key_exists('payload', $row)) {
				continue;
			}
			if (!is_array($row['payload'])) {
				$payloadType = gettype($row['payload']);
				$violations[] = new MigrationViolation(
					$record,
					'payload',
					'A queued job payload must be an array when present.',
					'an array payload',
					$payloadType,
				);
			}
		}
	}

	/**
	 * Version 22 sections: the optional per-revision/per-media/quote
	 * import fields, plus the `favourites` section. Optional fields
	 * are type-checked when present; their absence keeps the v2
	 * meaning exactly as before.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionTwentyTwo(
		array $dataset,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$counts,
	): void
	{
		foreach ($this->optionalRecords($dataset, 'revisions') as $index => $entry) {
			$record = 'revisions[' . $index . ']';
			$row = $this->record($entry, $record);
			if (array_key_exists('visibility', $row) && $row['visibility'] !== null) {
				$visibility = $row['visibility'];
				if (!is_string($visibility) || !in_array($visibility, ['public', 'unlisted', 'followers', 'direct'], true)) {
					$violations[] = new MigrationViolation(
						$record,
						'visibility',
						'A revision visibility must be a known visibility.',
						'public, unlisted, followers or direct',
						is_string($visibility) ? $visibility : gettype($visibility),
					);
				}
				}
				if (array_key_exists('attachment_ids', $row)) {
					$this->attachmentIds($row, $record, $violations);
				}
				if (array_key_exists('language', $row) && $row['language'] !== null) {
					$language = $row['language'];
					$languageActual = is_string($language) ? $language : gettype($language);
					if (!is_string($language) || mb_strlen($language) > 35) {
						$violations[] = new MigrationViolation(
							$record,
							'language',
							'A revision language must be a string of at most 35 characters.',
							'a language tag of at most 35 characters',
							$languageActual,
						);
					}
				}
			}

		foreach ($this->optionalRecords($dataset, 'media') as $index => $entry) {
			$record = 'media[' . $index . ']';
			$row = $this->record($entry, $record);
			if (array_key_exists('owner_id', $row) && $row['owner_id'] !== null) {
				$ownerId = $row['owner_id'];
				if (!is_string($ownerId) || $ownerId === '' || mb_strlen($ownerId) > 255) {
					$violations[] = new MigrationViolation(
							$record,
							'owner_id',
							'A media owner must be a non-empty string of at most 255 characters.',
							'an owner id of at most 255 characters',
							is_string($ownerId) ? $ownerId : gettype($ownerId),
						);
				}
				}
				if (array_key_exists('thumbnail_key', $row) && $row['thumbnail_key'] !== null && is_string($row['thumbnail_key'])) {
					$this->checkLength($record, 'thumbnail_key', $row['thumbnail_key'], 512, $violations);
				}
				foreach (['width', 'height'] as $dimension) {
					if (!array_key_exists($dimension, $row) || $row[$dimension] === null) {
						continue;
					}
					$value = $row[$dimension];
					if (!is_int($value) || $value < 0 || $value > 10000) {
						$violations[] = new MigrationViolation(
							$record,
							$dimension,
							'A media dimension must be an integer between 0 and 10000.',
							'an integer dimension',
							$value,
						);
					}
				}
				if (array_key_exists('created_at', $row) && $row['created_at'] !== null) {
					$createdValue = $row['created_at'];
					if (!is_string($createdValue)) {
						$violations[] = new MigrationViolation(
							$record,
							'created_at',
							'A media creation time must be a timestamp string.',
							'an ISO-8601 timestamp',
							gettype($createdValue),
						);
					} else {
						$this->timestamp($createdValue, $record, 'created_at', $violations);
					}
				}
			}

		foreach ($this->optionalRecords($dataset, 'quotes') as $index => $entry) {
			$record = 'quotes[' . $index . ']';
			$row = $this->record($entry, $record);
			if (!array_key_exists('state', $row) || $row['state'] === null) {
				continue;
				}
				$state = $row['state'];
				if (!is_string($state) || !in_array($state, ['pending', 'accepted', 'rejected', 'revoked'], true)) {
					$violations[] = new MigrationViolation(
							$record,
							'state',
							'A quote lifecycle state must be a known state.',
							'pending, accepted, rejected or revoked',
							is_string($state) ? $state : gettype($state),
						);
					}
		}

		/** @var array<string, true> $favouritePairs */
		$favouritePairs = [];
		$favouriteRows = 0;
		foreach ($this->optionalRecords($dataset, 'favourites') as $index => $entry) {
			$favouriteRows++;
			$this->validateFavourite(
				$this->record($entry, 'favourites[' . $index . ']'),
				'favourites[' . $index . ']',
				$violations,
				$postIds,
				$accountKeys,
				$favouritePairs,
			);
		}

		$counts['favourites'] = $favouriteRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $favouritePairs
	 */
	private function validateFavourite(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array $accountKeys,
		array &$favouritePairs,
	): void
	{
		$userId = $this->requiredString($row, 'user_id', $record);
		$postId = $this->requiredString($row, 'post_id', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'A favourite points at a user that is not in the exported accounts.',
				'a known user id',
				$userId,
			);
		}
		if (!array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'A favourite points at a post that is not in the export.',
				'a known post id',
				$postId,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		$pair = $userId . "\0" . $postId;
		if (array_key_exists($pair, $favouritePairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Duplicate favourite for this user and post in the export.',
				'one favourite per user and post',
				$userId . ' -> ' . $postId,
			);
		}
		$favouritePairs[$pair] = true;
	}

	/**
	 * Version 24 section: cached remote posts and boosts. The row
	 * mirrors the RemotePost domain shape; nested metadata/policy
	 * payloads are shape-checked shallowly (their own value objects
	 * re-validate at import). Activity ids are unique (the
	 * idempotence key); object ids may repeat across boosts.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, int> $counts
	 */
	private function validateVersionTwentyFour(
		array $dataset,
		array &$violations,
		array &$counts,
	): void
	{
		/** @var array<string, true> $activityIds */
		$activityIds = [];
		$remotePostRows = 0;
		foreach ($this->optionalRecords($dataset, 'remote_posts') as $index => $entry) {
			$remotePostRows++;
			$this->validateRemotePost(
				$this->record($entry, 'remote_posts[' . $index . ']'),
				'remote_posts[' . $index . ']',
				$violations,
				$activityIds,
			);
		}

		$counts['remote_posts'] = $remotePostRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $activityIds
	 */
	private function validateRemotePost(
		array $row,
		string $record,
		array &$violations,
		array &$activityIds,
	): void
	{
		$activityId = $this->requiredString($row, 'activity_id', $record);
		$objectId = $this->requiredString($row, 'object_id', $record);
		$actorId = $this->requiredString($row, 'actor_id', $record);
		$kind = $this->requiredString($row, 'kind', $record);
		$objectType = $this->requiredString($row, 'object_type', $record);
		$contentWarning = $this->nullableString($row, 'content_warning', $record);
		$publishedValue = $this->requiredString($row, 'published_at', $record);
		$objectAuthorId = $this->nullableString($row, 'object_author_id', $record);
		$quotedObjectId = $this->nullableString($row, 'quoted_object_id', $record);
		$inReplyToId = $this->nullableString($row, 'in_reply_to_id', $record);
		$audience = $this->nullableString($row, 'audience', $record);
		$updatedValue = $this->nullableString($row, 'updated_at', $record);
		$deletedValue = $this->nullableString($row, 'deleted_at', $record);

		$this->checkLength($record, 'activity_id', $activityId, 512, $violations);
		$this->checkLength($record, 'object_id', $objectId, 512, $violations);
		$this->checkLength($record, 'actor_id', $actorId, 255, $violations);
		if ($objectAuthorId !== null) {
			$this->checkLength($record, 'object_author_id', $objectAuthorId, 512, $violations);
		}
		if ($quotedObjectId !== null) {
			$this->checkLength($record, 'quoted_object_id', $quotedObjectId, 512, $violations);
		}
		if ($inReplyToId !== null) {
			$this->checkLength($record, 'in_reply_to_id', $inReplyToId, 512, $violations);
		}
		if ($contentWarning !== null) {
			$this->checkLength($record, 'content_warning', $contentWarning, 255, $violations);
		}

		if (!in_array($kind, ['post', 'boost'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'kind',
				'Unsupported remote post kind.',
				'post or boost',
				$kind,
			);
		}
		if (!in_array($objectType, ['note', 'article', 'page', 'question', 'event', 'audio', 'video'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'object_type',
				'Unsupported remote object type.',
				'note, article, page, question, event, audio or video',
				$objectType,
			);
		}
		if ($audience !== null && !in_array($audience, ['public', 'unlisted', 'followers', 'direct'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'audience',
				'Unsupported remote post audience.',
				'public, unlisted, followers or direct',
				$audience,
			);
		}

		$this->timestamp($publishedValue, $record, 'published_at', $violations);
		if ($updatedValue !== null) {
			$this->timestamp($updatedValue, $record, 'updated_at', $violations);
		}
		if ($deletedValue !== null) {
			$this->timestamp($deletedValue, $record, 'deleted_at', $violations);
		}

		$metadata = $row['metadata'] ?? null;
		if ($metadata !== null && !is_array($metadata)) {
			$violations[] = new MigrationViolation(
				$record,
				'metadata',
				'Remote object metadata must be an object when present.',
				'an object or null',
				gettype($metadata),
			);
		}
		$replyPolicy = $row['reply_policy'] ?? null;
		if ($replyPolicy !== null) {
			if (!is_array($replyPolicy)) {
				$violations[] = new MigrationViolation(
					$record,
					'reply_policy',
					'A remote reply policy must be an object when present.',
					'an object or null',
					gettype($replyPolicy),
				);
			} else {
				foreach (['automaticApproval', 'manualApproval'] as $approvalField) {
					$entries = $replyPolicy[$approvalField] ?? [];
					if (!is_array($entries) || !array_is_list($entries)) {
						$violations[] = new MigrationViolation(
							$record,
							'reply_policy',
							'A remote reply policy list must be a list when present.',
							'a list of entries',
							is_array($entries) ? 'not a list' : gettype($entries),
						);
					}
				}
			}
		}

		foreach (['hashtags', 'attachment_ids', 'media_urls'] as $listField) {
			$entries = $row[$listField] ?? [];
			if (!is_array($entries) || !array_is_list($entries)) {
				$violations[] = new MigrationViolation(
					$record,
					$listField,
					'Remote post list fields must be lists.',
					'a list of strings',
					is_array($entries) ? 'not a list' : gettype($entries),
				);
			} else {
				foreach ($entries as $entryIndex => $entryValue) {
					if (!is_string($entryValue)) {
						$violations[] = new MigrationViolation(
							$record . '.' . $listField . '[' . $entryIndex . ']',
							$listField,
							'Remote post list entries must be strings.',
							'a string',
							gettype($entryValue),
						);
					}
				}
			}
		}
		$altTexts = $row['attachment_alt_texts'] ?? null;
		if ($altTexts !== null && !is_array($altTexts)) {
			$violations[] = new MigrationViolation(
				$record,
				'attachment_alt_texts',
				'Attachment alt texts must be a map when present.',
				'a map of attachment id to alt text',
				gettype($altTexts),
			);
		}

		if (array_key_exists($activityId, $activityIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'activity_id',
				'Duplicate remote post activity id in the export.',
				'unique activity id',
				$activityId,
			);
		}
		$activityIds[$activityId] = true;
	}

	/**
	 * Version 25 sections: remote polls (federated Questions) and
	 * this instance's optimistic votes on them. Poll identity is
	 * the object id (the remote post row references it); votes are
	 * unique per (poll, voter) like the schema primary key. Peer
	 * option counts are the peer's numbers and are not reconciled
	 * against local votes here.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, int> $counts
	 */
	private function validateVersionTwentyFive(
		array $dataset,
		array &$violations,
		array $accountKeys,
		array &$counts,
	): void
	{
		/** @var array<string, true> $pollObjects */
		$pollObjects = [];
		$remotePollRows = 0;
		foreach ($this->optionalRecords($dataset, 'remote_polls') as $index => $entry) {
			$remotePollRows++;
			$this->validateRemotePoll(
				$this->record($entry, 'remote_polls[' . $index . ']'),
				'remote_polls[' . $index . ']',
				$violations,
				$pollObjects,
			);
		}

		/** @var array<string, true> $votePairs */
		$votePairs = [];
		$remoteVoteRows = 0;
		foreach ($this->optionalRecords($dataset, 'remote_poll_votes') as $index => $entry) {
			$remoteVoteRows++;
			$this->validateRemotePollVote(
				$this->record($entry, 'remote_poll_votes[' . $index . ']'),
				'remote_poll_votes[' . $index . ']',
				$violations,
				$accountKeys,
				$pollObjects,
				array_key_exists('remote_polls', $dataset),
				$votePairs,
			);
		}

		$counts['remote_polls'] = $remotePollRows;
		$counts['remote_poll_votes'] = $remoteVoteRows;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $pollObjects
	 */
	private function validateRemotePoll(
		array $row,
		string $record,
		array &$violations,
		array &$pollObjects,
	): void
	{
		$objectId = $this->requiredString($row, 'object_id', $record);
		$actorId = $this->requiredString($row, 'actor_id', $record);
		$activityId = $this->requiredString($row, 'activity_id', $record);
		$title = $this->nullableString($row, 'title', $record);
		$options = $row['options'] ?? null;
		$multiple = $row['multiple'] ?? null;
		$endsValue = $this->nullableString($row, 'ends_at', $record);
		$closedValue = $this->nullableString($row, 'closed_at', $record);
		$votersCount = $this->requiredInt($row, 'voters_count', $record);
		$audience = $this->nullableString($row, 'audience', $record);
		$updatedValue = $this->requiredString($row, 'updated_at', $record);

		$this->checkLength($record, 'object_id', $objectId, 512, $violations);
		$this->checkLength($record, 'actor_id', $actorId, 512, $violations);
		$this->checkLength($record, 'activity_id', $activityId, 512, $violations);
		if ($title !== null && (trim($title) === '' || mb_strlen($title) > 255)) {
			$violations[] = new MigrationViolation(
				$record,
				'title',
				'A remote poll title must be blank-free and bounded.',
				'a title of at most 255 characters',
				trim($title) === '' ? '(empty)' : mb_strlen($title) . ' characters',
			);
		}
		if (!is_array($options) || !array_is_list($options)) {
			$violations[] = new MigrationViolation(
				$record,
				'options',
				'A remote poll needs a list of options.',
				'a list of 2..10 options',
				is_array($options) ? 'not a list' : gettype($options),
			);
		} else {
			$seenTitles = [];
			[$optionMin, $optionMax] = [2, 10];
			if (count($options) < $optionMin || count($options) > $optionMax) {
				$violations[] = new MigrationViolation(
					$record,
					'options',
					'A remote poll needs between 2 and 10 options.',
					'2..10 options',
					count($options) . ' options',
				);
			}
			foreach ($options as $optionIndex => $optionEntry) {
				$optionRecord = $record . '.options[' . $optionIndex . ']';
				$optionRow = $this->record($optionEntry, $optionRecord);
				$optionTitle = trim($this->stringValue($optionRow, 'title', $optionRecord));
				if ($optionTitle === '' || mb_strlen($optionTitle) > 255) {
					$violations[] = new MigrationViolation(
						$optionRecord,
						'title',
						'A remote poll option needs a bounded title.',
						'a non-empty title up to 255 characters',
						$optionTitle === '' ? '(empty)' : mb_strlen($optionTitle) . ' characters',
					);
				}
				$optionVotes = $this->requiredInt($optionRow, 'votes_count', $optionRecord);
				if ($optionVotes < 0) {
					$violations[] = new MigrationViolation(
						$optionRecord,
						'votes_count',
						'A remote poll option count cannot be negative.',
						'>= 0',
						$optionVotes,
					);
				}
				if (isset($seenTitles[$optionTitle])) {
					$violations[] = new MigrationViolation(
						$optionRecord,
						'title',
						'A remote poll cannot repeat an option title.',
						'unique titles',
						$optionTitle,
					);
				}
				$seenTitles[$optionTitle] = true;
			}
		}
		if (!is_bool($multiple)) {
			$violations[] = new MigrationViolation(
				$record,
				'multiple',
				'The remote poll multiple flag must be a boolean.',
				'true or false',
				gettype($multiple),
			);
		}
		if ($endsValue !== null) {
			$this->timestamp($endsValue, $record, 'ends_at', $violations);
		}
		if ($closedValue !== null) {
			$this->timestamp($closedValue, $record, 'closed_at', $violations);
		}
		$this->timestamp($updatedValue, $record, 'updated_at', $violations);
		if ($votersCount < 0) {
			$violations[] = new MigrationViolation(
				$record,
				'voters_count',
				'A remote poll voter count cannot be negative.',
				'>= 0',
				$votersCount,
			);
		}
		if ($audience !== null && !in_array($audience, ['public', 'unlisted', 'followers', 'direct'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'audience',
				'Unsupported remote poll audience.',
				'public, unlisted, followers or direct',
				$audience,
			);
		}

		if (array_key_exists($objectId, $pollObjects)) {
			$violations[] = new MigrationViolation(
				$record,
				'object_id',
				'Duplicate remote poll object id in the export.',
				'one poll per object id',
				$objectId,
			);
		}
		$pollObjects[$objectId] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, string> $accountKeys
	 * @param array<string, true> $pollObjects
	 * @param array<string, true> $votePairs
	 */
	private function validateRemotePollVote(
		array $row,
		string $record,
		array &$violations,
		array $accountKeys,
		array $pollObjects,
		bool $pollsPresent,
		array &$votePairs,
	): void
	{
		$objectId = $this->requiredString($row, 'object_id', $record);
		$userId = $this->requiredString($row, 'user_id', $record);
		$positions = $row['positions'] ?? null;
		$createdValue = $this->requiredString($row, 'created_at', $record);
		$queued = $row['queued'] ?? null;

		$this->checkLength($record, 'object_id', $objectId, 512, $violations);
		$this->checkLength($record, 'user_id', $userId, 255, $violations);

		if (!array_key_exists($userId, $accountKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'user_id',
				'Remote poll vote points at an account that is not in the export.',
				'a known local_user_id',
				$userId,
			);
		}
		if ($pollsPresent && !array_key_exists($objectId, $pollObjects)) {
			$violations[] = new MigrationViolation(
				$record,
				'object_id',
				'Remote poll vote points at a poll that is not in the export.',
				'an exported remote poll object id',
				$objectId,
			);
		}

		if (!is_array($positions) || !array_is_list($positions) || $positions === []) {
			$violations[] = new MigrationViolation(
				$record,
				'positions',
				'A remote poll vote needs at least one selected option.',
				'a non-empty list of option positions',
				is_array($positions) ? count($positions) . ' positions' : gettype($positions),
			);
		} else {
			if (count($positions) > 10) {
				$violations[] = new MigrationViolation(
					$record,
					'positions',
					'A remote poll vote selects too many options.',
					'<= 10 positions',
					count($positions) . ' positions',
				);
			}
			$seenPositions = [];
			foreach ($positions as $positionIndex => $position) {
				$positionRecord = $record . '.positions[' . $positionIndex . ']';
				if (!is_int($position) || $position < 0 || $position >= 10) {
					$violations[] = new MigrationViolation(
						$positionRecord,
						'positions',
						'A remote poll vote position is invalid.',
						'an integer position below 10',
						is_int($position) ? (string) $position : gettype($position),
					);
					continue;
				}
				if (isset($seenPositions[$position])) {
					$violations[] = new MigrationViolation(
						$positionRecord,
						'positions',
						'A remote poll vote cannot select one option twice.',
						'unique positions',
						(string) $position,
					);
				}
				$seenPositions[$position] = true;
			}
		}
		if ($queued !== null && !is_bool($queued)) {
			$violations[] = new MigrationViolation(
				$record,
				'queued',
				'The remote poll vote queued flag must be a boolean.',
				'true or false',
				gettype($queued),
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		$pair = $objectId . "\0" . $userId;
		if (array_key_exists($pair, $votePairs)) {
			$violations[] = new MigrationViolation(
				$record,
				'object_id',
				'Duplicate remote poll vote for this poll and voter in the export.',
				'one vote per poll and voter',
				$objectId . ' <- ' . $userId,
			);
		}
		$votePairs[$pair] = true;
	}

	/**
	 * A post's live revision and its stored history must agree, or the edit
	 * history is silently incomplete after the cutover.
	 *
	 * @param array<string, array{record: string, revision: ?int, attachment_ids: list<string>}> $postMeta
	 * @param array<string, array<int, string>> $revisionsByPost
	 * @param list<MigrationViolation> $violations
	 */
	private function validateRevisionBaselines(array $postMeta, array $revisionsByPost, array &$violations): void
	{
		foreach ($postMeta as $postId => $meta) {
			$versions = $revisionsByPost[$postId] ?? [];
			ksort($versions);

			$expected = $meta['revision'] === null ? count($versions) : max(0, $meta['revision'] - 1);
			if (count($versions) !== $expected) {
				$violations[] = new MigrationViolation(
					$meta['record'],
					'revision',
					'The exported revision history does not cover every replaced version.',
					$expected . ' stored version(s)',
					count($versions) . ' exported version(s)',
				);

				continue;
			}

			$position = 1;
			$previous = null;
			foreach ($versions as $number => $editedAt) {
				if ($number !== $position) {
					$violations[] = new MigrationViolation(
						$meta['record'],
						'revision',
						'Revision numbers must be contiguous, starting at one.',
						'contiguous numbering',
						'gap before ' . $number,
					);

					break;
				}

				if ($previous !== null && $editedAt < $previous) {
					$violations[] = new MigrationViolation(
						$meta['record'],
						'edited_at',
						'Revision timestamps must not go backwards.',
						'a later or equal timestamp',
						$editedAt,
					);
				}

				$previous = $editedAt;
				$position++;
			}
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, ?string> $mediaIds
	 */
	private function validateMedia(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array &$mediaIds,
		bool $allowNullPostId = false,
	): void {
		$attachmentId = $this->requiredString($row, 'attachment_id', $record);
		$postId = $allowNullPostId ? $this->nullableString($row, 'post_id', $record) : $this->requiredString($row, 'post_id', $record);
		$storageKey = $this->requiredString($row, 'storage_key', $record);
		$mimeType = $this->requiredString($row, 'mime_type', $record);
		$byteSize = $this->requiredInt($row, 'byte_size', $record);
		$checksum = $this->nullableString($row, 'checksum_sha256', $record);

		$this->checkLength($record, 'attachment_id', $attachmentId, 128, $violations);
		$this->checkLength($record, 'storage_key', $storageKey, 512, $violations);

		if ($postId !== null && !array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Media points at a post that is not in the export.',
				'a known post id',
				$postId,
			);
		}

		if (array_key_exists($attachmentId, $mediaIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'attachment_id',
				'Duplicate media attachment id in the export.',
				'unique attachment id',
				$attachmentId,
			);
		}

		if (!in_array($mimeType, Attachment::ALLOWED_MIME_TYPES, true)) {
			$violations[] = new MigrationViolation(
				$record,
				'mime_type',
				'Media type is not one the core serves.',
				implode(', ', Attachment::ALLOWED_MIME_TYPES),
				$mimeType,
			);
		}

		if ($byteSize < 1) {
			$violations[] = new MigrationViolation(
				$record,
				'byte_size',
				'A stored media object is never empty.',
				'> 0',
				$byteSize,
			);
		}

		if ($checksum === null) {
			$violations[] = new MigrationViolation(
				$record,
				'checksum_sha256',
				'Media has no checksum; the cutover cannot verify the bytes it copies.',
				'sha256 of the original bytes',
				null,
				MigrationViolation::WARN,
			);
		} elseif (preg_match('/^[0-9a-f]{64}$/', $checksum) !== 1) {
			$violations[] = new MigrationViolation(
				$record,
				'checksum_sha256',
				'Expected a lower-case hexadecimal sha256 checksum.',
				'64 hex characters',
				$checksum,
			);
		}

		$mediaIds[$attachmentId] = $postId;
	}

	/**
	 * A linked attachment that is missing from the media rows would render a
	 * broken post after the cutover, so it fails instead of disappearing.
	 *
	 * @param array<string, array{record: string, revision: ?int, attachment_ids: list<string>}> $postMeta
	 * @param array<string, string> $mediaIds
	 * @param list<MigrationViolation> $violations
	 */
	private function validateMediaBaselines(array $postMeta, array $mediaIds, array &$violations): void
	{
		foreach ($postMeta as $meta) {
			foreach ($meta['attachment_ids'] as $attachmentId) {
				if (!array_key_exists($attachmentId, $mediaIds)) {
					$violations[] = new MigrationViolation(
						$meta['record'],
						'attachment_ids',
						'The post links an attachment that has no media row in the export.',
						'an exported media row',
						$attachmentId,
					);
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $reactionIds
	 * @param array<string, true> $reactionKeys
	 */
	private function validateReaction(
		array $row,
		string $record,
		array &$violations,
		array &$reactionIds,
		array &$reactionKeys,
	): void {
		$activityId = $this->requiredString($row, 'activity_id', $record);
		$actorId = $this->requiredString($row, 'actor_id', $record);
		$objectId = $this->requiredString($row, 'object_id', $record);
		$kind = $this->requiredString($row, 'kind', $record);
		$emoji = $this->nullableString($row, 'emoji', $record);
		$createdValue = $this->requiredString($row, 'created_at', $record);

		$this->checkLength($record, 'activity_id', $activityId, 512, $violations);
		$this->checkLength($record, 'object_id', $objectId, 1024, $violations);
		$this->requireHttpUrl($record, 'actor_id', $actorId, $violations);
		$this->requireHttpUrl($record, 'object_id', $objectId, $violations);

		if (!in_array($kind, ['like', 'emoji'], true)) {
			$violations[] = new MigrationViolation(
				$record,
				'kind',
				'Unsupported reaction kind.',
				'like or emoji',
				$kind,
			);
		}

		if ($kind === 'emoji') {
			if ($emoji === null || trim($emoji) === '') {
				$violations[] = new MigrationViolation(
					$record,
					'emoji',
					'An emoji reaction needs its emoji.',
					'a non-empty emoji',
					null,
				);
			} elseif (mb_strlen($emoji) > 64) {
				$violations[] = new MigrationViolation(
					$record,
					'emoji',
					'An emoji may be at most 64 characters long.',
					'<= 64 characters',
					mb_strlen($emoji) . ' characters',
				);
			}
		} elseif ($emoji !== null) {
			$violations[] = new MigrationViolation(
				$record,
				'emoji',
				'A like carries an emoji; the export would turn it into an emoji reaction.',
				'no emoji on a like',
				$emoji,
				MigrationViolation::WARN,
			);
		}

		$this->timestamp($createdValue, $record, 'created_at', $violations);

		if (array_key_exists($activityId, $reactionIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'activity_id',
				'Duplicate reaction activity id in the export.',
				'unique activity id',
				$activityId,
			);
		}

		$key = $actorId . "\0" . $objectId . "\0" . $kind . ':' . ($emoji ?? '');
		if (array_key_exists($key, $reactionKeys)) {
			$violations[] = new MigrationViolation(
				$record,
				'actor_id',
				'The same actor already reacted to this object with the same reaction.',
				'one reaction per actor, object and emoji',
				$actorId . ' -> ' . $objectId,
			);
		}

		$reactionIds[$activityId] = true;
		$reactionKeys[$key] = true;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<MigrationViolation> $violations
	 * @param array<string, true> $postIds
	 * @param array<string, true> $quotedPosts
	 */
	private function validateQuote(
		array $row,
		string $record,
		array &$violations,
		array $postIds,
		array &$quotedPosts,
	): void {
		$postId = $this->requiredString($row, 'post_id', $record);
		$quotedUrl = $this->requiredString($row, 'quoted_url', $record);
		$authorization = $this->nullableString($row, 'authorization', $record);

		$this->checkLength($record, 'quoted_url', $quotedUrl, 1024, $violations);
		$this->requireHttpUrl($record, 'quoted_url', $quotedUrl, $violations);

		if (!array_key_exists($postId, $postIds)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'Quote points at a post that is not in the export.',
				'a known post id',
				$postId,
			);
		}

		if (array_key_exists($postId, $quotedPosts)) {
			$violations[] = new MigrationViolation(
				$record,
				'post_id',
				'A post can quote at most one object.',
				'one quote per post',
				$postId,
			);
		}

		if ($authorization !== null) {
			$this->checkLength($record, 'authorization', $authorization, 512, $violations);
		}

		$quotedPosts[$postId] = true;
	}

	/**
	 * @param array<string, mixed> $dataset
	 * @param list<MigrationViolation> $violations
	 * @param array<string, int> $actual
	 */
	private function validateCounts(array $dataset, array &$violations, array $actual): void
	{
		if (!array_key_exists('counts', $dataset)) {
			return;
		}

		$counts = $this->record($dataset['counts'], 'counts');
		foreach ($counts as $feature => $value) {
			if (!is_string($feature)) {
				throw new InvalidMigrationDatasetException('dataset.counts: expected feature names as keys.');
			}

			if (!is_int($value)) {
				$violations[] = new MigrationViolation(
					'counts',
					$feature,
					'A declared feature count must be an integer.',
					'integer',
					$value,
				);
				continue;
			}

			if (!array_key_exists($feature, $actual)) {
				$violations[] = new MigrationViolation(
					'counts',
					$feature,
					'The declared count has no exported section to compare with.',
					'a section with one of: ' . implode(', ', array_keys($actual)),
					$feature,
					MigrationViolation::WARN,
				);
				continue;
			}

			if ($value !== $actual[$feature]) {
				$violations[] = new MigrationViolation(
					'counts',
					$feature,
					'The declared count does not match the exported rows.',
					$actual[$feature],
					$value,
				);
			}
		}
	}

	/**
	 * @param array<string, mixed> $dataset
	 *
	 * @return list<mixed>
	 */
	private function optionalRecords(array $dataset, string $field): array
	{
		if (!array_key_exists($field, $dataset)) {
			return [];
		}

		return $this->records($dataset, $field);
	}

	/**
	 * @param array<string, mixed>     $row
	 * @param list<MigrationViolation> $violations
	 */
	private function timestamp(
		string $value,
		string $record,
		string $field,
		array &$violations,
	): ?DateTimeImmutable {
		try {
			return Time::parse($value);
		} catch (InvalidArgumentException) {
			$violations[] = new MigrationViolation(
				$record,
				$field,
				'Not a canonical UTC timestamp.',
				Time::STORAGE_FORMAT,
				$value,
			);

			return null;
		}
	}

	/**
	 * @param list<MigrationViolation> $violations
	 */
	private function requireHttpUrl(string $record, string $field, string $value, array &$violations): void
	{
		if (!$this->isHttpUrl($value)) {
			$violations[] = new MigrationViolation(
				$record,
				$field,
				'Expected an absolute http(s) URL.',
				'http(s) URL',
				$value,
			);
		}
	}

	private function isHttpUrl(string $value): bool
	{
		$parts = parse_url($value);
		$scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
		$host = is_array($parts) ? ($parts['host'] ?? null) : null;

		return is_string($scheme)
			&& in_array($scheme, ['http', 'https'], true)
			&& is_string($host)
			&& $host !== '';
	}

	/**
	 * @param list<MigrationViolation> $violations
	 */
	private function checkLength(string $record, string $field, string $value, int $max, array &$violations): void
	{
		if (mb_strlen($value) > $max) {
			$violations[] = new MigrationViolation(
				$record,
				$field,
				'Value is longer than the target column allows.',
				'<= ' . $max . ' characters',
				mb_strlen($value) . ' characters',
			);
		}
	}

	/**
	 * @param list<MigrationViolation> $violations
	 */
	private function compare(
		string $record,
		string $field,
		string $message,
		mixed $expected,
		mixed $actual,
		array &$violations,
	): void {
		if ($expected === $actual) {
			return;
		}

		$violations[] = new MigrationViolation($record, $field, $message, $expected, $actual);
	}

	/**
	 * @param array<string, mixed> $dataset
	 *
	 * @return list<mixed>
	 */
	private function records(array $dataset, string $field): array
	{
		if (!array_key_exists($field, $dataset) || !is_array($dataset[$field]) || !array_is_list($dataset[$field])) {
			throw new InvalidMigrationDatasetException('dataset.' . $field . ': expected a JSON array.');
		}

		return $dataset[$field];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function record(mixed $entry, string $record): array
	{
		if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) {
			throw new InvalidMigrationDatasetException($record . ': expected a JSON object.');
		}

		return $entry;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function requiredString(array $row, string $field, string $record): string
	{
		if (!array_key_exists($field, $row) || !is_string($row[$field]) || trim($row[$field]) === '') {
			throw new InvalidMigrationDatasetException($record . '.' . $field . ': expected a non-empty string.');
		}

		return $row[$field];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function stringValue(array $row, string $field, string $record): string
	{
		if (!array_key_exists($field, $row) || !is_string($row[$field])) {
			throw new InvalidMigrationDatasetException($record . '.' . $field . ': expected a string.');
		}

		return $row[$field];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function nullableString(array $row, string $field, string $record): ?string
	{
		if (!array_key_exists($field, $row) || $row[$field] === null) {
			return null;
		}

		if (!is_string($row[$field])) {
			throw new InvalidMigrationDatasetException($record . '.' . $field . ': expected a string or null.');
		}

		return $row[$field];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function requiredInt(array $row, string $field, string $record): int
	{
		if (!array_key_exists($field, $row) || !is_int($row[$field])) {
			throw new InvalidMigrationDatasetException($record . '.' . $field . ': expected an integer.');
		}

		return $row[$field];
	}
}
