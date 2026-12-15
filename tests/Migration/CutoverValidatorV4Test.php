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
 * Version 4 is additive over version 3: polls and profile pins are
 * cross-checked. These tests fail against a validator that ignores
 * the v4 sections, and pin that version-3 exports keep validating
 * exactly as before.
 */
final class CutoverValidatorV4Test extends TestCase
{
	public function testAConsistentVersionFourExportPasses(): void
	{
		$report = $this->validate($this->dataset());

		self::assertTrue($report->passed());
		self::assertSame([], $report->violations());
	}

	public function testAPollForAnUnknownPostIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['polls'][0]['post_id'] = 'unknown-post';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testADuplicatePollForOnePostIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['polls'][] = $dataset['polls'][0];
		$dataset['counts']['polls'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testAPollWithTooFewOptionsIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['polls'][0]['options'] = [$dataset['polls'][0]['options'][0]];
		$dataset['polls'][0]['votes_count'] = 3;
		$dataset['polls'][0]['voters_count'] = 3;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('options', $this->fields($report));
	}

	public function testAPollOptionTitleTooLongIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['polls'][0]['options'][0]['title'] = str_repeat('x', 51);

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('title', $this->fields($report));
	}

	public function testAPollWithMoreVotersThanVotesIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['polls'][0]['voters_count'] = 5;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('voters_count', $this->fields($report));
	}

	public function testAPollWhoseOptionVotesDoNotSumWarnsButPasses(): void
	{
		$dataset = $this->dataset();
		$dataset['polls'][0]['options'][1]['votes_count'] = 2;

		$report = $this->validate($dataset);

		self::assertTrue($report->passed());
		self::assertSame(MigrationReport::STATUS_WARN, $report->status());
		self::assertCount(1, $report->warnings());
		self::assertSame('votes_count', $report->warnings()[0]->field);
	}

	public function testAPinForAnUnknownAccountIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['post_pins'][0]['user_id'] = 'mallory';

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('user_id', $this->fields($report));
	}

	public function testAPinPositionsMustBeContiguous(): void
	{
		$dataset = $this->dataset();
		$dataset['post_pins'][] = [
			'user_id' => 'alice',
			'post_id' => 'post-1',
			'position' => 3,
			'pinned_at' => '2026-11-11T12:26:00Z',
		];
		$dataset['counts']['post_pins'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('position', $this->fields($report));
	}

	public function testADuplicatePinPairIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['post_pins'][] = $dataset['post_pins'][0];
		$dataset['counts']['post_pins'] = 2;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('post_id', $this->fields($report));
	}

	public function testAPinPositionOutOfRangeIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['post_pins'][0]['position'] = 6;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('position', $this->fields($report));
	}

	public function testACountsMismatchForPollsIsReported(): void
	{
		$dataset = $this->dataset();
		$dataset['counts']['polls'] = 7;

		$report = $this->validate($dataset);

		self::assertFalse($report->passed());
		self::assertContains('polls', $this->fields($report));
	}

	public function testVersionThreeExportsStillValidateAndIgnoreVersionFourSections(): void
	{
		$dataset = $this->dataset(3);
		$dataset['polls'][0]['post_id'] = 'unknown-post';
		unset($dataset['counts']['polls'], $dataset['counts']['post_pins']);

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
			'fixture-v4.json',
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
	private function dataset(int $version = 4): array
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
			],
		];

		if ($version === 1) {
			unset($dataset['posts'][0]['revision'], $dataset['posts'][0]['edited_at'], $dataset['posts'][0]['attachment_ids'], $dataset['revisions'], $dataset['media'], $dataset['reactions'], $dataset['quotes'], $dataset['boosts'], $dataset['bookmarks'], $dataset['polls'], $dataset['post_pins'], $dataset['counts']);
		}

		return $dataset;
	}
}
