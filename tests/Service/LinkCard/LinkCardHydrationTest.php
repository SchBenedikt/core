<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\LinkCard;

use AlohaSocial\Core\Domain\LinkCard\InMemoryLinkCardRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkCard;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Image\GdImageProcessor;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Service\LinkCard\LinkCardService;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Cards reach API shapes only through the media presenter, which resolves
 * the preview image to our own media URL.
 */
final class LinkCardHydrationTest extends TestCase
{
	private InMemoryLinkCardRepository $cards;

	private InMemoryAttachmentRepository $attachments;

	private InMemoryPostRepository $posts;

	private MediaService $media;

	protected function setUp(): void
	{
		$this->cards = new InMemoryLinkCardRepository();
		$this->attachments = new InMemoryAttachmentRepository();
		$this->posts = new InMemoryPostRepository();

		$clock = new FrozenClock(Time::parse('2026-11-29T12:00:00Z'));
		$config = new ArrayConfig(['social' => ['instance.url' => 'https://social.example']]);
		$linkCards = new LinkCardService(
			$this->cards,
			new InMemoryJobQueue($clock, new SequenceIdGenerator()),
			$config,
		);

		$this->media = new MediaService(
			attachments: $this->attachments,
			posts: $this->posts,
			blobs: new InMemoryBlobStore(),
			images: new GdImageProcessor(),
			config: $config,
			clock: $clock,
			ids: new RandomIdGenerator(),
			linkCards: $linkCards,
		);
	}

	public function testPresentPostIncludesTheCardWithItsMediaUrl(): void
	{
		$this->attachments->insert($this->image('att-1'));
		$this->cards->put(new LinkCard(
			postId: 'p1',
			revision: 1,
			url: 'https://example.com/a',
			fetchedAt: Time::parse('2026-11-29T11:00:00Z'),
			title: 'A title',
			description: 'A description',
			imageAttachmentId: 'att-1',
		));

		$shape = $this->media->presentPost($this->post('p1'));

		self::assertSame([
			'url' => 'https://example.com/a',
			'title' => 'A title',
			'description' => 'A description',
			'image_url' => 'https://social.example/api/v1/media/att-1',
		], $shape['link_card']);
	}

	public function testPostsWithoutACardHaveNoLinkCardKey(): void
	{
		$shape = $this->media->presentPost($this->post('p1'));

		self::assertArrayNotHasKey('link_card', $shape);
	}

	public function testPresentPostsHydratesCardsInOneBatch(): void
	{
		$this->cards->put(new LinkCard('p1', 1, 'https://example.com/a', Time::parse('2026-11-29T11:00:00Z'), title: 'One'));
		$this->cards->put(new LinkCard('p2', 1, 'https://example.com/b', Time::parse('2026-11-29T11:00:00Z'), title: 'Two'));

		$shapes = $this->media->presentPosts([$this->post('p1'), $this->post('p2'), $this->post('p3')]);

		self::assertSame('One', $shapes[0]['link_card']['title']);
		self::assertSame('Two', $shapes[1]['link_card']['title']);
		self::assertArrayNotHasKey('link_card', $shapes[2]);
	}

	public function testPresentTimelineEntriesAddsCardsToLocalEntries(): void
	{
		$this->cards->put(new LinkCard('p1', 1, 'https://example.com/a', Time::parse('2026-11-29T11:00:00Z'), title: 'Feed card'));

		$entries = [
			TimelineEntry::fromPost($this->post('p1')),
			TimelineEntry::fromPost($this->post('p2')),
		];

		$shapes = $this->media->presentTimelineEntries($entries);

		self::assertSame('Feed card', $shapes[0]['link_card']['title']);
		self::assertSame('https://example.com/a', $shapes[0]['link_card']['url']);
		self::assertArrayNotHasKey('link_card', $shapes[1]);
	}

	private function post(string $id): Post
	{
		return new Post(
			id: $id,
			authorId: 'author-1',
			content: 'read https://example.com/a',
			visibility: Visibility::Public,
			publishedAt: Time::parse('2026-11-29T10:00:00Z'),
		);
	}

	private function image(string $id): Attachment
	{
		return new Attachment(
			id: $id,
			ownerId: 'author-1',
			storageKey: 'media/' . $id . '/original.png',
			thumbnailKey: 'media/' . $id . '/thumbnail.png',
			mimeType: 'image/png',
			width: 1,
			height: 1,
			byteSize: 8,
			altText: null,
			createdAt: Time::parse('2026-11-29T10:00:00Z'),
		);
	}
}
