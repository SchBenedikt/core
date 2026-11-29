<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Post\ReplyGrant;
use AlohaSocial\Core\Domain\Post\ReplyGrantRepository;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

abstract class ReplyGrantRepositoryTestCase extends TestCase
{
	abstract protected function repository(): ReplyGrantRepository;

	public function testAGrantRoundTripsWithItsObjectsAndActors(): void
	{
		$repository = $this->repository();
		$repository->insert($this->grant());

		$found = $repository->find('grant-1');
		self::assertNotNull($found);
		self::assertSame('https://social.example/api/v1/posts/target-1', $found->targetObjectId);
		self::assertSame('https://remote.example/notes/reply-1', $found->replyObjectId);
		self::assertSame('https://remote.example/@carol', $found->replyActorId);
		self::assertSame('alice', $found->authorId);
		self::assertSame('2026-11-11T10:00:00Z', Time::format($found->createdAt));
		self::assertNull($repository->find('missing'));
	}

	public function testOneReplyCannotCarryTwoGrants(): void
	{
		$repository = $this->repository();
		$repository->insert($this->grant());

		$this->expectException(DatabaseException::class);

		$repository->insert(new ReplyGrant(
			id: 'grant-2',
			targetObjectId: 'https://social.example/api/v1/posts/target-2',
			replyObjectId: 'https://remote.example/notes/reply-1',
			replyActorId: 'https://remote.example/@carol',
			authorId: 'alice',
			createdAt: Time::parse('2026-11-11T10:00:00Z'),
		));
	}

	public function testTheSameGrantIdCannotBeStoredTwice(): void
	{
		$repository = $this->repository();
		$repository->insert($this->grant());

		$this->expectException(DatabaseException::class);

		$repository->insert($this->grant());
	}

	private function grant(): ReplyGrant
	{
		return new ReplyGrant(
			id: 'grant-1',
			targetObjectId: 'https://social.example/api/v1/posts/target-1',
			replyObjectId: 'https://remote.example/notes/reply-1',
			replyActorId: 'https://remote.example/@carol',
			authorId: 'alice',
			createdAt: Time::parse('2026-11-11T10:00:00Z'),
		);
	}
}
