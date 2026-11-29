<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Account\FeaturedTag;
use AlohaSocial\Core\Domain\Account\InMemoryFeaturedTagRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\FeaturedTagLimitException;
use AlohaSocial\Core\Service\FeaturedTagService;
use AlohaSocial\Core\Service\InvalidHashtagException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * Featuring, unfeaturing, listing and suggesting public profile hashtags.
 */
final class FeaturedTagServiceTest extends TestCase
{
	private InMemoryFeaturedTagRepository $tags;

	private InMemoryPostRepository $posts;

	private FeaturedTagService $service;

	protected function setUp(): void
	{
		$this->tags = new InMemoryFeaturedTagRepository();
		$this->posts = new InMemoryPostRepository();
		$this->service = new FeaturedTagService(
			$this->tags,
			$this->posts,
			new FrozenClock(Time::parse('2026-11-25T12:00:00Z')),
		);
	}

	public function testFeatureNormalizesIsIdempotentAndScoped(): void
	{
		[$first, $created] = $this->service->feature('alice', '#DevOps');
		self::assertTrue($created);
		self::assertSame('devops', $first->tag);
		self::assertSame('2026-11-25T12:00:00Z', Time::format($first->featuredAt));

		[$again, $createdAgain] = $this->service->feature('alice', 'devops');
		self::assertFalse($createdAgain);
		self::assertSame('devops', $again->tag);
		self::assertSame(1, $this->tags->count('alice'));

		self::assertSame([], $this->service->tagNames('bob'));
		$this->service->feature('bob', 'rust');
		self::assertSame(['rust'], $this->service->tagNames('bob'));
		self::assertSame(['devops'], $this->service->tagNames('alice'));
	}

	public function testFeatureRejectsInvalidNames(): void
	{
		$this->expectException(InvalidHashtagException::class);
		$this->service->feature('alice', 'not a tag!');
	}

	public function testFeatureEnforcesTheProfileLimit(): void
	{
		for ($index = 0; $index < FeaturedTag::MAX_PER_ACCOUNT; $index++) {
			$this->service->feature('alice', 'tag' . $index);
		}

		$this->expectException(FeaturedTagLimitException::class);
		$this->service->feature('alice', 'eleven');
	}

	public function testUnfeatureIsOwnerScopedAndValidates(): void
	{
		$this->service->feature('alice', 'devops');

		self::assertFalse($this->service->unfeature('bob', 'devops'));
		self::assertTrue($this->service->unfeature('alice', '#DevOps'));
		self::assertSame([], $this->service->tagNames('alice'));
		self::assertFalse($this->service->unfeature('alice', 'devops'));
	}

	public function testSuggestionsAreMostUsedUnfeaturedTags(): void
	{
		$this->posts->insert($this->post('p1', 'alice', '#php #devops'));
		$this->posts->insert($this->post('p2', 'alice', '#php'));
		$this->posts->insert($this->post('p3', 'alice', '#rust', Visibility::Unlisted));
		$this->posts->insert($this->post('p4', 'alice', '#hidden', Visibility::Followers));
		$this->posts->insert($this->post('p5', 'bob', '#php #other'));
		$this->service->feature('alice', 'devops');

		// php leads on use count, devops is already featured, #hidden is
		// followers-only and bob's posts never count for alice.
		self::assertSame(['php', 'rust'], $this->service->suggestions('alice'));
		self::assertSame([], $this->service->suggestions('carol'));
	}

	public function testStatsReportPublicAndUnlistedPostCounts(): void
	{
		$this->posts->insert($this->post('p1', 'alice', '#devops'));
		$this->posts->insert($this->post('p2', 'alice', '#devops', Visibility::Unlisted, '2026-11-26T10:00:00Z'));
		$this->posts->insert($this->post('p3', 'alice', '#devops', Visibility::Followers));

		$stats = $this->service->stats('alice', ['devops', 'missing']);
		self::assertSame(2, $stats['devops']['uses']);
		self::assertSame('2026-11-26T10:00:00Z', Time::format($stats['devops']['last']));
		self::assertArrayNotHasKey('missing', $stats);
	}

	private function post(
		string $id,
		string $author,
		string $content,
		Visibility $visibility = Visibility::Public,
		string $publishedAt = '2026-11-25T10:00:00Z',
	): Post {
		return new Post(
			$id,
			$author,
			$content,
			$visibility,
			Time::parse($publishedAt),
		);
	}
}
