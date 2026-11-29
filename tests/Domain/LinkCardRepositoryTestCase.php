<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\LinkCard\LinkCard;
use AlohaSocial\Core\Domain\LinkCard\LinkCardRepository;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function sort;

/**
 * The link card contract shared by the in-memory and SQL adapters.
 */
abstract class LinkCardRepositoryTestCase extends TestCase
{
	abstract protected function repository(): LinkCardRepository;

	public function testCardsAreKeyedByPostRevisionAndUrl(): void
	{
		$repository = $this->repository();
		$repository->put($this->card('p1', 1, 'https://example.com/a'));
		$repository->put($this->card('p1', 1, 'https://example.com/b', title: 'Second'));
		$repository->put($this->card('p1', 2, 'https://example.com/a', title: 'Edited'));
		$repository->put($this->card('p2', 1, 'https://example.com/a'));

		$cards = $repository->forPosts(['p1', 'p2', 'missing']);

		self::assertCount(2, $cards);
		// The highest revision of a post is its live card.
		self::assertSame(2, $cards['p1']->revision);
		self::assertSame('Edited', $cards['p1']->title);
		self::assertSame(1, $cards['p2']->revision);
	}

	public function testPutIsIdempotentAndReplacesFields(): void
	{
		$repository = $this->repository();
		$repository->put($this->card('p1', 1, 'https://example.com/a', title: 'Old'));
		$repository->put($this->card('p1', 1, 'https://example.com/a', title: 'New', image: 'att-1'));

		$cards = $repository->forPosts(['p1']);

		self::assertCount(1, $cards);
		self::assertSame('New', $cards['p1']->title);
		self::assertSame('att-1', $cards['p1']->imageAttachmentId);
	}

	public function testRemoveForPostDropsEveryRevision(): void
	{
		$repository = $this->repository();
		$repository->put($this->card('p1', 1, 'https://example.com/a'));
		$repository->put($this->card('p1', 2, 'https://example.com/a'));
		$repository->put($this->card('p2', 1, 'https://example.com/a'));

		$repository->removeForPost('p1');

		self::assertSame([], $repository->forPosts(['p1']));
		self::assertCount(1, $repository->forPosts(['p2']));
	}

	public function testReferencedImageIdsReturnsOnlyLiveReferences(): void
	{
		$repository = $this->repository();
		$repository->put($this->card('p1', 1, 'https://example.com/a', image: 'att-1'));
		$repository->put($this->card('p2', 1, 'https://example.com/b', image: 'att-2'));
		$repository->put($this->card('p3', 1, 'https://example.com/c'));

		$referenced = $repository->referencedImageIds(['att-1', 'att-2', 'att-3', 'att-1']);
		sort($referenced);

		self::assertSame(['att-1', 'att-2'], $referenced);
		self::assertSame([], $repository->referencedImageIds([]));
		self::assertSame([], $repository->referencedImageIds(['att-9']));
	}

	private function card(
		string $postId,
		int $revision,
		string $url,
		?string $title = null,
		?string $image = null,
	): LinkCard {
		return new LinkCard(
			postId: $postId,
			revision: $revision,
			url: $url,
			fetchedAt: Time::parse('2026-11-29T12:00:00Z'),
			title: $title,
			imageAttachmentId: $image,
		);
	}
}
