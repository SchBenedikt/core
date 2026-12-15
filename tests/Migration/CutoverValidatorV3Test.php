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
 * Version 3 is additive over version 2: boosts and bookmarks are
 * cross-checked against the exported accounts and posts. These tests
 * fail against a validator that ignores the v3 sections, and pin that
 * version-2 exports keep validating exactly as before.
 */
final class CutoverValidatorV3Test extends TestCase
{
	public function testAConsistentVersionThreeExportPasses(): void
	{
		$report = $this->validate($this->dataset());

		self::assertTrue($report->passed());
		self::assertSame([], $report->violations());
	}

	public function testABoostForAnUnknownPostIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['boosts'][0]['post_id'] = 'unknown-post';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testABoostForAnUnknownAccountIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['boosts'][0]['user_id'] = 'mallory';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('user_id', $this->fields($report));
	}

	public function testADuplicateBoostPairIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['boosts'][] = [
			'id' => 'https://social.example/api/v1/boosts/boost-2',
			'user_id' => 'alice',
			'post_id' => 'post-1',
			'created_at' => '2026-11-11T12:30:00Z',
		];
		$dataset['counts']['boosts'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testADuplicateBoostActivityIdIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['boosts'][] = $dataset['boosts'][0];
		$dataset['counts']['boosts'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('id', $this->fields($report));
	}

	public function testABookmarkForAnUnknownPostIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['bookmarks'][0]['post_id'] = 'unknown-post';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testADuplicateBookmarkPairIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['bookmarks'][] = $dataset['bookmarks'][0];
		$dataset['counts']['bookmarks'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testACountsMismatchForBoostsIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['counts']['boosts'] = 7;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('boosts', $this->fields($report));
	}

	public function testVersionTwoExportsStillValidateAndIgnoreVersionThreeSections(): void
	{
		$dataset = $this->dataset(2);
		$dataset['boosts'][0]['post_id'] = 'unknown-post';
		unset($dataset['counts']['boosts'], $dataset['counts']['bookmarks']);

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
			'fixture-v3.json',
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
	private function dataset(int $version = 3): array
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
			],
		];

		if ($version === 1) {
			unset($dataset['posts'][0]['revision'], $dataset['posts'][0]['edited_at'], $dataset['posts'][0]['attachment_ids'], $dataset['revisions'], $dataset['media'], $dataset['reactions'], $dataset['quotes'], $dataset['boosts'], $dataset['bookmarks'], $dataset['counts']);
		}

		return $dataset;
	}
}
