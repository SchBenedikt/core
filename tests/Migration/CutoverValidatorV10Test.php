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
 * Version 10 is additive over version 9: media collections and
 * their items are cross-checked. These tests fail against a
 * validator that ignores the v10 sections, and pin that version-9
 * exports keep validating exactly as before.
 */
final class CutoverValidatorV10Test extends TestCase
{
	public function testAConsistentVersionTenExportPasses(): void
	{
		$report = $this->validate($this->dataset());

		self::assertTrue($report->passed());
		self::assertSame([], $report->violations());
	}

	public function testACollectionForAnUnknownOwnerIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['media_collections'][0]['owner_id'] = 'mallory';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('owner_id', $this->fields($report));
	}

	public function testADirectCollectionIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['media_collections'][0]['audience'] = 'direct';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('audience', $this->fields($report));
	}

	public function testACollectionWithAnEmptyTitleIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['media_collections'][0]['title'] = '   ';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('title', $this->fields($report));
	}

	public function testACollectionUpdatedBeforeCreationIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['media_collections'][0]['updated_at'] = '2026-11-11T13:29:00Z';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('updated_at', $this->fields($report));
	}

	public function testADuplicateCollectionIdIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['media_collections'][] = $dataset['media_collections'][0];
		$dataset['counts']['media_collections'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('id', $this->fields($report));
	}

	public function testAnItemForAnUnknownCollectionIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['media_collection_items'][0]['collection_id'] = 'unknown-collection';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('collection_id', $this->fields($report));
	}

	public function testAnItemForAnUnknownPostIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['media_collection_items'][0]['post_id'] = 'unknown-post';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testAnItemWithAnotherAuthorsPostIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['accounts'][] = [
			'legacy_user_id' => 'bob',
			'local_user_id' => 'bob',
			'actor_url' => 'https://social.example/@bob',
			'key_id' => 'https://social.example/@bob#main-key',
		];
		$bobsPost = $dataset['posts'][0];
		$bobsPost['legacy_id'] = 'post-2';
		$bobsPost['id'] = 'post-2';
		$bobsPost['author_id'] = 'bob';
		$bobsPost['note_url'] = 'https://social.example/api/v1/posts/post-2';
		$bobsPost['create_id'] = 'https://social.example/api/v1/posts/post-2/activity';
		$bobsPost['delete_id'] = 'https://social.example/api/v1/posts/post-2/delete';
		unset($bobsPost['revision'], $bobsPost['edited_at'], $bobsPost['attachment_ids']);
		$dataset['posts'][] = $bobsPost;
		$dataset['counts']['accounts'] = 2;
		$dataset['counts']['posts'] = 2;
		$dataset['media_collection_items'][0]['post_id'] = 'post-2';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testADuplicateItemPairIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['media_collection_items'][] = $dataset['media_collection_items'][0];
		$dataset['counts']['media_collection_items'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testADuplicateItemPositionIsReported(): void
	{
		$dataset = $this->dataset();
		$alicesPost = $dataset['posts'][0];
		$alicesPost['legacy_id'] = 'post-2';
		$alicesPost['id'] = 'post-2';
		$alicesPost['note_url'] = 'https://social.example/api/v1/posts/post-2';
		$alicesPost['create_id'] = 'https://social.example/api/v1/posts/post-2/activity';
		$alicesPost['delete_id'] = 'https://social.example/api/v1/posts/post-2/delete';
		unset($alicesPost['revision'], $alicesPost['edited_at'], $alicesPost['attachment_ids']);
		$dataset['posts'][] = $alicesPost;
		$dataset['counts']['posts'] = 2;
		$dataset['media_collection_items'][] = [
			'collection_id' => 'collection-1',
			'post_id' => 'post-2',
			'position' => 1,
			'added_at' => '2026-11-11T13:33:00Z',
		];
		$dataset['counts']['media_collection_items'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('position', $this->fields($report));
	}

	public function testACountsMismatchForMediaCollectionsIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['counts']['media_collections'] = 7;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('media_collections', $this->fields($report));
	}

	public function testVersionNineExportsStillValidateAndIgnoreVersionTenSections(): void
	{
		$dataset = $this->dataset(9);
		$dataset['media_collections'][0]['owner_id'] = 'mallory';
		unset($dataset['counts']['media_collections'], $dataset['counts']['media_collection_items']);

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
			'fixture-v10.json',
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
	private function dataset(int $version = 10): array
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
			],
		];

		if ($version === 1) {
			unset($dataset['posts'][0]['revision'], $dataset['posts'][0]['edited_at'], $dataset['posts'][0]['attachment_ids'], $dataset['revisions'], $dataset['media'], $dataset['reactions'], $dataset['quotes'], $dataset['boosts'], $dataset['bookmarks'], $dataset['polls'], $dataset['post_pins'], $dataset['blocks'], $dataset['mutes'], $dataset['account_lists'], $dataset['account_list_members'], $dataset['followed_hashtags'], $dataset['notifications'], $dataset['scheduled_posts'], $dataset['stories'], $dataset['story_views'], $dataset['story_reactions'], $dataset['story_replies'], $dataset['media_collections'], $dataset['media_collection_items'], $dataset['counts']);
		}

		return $dataset;
	}
}
