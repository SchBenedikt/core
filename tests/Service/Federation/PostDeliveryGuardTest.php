<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Service\Federation\InvalidJobPayloadException;
use AlohaSocial\Core\Service\Federation\PostDeliveryGuard;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The dispatch-time ordering rule for post activities.
 *
 * A queued Create/Update/Delete is a snapshot; the guard re-reads the post
 * so a late retry cannot resurrect a deleted post or regress a newer
 * revision the peer already applied.
 */
final class PostDeliveryGuardTest extends TestCase
{
	private const POST = 'post-1';

	private InMemoryPostRepository $posts;

	private PostDeliveryGuard $guard;

	protected function setUp(): void
	{
		$this->posts = new InMemoryPostRepository();
		$this->guard = new PostDeliveryGuard($this->posts);
	}

	public function testACreateIsCurrentWhileThePostIsStillAtItsRevision(): void
	{
		$this->posts->insert($this->post(revision: 1));

		self::assertTrue($this->guard->isCurrent($this->descriptor('create', 1)));
	}

	public function testACreateIsStaleOnceThePostMovedOn(): void
	{
		// Edited before first delivery: the queued Update carries the newer
		// state, so the revision-1 Create must not arrive last and regress it.
		$this->posts->insert($this->post(revision: 2));

		self::assertFalse($this->guard->isCurrent($this->descriptor('create', 1)));
	}

	public function testAnUpdateIsCurrentOnlyAtTheLiveRevision(): void
	{
		$this->posts->insert($this->post(revision: 3));

		self::assertTrue($this->guard->isCurrent($this->descriptor('update', 3)));
		self::assertFalse($this->guard->isCurrent($this->descriptor('update', 2)));
		self::assertFalse($this->guard->isCurrent($this->descriptor('update', 4)));
	}

	public function testADeletedPostAcceptsOnlyItsDelete(): void
	{
		$this->posts->insert($this->post(revision: 1, deleted: true));

		self::assertTrue($this->guard->isCurrent($this->descriptor('delete', 1)));
		self::assertFalse($this->guard->isCurrent($this->descriptor('create', 1)));
		self::assertFalse($this->guard->isCurrent($this->descriptor('update', 1)));
	}

	public function testALivePostNeverDeliversADelete(): void
	{
		$this->posts->insert($this->post(revision: 2));

		self::assertFalse($this->guard->isCurrent($this->descriptor('delete', 2)));
	}

	public function testAnUnknownPostIsNotCurrent(): void
	{
		self::assertFalse($this->guard->isCurrent($this->descriptor('create', 1)));
	}

	public function testAMalformedDescriptorIsTerminal(): void
	{
		$this->posts->insert($this->post(revision: 1));

		$this->expectException(InvalidJobPayloadException::class);
		$this->guard->isCurrent(['post_id' => self::POST]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function descriptor(string $operation, int $revision): array
	{
		return [
			'post_id' => self::POST,
			'operation' => $operation,
			'revision' => $revision,
		];
	}

	private function post(int $revision, bool $deleted = false): Post
	{
		return new Post(
			self::POST,
			'alice',
			'content',
			Visibility::Public,
			Time::parse('2026-11-13T12:00:00Z'),
			deletedAt: $deleted ? Time::parse('2026-11-13T13:00:00Z') : null,
			revision: $revision,
		);
	}
}
