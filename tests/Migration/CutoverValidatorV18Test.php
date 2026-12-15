<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Migration;

use AlohaSocial\Core\Migration\CutoverValidator;
use AlohaSocial\Core\Migration\MigrationReport;
use PHPUnit\Framework\TestCase;

use function json_encode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * Version 18 is additive over version 17: inbound AT Protocol sync
 * state (checkpoints, remote records, remote accounts) is
 * cross-checked. These tests fail against a validator that ignores
 * the v18 sections, and pin that version-17 exports keep validating
 * exactly as before.
 */
final class CutoverValidatorV18Test extends TestCase
{
	public function testAConsistentVersionEighteenExportPasses(): void
	{
		$report = $this->validate($this->dataset());

		self::assertTrue($report->passed());
		self::assertSame([], $report->violations());
	}

	public function testADuplicateCheckpointSourceIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['atproto_sync_checkpoints'][] = $dataset['atproto_sync_checkpoints'][0];
		$dataset['counts']['atproto_sync_checkpoints'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('source', $this->fields($report));
	}

	public function testANegativeCheckpointSequenceIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['atproto_sync_checkpoints'][0]['last_sequence'] = -1;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('last_sequence', $this->fields($report));
	}

	public function testARemoteRecordWithAMismatchedUriIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['atproto_remote_records'][0]['uri'] = 'at://did:plc:bob/app.bsky.feed.post/otherkey99';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('uri', $this->fields($report));
	}

	public function testALiveRemoteRecordWithoutABodyIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['atproto_remote_records'][0]['record'] = [];

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('record', $this->fields($report));
	}

	public function testADuplicateRemoteRecordKeyIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['atproto_remote_records'][] = $dataset['atproto_remote_records'][0];
		$dataset['counts']['atproto_remote_records'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('uri', $this->fields($report));
	}

	public function testARemoteAccountWithMismatchedActiveFlagIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['atproto_remote_accounts'][0]['status'] = 'suspended';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('active', $this->fields($report));
	}

	public function testARemoteAccountWithAnInvalidHandleIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['atproto_remote_accounts'][0]['handle'] = 'bob';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('handle', $this->fields($report));
	}

	public function testADuplicateRemoteAccountPairIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['atproto_remote_accounts'][] = $dataset['atproto_remote_accounts'][0];
		$dataset['counts']['atproto_remote_accounts'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('did', $this->fields($report));
	}

	public function testACountsMismatchForRemoteRecordsIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['counts']['atproto_remote_records'] = 7;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('atproto_remote_records', $this->fields($report));
	}

	public function testVersionSeventeenExportsStillValidateAndIgnoreVersionEighteenSections(): void
	{
		$dataset = $this->dataset(17);
		$dataset['atproto_remote_records'][0]['uri'] = 'at://did:plc:mallory/app.bsky.feed.post/3kxyzremote1';
		unset($dataset['counts']['atproto_sync_checkpoints'], $dataset['counts']['atproto_remote_records'], $dataset['counts']['atproto_remote_accounts']);

		$report = $this->validate($dataset);

		self::assertTrue($report->passed());
		self::assertSame(MigrationReport::STATUS_PASS, $report->status());
	}

	/**
	 * @param array<string, mixed> $dataset
	 */
	private function validate(array $dataset): MigrationReport
	{
		return (new CutoverValidator())->validateJson(
			json_encode($dataset, JSON_THROW_ON_ERROR),
			'fixture-v18.json',
		);
	}

	/**
	 * @return list<string>
	 */
	private function fields(MigrationReport $report): array
	{
		$fields = [];
		foreach ($report->violations() as $violation) {
			$fields[] = $violation->field;
		}

		return $fields;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function dataset(int $version = 18): array
	{
		$dataset = [
			'format' => CutoverValidator::FORMAT,
			'version' => $version,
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
				'revision' => 2,
				'edited_at' => '2026-11-11T11:00:00Z',
				'attachment_ids' => ['att-1'],
			]],
			'followers' => [[
				'legacy_id' => 'follower-1',
				'id' => 'follower-1',
				'local_user_id' => 'alice',
				'actor_id' => 'https://remote.example/users/bob',
				'inbox_url' => 'https://remote.example/users/bob/inbox',
				'followed_at' => '2026-11-11T10:00:00Z',
			]],
			'following' => [[
				'legacy_id' => 'follow-1',
				'id' => 'follow-1',
				'local_user_id' => 'alice',
				'actor_id' => 'https://remote.example/users/bob',
				'inbox_url' => 'https://remote.example/users/bob/inbox',
				'followed_at' => '2026-11-11T10:00:00Z',
				'follow_id' => 'https://social.example/api/v1/following/follow-1/follow',
				'undo_id' => 'https://social.example/api/v1/following/follow-1/follow/undo',
			]],
			'queue' => [[
				'id' => 'job-1',
				'type' => 'federation.deliver',
				'activity_type' => 'Create',
				'activity_id' => 'https://social.example/api/v1/posts/post-1/activity',
				'inbox' => 'https://remote.example/users/bob/inbox',
				'key_id' => 'https://social.example/@alice#main-key',
				'available_at' => '2026-11-11T10:00:00Z',
				'attempts' => 0,
				'dead_at' => null,
			]],
			'activity_log' => [[
				'activity_id' => 'https://remote.example/activities/1',
				'seen_at' => '2026-11-11T10:00:00Z',
			]],
			'revisions' => [[
				'post_id' => 'post-1',
				'revision' => 1,
				'content' => 'Hello from the old instance',
				'content_warning' => null,
				'edited_at' => '2026-11-11T10:30:00Z',
			]],
			'media' => [[
				'attachment_id' => 'att-1',
				'post_id' => 'post-1',
				'storage_key' => 'attachments/att-1.webp',
				'mime_type' => 'image/webp',
				'alt_text' => 'A sunset over the harbour',
				'byte_size' => 1024,
				'checksum_sha256' => str_repeat('a', 64),
			]],
			'reactions' => [[
				'activity_id' => 'https://remote.example/activities/like-1',
				'actor_id' => 'https://remote.example/users/bob',
				'object_id' => 'https://social.example/api/v1/posts/post-1',
				'kind' => 'like',
				'emoji' => null,
				'created_at' => '2026-11-11T12:00:00Z',
			]],
			'quotes' => [[
				'post_id' => 'post-1',
				'quoted_url' => 'https://remote.example/notes/9',
				'authorization' => null,
			]],
			'boosts' => [[
				'id' => 'https://social.example/api/v1/boosts/boost-1',
				'user_id' => 'alice',
				'post_id' => 'post-1',
				'created_at' => '2026-11-11T12:15:00Z',
			]],
			'bookmarks' => [[
				'user_id' => 'alice',
				'post_id' => 'post-1',
				'created_at' => '2026-11-11T12:20:00Z',
			]],
			'polls' => [[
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
			]],
			'post_pins' => [[
				'user_id' => 'alice',
				'post_id' => 'post-1',
				'position' => 1,
				'pinned_at' => '2026-11-11T12:25:00Z',
			]],
			'blocks' => [[
				'id' => 'block-1',
				'local_user_id' => 'alice',
				'actor_id' => 'https://remote.example/users/bob',
				'blocked_at' => '2026-11-11T12:30:00Z',
			]],
			'mutes' => [[
				'user_id' => 'alice',
				'actor_id' => 'https://remote.example/users/carol',
				'notifications' => true,
				'created_at' => '2026-11-11T12:35:00Z',
				'expires_at' => '2026-12-11T12:35:00Z',
			]],
			'account_lists' => [[
				'id' => 'list-1',
				'user_id' => 'alice',
				'title' => 'Python devs',
				'replies_policy' => 'followed',
				'exclusive' => false,
				'created_at' => '2026-11-11T12:40:00Z',
				'updated_at' => '2026-11-11T12:45:00Z',
			]],
			'account_list_members' => [[
				'list_id' => 'list-1',
				'account_id' => 'https://remote.example/users/bob',
				'created_at' => '2026-11-11T12:50:00Z',
			]],
			'followed_hashtags' => [[
				'user_id' => 'alice',
				'hashtag' => 'indieweb',
				'created_at' => '2026-11-11T12:55:00Z',
			]],
			'notifications' => [[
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
			]],
			'scheduled_posts' => [[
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
				'poll' => null,
			]],
			'stories' => [[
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
			]],
			'story_views' => [[
				'story_id' => 'story-1',
				'viewer_id' => 'https://remote.example/users/bob',
				'viewed_at' => '2026-11-11T13:20:00Z',
			]],
			'story_reactions' => [[
				'story_id' => 'story-1',
				'user_id' => 'https://remote.example/users/bob',
				'emoji' => "\u{2764}\u{FE0F}",
				'created_at' => '2026-11-11T13:21:00Z',
			]],
			'story_replies' => [[
				'id' => 'reply-1',
				'story_id' => 'story-1',
				'author_id' => 'https://remote.example/users/bob',
				'content' => 'Beautiful light',
				'created_at' => '2026-11-11T13:22:00Z',
			]],
			'media_collections' => [[
				'id' => 'collection-1',
				'owner_id' => 'alice',
				'title' => 'Harbour shots',
				'description' => 'Sunset series',
				'audience' => 'followers',
				'created_at' => '2026-11-11T13:30:00Z',
				'updated_at' => '2026-11-11T13:31:00Z',
			]],
			'media_collection_items' => [[
				'collection_id' => 'collection-1',
				'post_id' => 'post-1',
				'position' => 1,
				'added_at' => '2026-11-11T13:32:00Z',
			]],
			'keyword_filters' => [[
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
			]],
			'account_moves' => [[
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
			]],
			'reports' => [[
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
			]],
			'moderation_actions' => [[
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
			]],
			'held_posts' => [[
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
			]],
			'profile_metadata' => [[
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
			]],
			'media_processing' => [[
				'attachment_id' => 'att-1',
				'state' => 'ready',
				'attempts' => 0,
				'error' => null,
			]],
			'recommendation_preferences' => [[
				'user_id' => 'alice',
				'enabled' => true,
				'behavioral_consent' => true,
				'interests' => ['indieweb'],
				'languages' => ['en'],
				'updated_at' => '2026-11-11T14:20:00Z',
			]],
			'recommendation_feedback' => [[
				'user_id' => 'alice',
				'candidate_id' => 'https://social.example/api/v1/posts/post-1',
				'action' => 'hide',
				'created_at' => '2026-11-11T14:21:00Z',
			]],
			'recommendation_signals' => [[
				'id' => 'signal-1',
				'user_id' => 'alice',
				'kind' => 'like',
				'candidate_id' => 'https://social.example/api/v1/posts/post-1',
				'created_at' => '2026-11-11T14:22:00Z',
			]],
			'atproto_publications' => [[
				'local_user_id' => 'alice',
				'post_id' => 'post-1',
				'account_did' => 'did:plc:alice',
				'rkey' => '3kxyzabc123',
				'uri' => 'at://did:plc:alice/app.bsky.feed.post/3kxyzabc123',
				'cid' => 'bafy-test-cid',
				'pds_url' => 'https://pds.example',
				'published_at' => '2026-11-11T14:30:00Z',
			]],
			'atproto_sync_checkpoints' => [[
				'source' => 'relay',
				'cursor' => '3abc-cursor',
				'last_sequence' => 42,
				'last_event_at' => '2026-11-11T14:35:00Z',
				'last_attempt_at' => '2026-11-11T14:36:00Z',
				'last_error' => null,
				'stale' => false,
				'reconcile_required' => false,
			]],
			'atproto_remote_records' => [[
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
			]],
			'atproto_remote_accounts' => [[
				'source' => 'relay',
				'did' => 'did:plc:bob',
				'handle' => 'bob.example',
				'status' => 'active',
				'active' => true,
				'updated_at' => '2026-11-11T14:34:00Z',
			]],
			'counts' => [
				'accounts' => 1,
				'posts' => 1,
				'followers' => 1,
				'following' => 1,
				'queue' => 1,
				'activity_log' => 1,
				'revisions' => 1,
				'media' => 1,
				'reactions' => 1,
				'quotes' => 1,
				'boosts' => 1,
				'bookmarks' => 1,
				'polls' => 1,
				'post_pins' => 1,
				'blocks' => 1,
				'mutes' => 1,
				'account_lists' => 1,
				'account_list_members' => 1,
				'followed_hashtags' => 1,
				'notifications' => 1,
				'scheduled_posts' => 1,
				'stories' => 1,
				'story_views' => 1,
				'story_reactions' => 1,
				'story_replies' => 1,
				'media_collections' => 1,
				'media_collection_items' => 1,
				'keyword_filters' => 1,
				'account_moves' => 1,
				'reports' => 1,
				'moderation_actions' => 1,
				'held_posts' => 1,
				'profile_metadata' => 1,
				'media_processing' => 1,
				'recommendation_preferences' => 1,
				'recommendation_feedback' => 1,
				'recommendation_signals' => 1,
				'atproto_publications' => 1,
				'atproto_sync_checkpoints' => 1,
				'atproto_remote_records' => 1,
				'atproto_remote_accounts' => 1,
			],
		];

		if ($version === 1) {
			unset($dataset['posts'][0]['revision'], $dataset['posts'][0]['edited_at'], $dataset['posts'][0]['attachment_ids'], $dataset['revisions'], $dataset['media'], $dataset['reactions'], $dataset['quotes'], $dataset['boosts'], $dataset['bookmarks'], $dataset['polls'], $dataset['post_pins'], $dataset['blocks'], $dataset['mutes'], $dataset['account_lists'], $dataset['account_list_members'], $dataset['followed_hashtags'], $dataset['notifications'], $dataset['scheduled_posts'], $dataset['stories'], $dataset['story_views'], $dataset['story_reactions'], $dataset['story_replies'], $dataset['media_collections'], $dataset['media_collection_items'], $dataset['keyword_filters'], $dataset['account_moves'], $dataset['reports'], $dataset['moderation_actions'], $dataset['held_posts'], $dataset['profile_metadata'], $dataset['media_processing'], $dataset['recommendation_preferences'], $dataset['recommendation_feedback'], $dataset['recommendation_signals'], $dataset['atproto_publications'], $dataset['atproto_sync_checkpoints'], $dataset['atproto_remote_records'], $dataset['atproto_remote_accounts'], $dataset['counts']);
		}

		return $dataset;
	}
}
