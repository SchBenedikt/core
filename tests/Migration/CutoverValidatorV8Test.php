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
 * Version 8 is additive over version 7: scheduled posts are
 * cross-checked. These tests fail against a validator that ignores
 * the v8 section, and pin that version-7 exports keep validating
 * exactly as before.
 */
final class CutoverValidatorV8Test extends TestCase
{
	public function testAConsistentVersionEightExportPasses(): void
	{
		$report = $this->validate($this->dataset());

		self::assertTrue($report->passed());
		self::assertSame([], $report->violations());
	}

	public function testAScheduleForAnUnknownAuthorIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['scheduled_posts'][0]['author_id'] = 'mallory';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('author_id', $this->fields($report));
	}

	public function testAnUnpublishedScheduleReservingAnExportedPostIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['scheduled_posts'][0]['post_id'] = 'post-1';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testAPublishedScheduleWithoutItsPostIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['scheduled_posts'][0]['state'] = 'published';
		$dataset['scheduled_posts'][0]['published_at'] = '2026-11-12T10:00:00Z';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testADuplicateScheduleIdIsReported(): void
	{
		$dataset = $this->dataset();
		$second = $dataset['scheduled_posts'][0];
		$second['id'] = 'schedule-1';
		$second['post_id'] = 'post-3';
		$dataset['scheduled_posts'][] = $second;
		$dataset['counts']['scheduled_posts'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('id', $this->fields($report));
	}

	public function testADuplicateReservedPostIdIsReported(): void
	{
		$dataset = $this->dataset();
		$second = $dataset['scheduled_posts'][0];
		$second['id'] = 'schedule-2';
		$dataset['scheduled_posts'][] = $second;
		$dataset['counts']['scheduled_posts'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testARecipientsOnANonDirectScheduleAreReported(): void
	{
		$dataset = $this->dataset();
		$dataset['scheduled_posts'][0]['recipient_ids'] = ['alice'];

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('recipient_ids', $this->fields($report));
	}

	public function testAnUnknownScheduledAttachmentIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['scheduled_posts'][0]['attachment_ids'] = ['att-missing'];

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('attachment_ids', $this->fields($report));
	}

	public function testAScheduledPollWithTwoExpiriesIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['scheduled_posts'][0]['poll'] = [
			'options' => ['Yes', 'No'],
			'multiple' => false,
			'hide_totals' => false,
			'expires_in' => 3600,
			'expires_at' => '2026-11-12T11:00:00Z',
		];

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('expires_in', $this->fields($report));
	}

	public function testAScheduledPollExpiryOutOfRangeIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['scheduled_posts'][0]['poll'] = [
			'options' => ['Yes', 'No'],
			'multiple' => false,
			'hide_totals' => false,
			'expires_in' => 100,
			'expires_at' => null,
		];

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('expires_in', $this->fields($report));
	}

	public function testAnUnknownVisibilityIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['scheduled_posts'][0]['visibility'] = 'everyone';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('visibility', $this->fields($report));
	}

	public function testACountsMismatchForScheduledPostsIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['counts']['scheduled_posts'] = 7;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('scheduled_posts', $this->fields($report));
	}

	public function testVersionSevenExportsStillValidateAndIgnoreVersionEightSections(): void
	{
		$dataset = $this->dataset(7);
		$dataset['scheduled_posts'][0]['author_id'] = 'mallory';
		unset($dataset['counts']['scheduled_posts']);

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
			'fixture-v8.json',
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
	private function dataset(int $version = 8): array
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
			],
		];

		if ($version === 1) {
			unset($dataset['posts'][0]['revision'], $dataset['posts'][0]['edited_at'], $dataset['posts'][0]['attachment_ids'], $dataset['revisions'], $dataset['media'], $dataset['reactions'], $dataset['quotes'], $dataset['boosts'], $dataset['bookmarks'], $dataset['polls'], $dataset['post_pins'], $dataset['blocks'], $dataset['mutes'], $dataset['account_lists'], $dataset['account_list_members'], $dataset['followed_hashtags'], $dataset['notifications'], $dataset['scheduled_posts'], $dataset['counts']);
		}

		return $dataset;
	}
}
