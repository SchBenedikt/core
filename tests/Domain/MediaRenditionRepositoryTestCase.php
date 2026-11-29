<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Media\MediaRendition;
use AlohaSocial\Core\Domain\Media\MediaRenditionRepository;
use AlohaSocial\Core\Support\Time;
use DateTimeInterface;
use PHPUnit\Framework\TestCase;

/**
 * The rendition contract shared by the in-memory and SQL adapters.
 */
abstract class MediaRenditionRepositoryTestCase extends TestCase
{
	abstract protected function repository(): MediaRenditionRepository;

	public function testRenditionsAreKeyedByAttachmentAndOrdinal(): void
	{
		$repository = $this->repository();
		$repository->insert($this->rendition('r1', 'a1', 0));
		$repository->insert($this->rendition('r2', 'a1', 1));
		$repository->insert($this->rendition('r3', 'a2', 0));

		$rows = $repository->forAttachment('a1');

		self::assertCount(2, $rows);
		self::assertSame('r1', $rows[0]->id);
		self::assertSame('r2', $rows[1]->id);
		self::assertSame(0, $rows[0]->ordinal);
		self::assertSame(1, $rows[1]->ordinal);

		self::assertSame('r3', $repository->find('a2', 0)?->id);
		self::assertNull($repository->find('a1', 7));
		self::assertSame([], $repository->forAttachment('missing'));
	}

	public function testDeleteForAttachmentRemovesOnlyThatLadder(): void
	{
		$repository = $this->repository();
		$repository->insert($this->rendition('r1', 'a1', 0));
		$repository->insert($this->rendition('r2', 'a1', 1));
		$repository->insert($this->rendition('r3', 'a2', 0));

		$removed = $repository->deleteForAttachment('a1');

		self::assertCount(2, $removed);
		self::assertSame([], $repository->forAttachment('a1'));
		self::assertCount(1, $repository->forAttachment('a2'));
		self::assertSame([], $repository->deleteForAttachment('a1'));
	}

	public function testThePlaylistAndMetadataRoundTrip(): void
	{
		$repository = $this->repository();
		$playlist = "#EXTM3U\n#EXT-X-TARGETDURATION:4\n#EXTINF:4.0,\n{media}\n#EXT-X-ENDLIST\n";
		$repository->insert(new MediaRendition(
			id: 'r1',
			attachmentId: 'a1',
			ordinal: 0,
			storageKey: 'media/a1/rendition-0.mp4',
			playlist: $playlist,
			mimeType: 'video/mp4',
			width: 640,
			height: 360,
			bandwidth: 800_000,
			byteSize: 2048,
			createdAt: Time::parse('2026-11-11T10:00:00Z'),
		));

		$stored = $repository->find('a1', 0);

		self::assertNotNull($stored);
		self::assertSame($playlist, $stored->playlist);
		self::assertSame('media/a1/rendition-0.mp4', $stored->storageKey);
		self::assertSame('video/mp4', $stored->mimeType);
		self::assertSame(640, $stored->width);
		self::assertSame(360, $stored->height);
		self::assertSame(800_000, $stored->bandwidth);
		self::assertSame(2048, $stored->byteSize);
		self::assertSame('2026-11-11T10:00:00+00:00', $stored->createdAt->format(DateTimeInterface::ATOM));
	}

	protected function rendition(string $id, string $attachmentId, int $ordinal): MediaRendition
	{
		return new MediaRendition(
			id: $id,
			attachmentId: $attachmentId,
			ordinal: $ordinal,
			storageKey: 'media/' . $attachmentId . '/rendition-' . $ordinal . '.mp4',
			playlist: "#EXTM3U\n#EXTINF:4.0,\n{media}\n#EXT-X-ENDLIST\n",
			mimeType: 'video/mp4',
			width: 640 >> $ordinal,
			height: 360 >> $ordinal,
			bandwidth: 800_000 >> $ordinal,
			byteSize: 2048,
			createdAt: Time::parse('2026-11-11T10:00:00Z'),
		);
	}
}
