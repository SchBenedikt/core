<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\LinkCard;

use AlohaSocial\Core\Domain\LinkCard\InMemoryLinkCardRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkCard;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\LinkCard\LinkCardService;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use PHPUnit\Framework\TestCase;

final class LinkCardServiceTest extends TestCase
{
	private InMemoryLinkCardRepository $cards;

	private InMemoryJobQueue $queue;

	private LinkCardService $service;

	protected function setUp(): void
	{
		$this->cards = new InMemoryLinkCardRepository();
		$this->queue = new InMemoryJobQueue(
			new FrozenClock(Time::parse('2026-11-29T12:00:00Z')),
			new SequenceIdGenerator(),
		);
		$this->service = $this->serviceWith([]);
	}

	public function testAPublicPostWithALinkQueuesOnePreviewJob(): void
	{
		$this->service->schedule($this->post('p1', Visibility::Public, 'read https://Example.com:443/a#x now'));

		$jobs = $this->queue->pending();
		self::assertCount(1, $jobs);

		$job = $jobs[0];
		self::assertSame(JobType::LINK_PREVIEW, $job->type);
		self::assertSame('p1', $job->payload['post_id']);
		self::assertSame(1, $job->payload['revision']);
		self::assertSame('https://example.com/a', $job->payload['url']);
		self::assertNotNull($job->subject);
		self::assertTrue($job->subject->isAccount());
		self::assertSame('author-1', $job->subject->id);
	}

	public function testAnUnlistedPostIsEligibleButRestrictedVisibilitiesAreNot(): void
	{
		$this->service->schedule($this->post('p1', Visibility::Unlisted, 'https://example.com/a'));
		$this->service->schedule($this->post('p2', Visibility::Followers, 'https://example.com/b'));
		$this->service->schedule($this->post('p3', Visibility::Direct, 'https://example.com/c', ['reader-1']));

		$jobs = $this->queue->pending();
		self::assertCount(1, $jobs);
		self::assertSame('p1', $jobs[0]->payload['post_id']);
	}

	public function testAPostWithoutALinkQueuesNothing(): void
	{
		$this->service->schedule($this->post('p1', Visibility::Public, 'plain words only'));

		self::assertSame(0, $this->queue->pendingCount());
	}

	public function testTheFeatureSwitchStopsScheduling(): void
	{
		$service = $this->serviceWith(['link_preview.enabled' => 'false']);
		$service->schedule($this->post('p1', Visibility::Public, 'https://example.com/a'));

		self::assertSame(0, $this->queue->pendingCount());
		self::assertFalse($service->enabled());
	}

	public function testSchedulingClearsStaleCardsBeforeQueueing(): void
	{
		$this->cards->put(new LinkCard(
			postId: 'p1',
			revision: 1,
			url: 'https://example.com/old',
			fetchedAt: Time::parse('2026-11-29T11:00:00Z'),
			title: 'Stale',
		));

		// An edit that drops the link must not leave the old card behind.
		$this->service->schedule($this->post('p1', Visibility::Public, 'no link anymore', revision: 2));

		self::assertSame([], $this->service->cardsForPosts(['p1']));
		self::assertSame(0, $this->queue->pendingCount());
	}

	public function testRemoveForPostDropsEveryRevision(): void
	{
		$this->cards->put(new LinkCard('p1', 1, 'https://example.com/a', Time::parse('2026-11-29T11:00:00Z')));
		$this->cards->put(new LinkCard('p1', 2, 'https://example.com/a', Time::parse('2026-11-29T11:30:00Z')));

		$this->service->removeForPost('p1');

		self::assertSame([], $this->service->cardsForPosts(['p1']));
	}

	public function testPresentEmitsTheApiShape(): void
	{
		$card = new LinkCard(
			postId: 'p1',
			revision: 1,
			url: 'https://example.com/a',
			fetchedAt: Time::parse('2026-11-29T12:00:00Z'),
			title: 'Title',
			description: 'Desc',
			imageAttachmentId: 'att-1',
		);

		self::assertSame(
			['url' => 'https://example.com/a', 'title' => 'Title', 'description' => 'Desc', 'image_url' => 'https://social.example/api/v1/media/att-1'],
			$this->service->present($card, 'https://social.example/api/v1/media/att-1'),
		);
	}

	/**
	 * @param array<string, string> $configuration
	 */
	private function serviceWith(array $configuration): LinkCardService
	{
		return new LinkCardService(
			$this->cards,
			$this->queue,
			new ArrayConfig(['social' => $configuration]),
		);
	}

	/**
	 * @param list<string> $recipients
	 */
	private function post(
		string $id,
		Visibility $visibility,
		string $content,
		array $recipients = [],
		int $revision = 1,
	): Post {
		return new Post(
			id: $id,
			authorId: 'author-1',
			content: $content,
			visibility: $visibility,
			publishedAt: Time::parse('2026-11-29T10:00:00Z'),
			recipientIds: $recipients,
			revision: $revision,
		);
	}
}
