<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\RemoteEmojiRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiTag;
use PHPUnit\Framework\TestCase;

use function sort;

/**
 * The remote emoji tag contract shared by the in-memory and SQL adapters.
 *
 * Tags are stored per activity, which is what isolates a shortcode collision
 * across origins: `:wave:` on one server's post and `:wave:` on another's are
 * different rows that can never resolve to each other's icon.
 */
abstract class RemoteEmojiRepositoryTestCase extends TestCase
{
	abstract protected function repository(): RemoteEmojiRepository;

	public function testReplaceForActivityStoresTagsInPositionOrder(): void
	{
		$repository = $this->repository();
		$repository->replaceForActivity('act-1', [
			$this->tag(':wave:', 'wave.remote.example', 'att-2', 1),
			$this->tag(':party:', 'party.remote.example', 'att-1', 0),
		]);

		$tags = $repository->forActivity('act-1');

		self::assertCount(2, $tags);
		self::assertSame(':party:', $tags[0]->name);
		self::assertSame(':wave:', $tags[1]->name);
		self::assertSame('att-1', $tags[0]->attachmentId);
	}

	public function testReplaceClearsPreviousTags(): void
	{
		$repository = $this->repository();
		$repository->replaceForActivity('act-1', [$this->tag(':wave:', 'wave.example', 'att-1')]);
		$repository->replaceForActivity('act-1', []);

		self::assertSame([], $repository->forActivity('act-1'));
	}

	public function testSameShortcodeOnDifferentActivitiesStaysIsolated(): void
	{
		$repository = $this->repository();
		$repository->replaceForActivity('act-a', [
			$this->tag(':wave:', 'one.example', 'att-a'),
		]);
		$repository->replaceForActivity('act-b', [
			$this->tag(':wave:', 'two.example', 'att-b'),
			$this->tag(':wave@two.example:', 'two.example', 'att-b2'),
		]);

		$tagsA = $repository->forActivity('act-a');
		$tagsB = $repository->forActivity('act-b');

		self::assertCount(1, $tagsA);
		self::assertSame('att-a', $tagsA[0]->attachmentId);
		self::assertSame('one.example', $tagsA[0]->host);
		self::assertCount(2, $tagsB);
		self::assertSame('att-b', $tagsB[0]->attachmentId);
	}

	public function testForActivitiesBatchesAndSkipsUnknownIds(): void
	{
		$repository = $this->repository();
		$repository->replaceForActivity('act-1', [$this->tag(':wave:', 'wave.example', 'att-1')]);
		$repository->replaceForActivity('act-2', [$this->tag(':party:', 'party.example', 'att-2')]);

		$tags = $repository->forActivities(['act-1', 'act-2', 'missing']);

		self::assertCount(2, $tags);
		self::assertArrayHasKey('act-1', $tags);
		self::assertArrayHasKey('act-2', $tags);
		self::assertArrayNotHasKey('missing', $tags);
		self::assertSame([], $repository->forActivities([]));
	}

	public function testReferencedAttachmentIdsReturnsOnlyLiveReferences(): void
	{
		$repository = $this->repository();
		$repository->replaceForActivity('act-1', [
			$this->tag(':wave:', 'wave.example', 'att-1'),
			$this->tag(':party:', 'party.example', null),
		]);
		$repository->replaceForActivity('act-2', [
			$this->tag(':dance:', 'dance.example', 'att-2'),
		]);

		$referenced = $repository->referencedAttachmentIds(['att-1', 'att-2', 'att-3', 'att-1']);
		sort($referenced);

		self::assertSame(['att-1', 'att-2'], $referenced);
		self::assertSame([], $repository->referencedAttachmentIds([]));
		self::assertSame([], $repository->referencedAttachmentIds(['att-9']));
	}

	private function tag(
		string $name,
		string $host,
		?string $attachmentId = null,
		int $position = 0,
	): RemoteEmojiTag {
		return new RemoteEmojiTag(
			name: $name,
			host: $host,
			iconUrl: 'https://' . $host . '/emoji/' . $name . '.png',
			attachmentId: $attachmentId,
			position: $position,
		);
	}
}
