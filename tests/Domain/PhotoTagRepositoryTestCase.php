<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Tagging\PhotoTag;
use AlohaSocial\Core\Domain\Tagging\PhotoTagRepository;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both photo-tag repositories must satisfy.
 *
 * A tag is identified by (post, subject): replacing a post's list is
 * whole-list and atomic, removing an absent name answers false, and the
 * subject read pages newest first with a stable (created_at, post_id)
 * cursor.
 */
abstract class PhotoTagRepositoryTestCase extends TestCase
{
	abstract protected function repository(): PhotoTagRepository;

	public function testReplaceForPostWritesTheWholeListAndIsIdempotent(): void
	{
		$repository = $this->repository();
		$repository->replaceForPost('post-1', [
			$this->tag('post-1', 'alice'),
			$this->tag('post-1', 'bob'),
		]);
		$repository->replaceForPost('post-1', [
			$this->tag('post-1', 'bob'),
			$this->tag('post-1', 'carol'),
		]);

		$tags = $repository->tagsForPost('post-1');
		self::assertSame(
			['bob', 'carol'],
			array_map(static fn (PhotoTag $tag): string => $tag->subject, $tags),
		);

		$repository->replaceForPost('post-1', []);
		self::assertSame([], $repository->tagsForPost('post-1'));
	}

	public function testReplaceForPostRejectsATagOfAnotherPost(): void
	{
		$this->expectException(DatabaseException::class);
		$this->repository()->replaceForPost('post-1', [$this->tag('post-2', 'alice')]);
	}

	public function testRemoveAnswersWhetherANameWasPresent(): void
	{
		$repository = $this->repository();
		$repository->replaceForPost('post-1', [$this->tag('post-1', 'alice')]);

		self::assertTrue($repository->remove('post-1', 'alice'));
		self::assertFalse($repository->remove('post-1', 'alice'));
		self::assertFalse($repository->remove('post-1', 'bob'));
		self::assertSame([], $repository->tagsForPost('post-1'));
	}

	public function testTagsForSubjectPagesNewestFirstWithACursor(): void
	{
		$repository = $this->repository();
		$repository->replaceForPost('post-1', [$this->tag('post-1', 'alice', '2026-11-11T10:00:00Z')]);
		$repository->replaceForPost('post-2', [$this->tag('post-2', 'alice', '2026-11-11T10:01:00Z')]);
		$repository->replaceForPost('post-3', [$this->tag('post-3', 'alice', '2026-11-11T10:02:00Z')]);
		$repository->replaceForPost('post-4', [$this->tag('post-4', 'bob', '2026-11-11T10:03:00Z')]);

		$first = $repository->tagsForSubject('alice', 2);
		self::assertSame(['post-3', 'post-2'], array_map(static fn (PhotoTag $t): string => $t->postId, $first));

		$last = $first[1];
		$second = $repository->tagsForSubject('alice', 2, $last->createdAt, $last->postId);
		self::assertSame(['post-1'], array_map(static fn (PhotoTag $t): string => $t->postId, $second));

		$oldest = $second[0];
		self::assertSame(
			[],
			$repository->tagsForSubject('alice', 2, $oldest->createdAt, $oldest->postId),
		);
	}

	public function testTagsForPostOrdersByCreationThenSubject(): void
	{
		$repository = $this->repository();
		$repository->replaceForPost('post-1', [
			$this->tag('post-1', 'carol', '2026-11-11T10:02:00Z'),
			$this->tag('post-1', 'alice', '2026-11-11T10:01:00Z'),
			$this->tag('post-1', 'bob', '2026-11-11T10:01:00Z'),
		]);

		self::assertSame(
			['alice', 'bob', 'carol'],
			array_map(static fn (PhotoTag $t): string => $t->subject, $repository->tagsForPost('post-1')),
		);
	}

	private function tag(string $postId, string $subject, string $createdAt = '2026-11-11T10:00:00Z'): PhotoTag
	{
		return new PhotoTag(
			postId: $postId,
			subject: $subject,
			actorId: 'https://social.example/@' . $subject,
			handle: $subject,
			localId: $subject,
			createdAt: Time::parse($createdAt),
			taggedBy: 'author',
		);
	}
}
