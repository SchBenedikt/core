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
 * Version 6 is additive over version 5: account lists with members
 * and followed hashtags are cross-checked. These tests fail against
 * a validator that ignores the v6 sections, and pin that version-5
 * exports keep validating exactly as before.
 */
final class CutoverValidatorV6Test extends TestCase
{
	public function testAConsistentVersionSixExportPasses(): void
	{
		$report = $this->validate($this->dataset());

		self::assertTrue($report->passed());
		self::assertSame([], $report->violations());
	}

	public function testAListForAnUnknownAccountIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['account_lists'][0]['user_id'] = 'mallory';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('user_id', $this->fields($report));
	}

	public function testAListWithAnUnknownRepliesPolicyIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['account_lists'][0]['replies_policy'] = 'everyone';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('replies_policy', $this->fields($report));
	}

	public function testAListWithAnEmptyTitleIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['account_lists'][0]['title'] = '   ';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('title', $this->fields($report));
	}

	public function testADuplicateListIdIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['account_lists'][] = $dataset['account_lists'][0];
		$dataset['counts']['account_lists'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('id', $this->fields($report));
	}

	public function testAMemberOfAnUnknownListIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['account_list_members'][0]['list_id'] = 'unknown-list';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('list_id', $this->fields($report));
	}

	public function testADuplicateMembershipPairIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['account_list_members'][] = $dataset['account_list_members'][0];
		$dataset['counts']['account_list_members'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('account_id', $this->fields($report));
	}

	public function testAHashtagForAnUnknownAccountIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['followed_hashtags'][0]['user_id'] = 'mallory';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('user_id', $this->fields($report));
	}

	public function testANonNormalizedHashtagIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['followed_hashtags'][0]['hashtag'] = '#IndieWeb';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('hashtag', $this->fields($report));
	}

	public function testADuplicateHashtagPairIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['followed_hashtags'][] = $dataset['followed_hashtags'][0];
		$dataset['counts']['followed_hashtags'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('hashtag', $this->fields($report));
	}

	public function testACountsMismatchForAccountListsIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['counts']['account_lists'] = 7;

		$report = $this->validate($dataset);

		// The declared count also surfaces as a member mismatch cascade:
		// assert the counts record itself is among the findings.
		$records = [];
		foreach ($report->violations() as $violation) {
			$records[] = $violation->record;
		}
		self::assertFalse($report->passed());
		self::assertContains('counts', $records);
		self::assertContains('account_lists', $this->fields($report));
	}

	public function testVersionFiveExportsStillValidateAndIgnoreVersionSixSections(): void
	{
		$dataset = $this->dataset(5);
		$dataset['account_lists'][0]['user_id'] = 'mallory';
		unset($dataset['counts']['account_lists'], $dataset['counts']['account_list_members'], $dataset['counts']['followed_hashtags']);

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
			'fixture-v6.json',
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
	private function dataset(int $version = 6): array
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
			],
		];

		if ($version === 1) {
			unset($dataset['posts'][0]['revision'], $dataset['posts'][0]['edited_at'], $dataset['posts'][0]['attachment_ids'], $dataset['revisions'], $dataset['media'], $dataset['reactions'], $dataset['quotes'], $dataset['boosts'], $dataset['bookmarks'], $dataset['polls'], $dataset['post_pins'], $dataset['blocks'], $dataset['mutes'], $dataset['account_lists'], $dataset['account_list_members'], $dataset['followed_hashtags'], $dataset['counts']);
		}

		return $dataset;
	}
}
