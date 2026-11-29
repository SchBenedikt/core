<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Domain\Media\MediaProcessingState;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

abstract class AttachmentRepositoryTestCase extends TestCase
{
	abstract protected function repository(): AttachmentRepository;

	public function testInsertAndFindPreservesMetadata(): void
	{
		$repository = $this->repository();
		$attachment = $this->attachment('a1', 'alice');

		$repository->insert($attachment);
		$stored = $repository->find('a1');

		self::assertNotNull($stored);
		self::assertSame($attachment->toArray(), $stored->toArray());
		self::assertSame('media/a1/original.png', $stored->storageKey);
		self::assertSame('media/a1/thumbnail.png', $stored->thumbnailKey);
		self::assertSame('a description', $stored->altText);
	}

	public function testFindManyReturnsOnlyKnownRowsKeyedById(): void
	{
		$repository = $this->repository();
		$repository->insert($this->attachment('a1', 'alice'));
		$repository->insert($this->attachment('a2', 'bob'));

		self::assertSame(2, $repository->count());

		$found = $repository->findMany(['a2', 'missing', 'a1']);

		self::assertCount(2, $found);
		self::assertArrayHasKey('a1', $found);
		self::assertArrayHasKey('a2', $found);
		self::assertSame('bob', $found['a2']->ownerId);
		self::assertSame([], $repository->findMany([]));
	}

	public function testANullAltTextSurvivesTheRoundTrip(): void
	{
		$repository = $this->repository();
		$repository->insert($this->attachment('a1', 'alice', null));

		self::assertNull($repository->find('a1')?->altText);
	}

	public function testUpdateAltTextChangesOnlyTheDescription(): void
	{
		$repository = $this->repository();
		$repository->insert($this->attachment('a1', 'alice', 'old description'));

		$repository->updateAltText('a1', 'new description');

		$stored = $repository->find('a1');
		self::assertNotNull($stored);
		self::assertSame('new description', $stored->altText);
		self::assertSame('media/a1/original.png', $stored->storageKey);
		self::assertSame('media/a1/thumbnail.png', $stored->thumbnailKey);

		$repository->updateAltText('a1', null);
		self::assertNull($repository->find('a1')?->altText);

		// A caller that lost a race may still issue the update; an unknown id
		// must not create a row or throw.
		$repository->updateAltText('missing', 'ignored');
		self::assertNull($repository->find('missing'));
	}

	public function testSourceUrlsRoundTripAndAreUnique(): void
	{
		$repository = $this->repository();
		$repository->insert($this->attachment('a1', 'alice', 'alt', 'https://remote.example/media/a.png'));

		self::assertSame(
			'a1',
			$repository->findBySourceUrl('https://remote.example/media/a.png')?->id,
		);
		self::assertNull($repository->findBySourceUrl('https://remote.example/media/missing.png'));

		$this->expectException(DatabaseException::class);

		$repository->insert($this->attachment('a2', 'alice', null, 'https://remote.example/media/a.png'));
	}

	public function testDeleteRemovesTheRowAndIsIdempotent(): void
	{
		$repository = $this->repository();
		$repository->insert($this->attachment('a1', 'alice'));

		$repository->delete('a1');

		self::assertNull($repository->find('a1'));
		self::assertSame(0, $repository->count());
		$repository->delete('a1');
	}

	public function testUnattachedCleanupCandidatesAreOldestFirstAndConditional(): void
	{
		$repository = $this->repository();
		$repository->insert($this->attachmentAt('old', '2026-11-11T10:00:00Z'));
		$repository->insert($this->attachmentAt('new', '2026-11-11T10:10:00Z'));
		$repository->insert($this->attachmentAt('mid', '2026-11-11T10:05:00Z'));

		self::assertSame(2, $repository->countUnattachedBefore(Time::parse('2026-11-11T10:10:00Z')));
		self::assertSame(
			['old'],
			array_map(
				static fn (Attachment $attachment): string => $attachment->id,
				$repository->unattachedBefore(Time::parse('2026-11-11T10:10:00Z'), 1),
			),
		);

		self::assertTrue($repository->deleteIfUnattached('old'));
		self::assertFalse($repository->deleteIfUnattached('old'));
		self::assertSame(1, $repository->countUnattachedBefore(Time::parse('2026-11-11T10:10:00Z')));
		self::assertSame([], $repository->unattachedBefore(Time::parse('2026-11-11T10:00:00Z'), 10));
	}

	public function testProcessingColumnsRoundTrip(): void
	{
		$repository = $this->repository();
		$repository->insert($this->video('v1', 'alice'));

		$repository->updateProcessing('v1', MediaProcessingState::Processing, null, 2);
		$stored = $repository->find('v1');
		self::assertNotNull($stored);
		self::assertSame(MediaProcessingState::Processing, $stored->processingState);
		self::assertNull($stored->processingError);
		self::assertSame(2, $stored->processingAttempts);

		$repository->updateProcessing('v1', MediaProcessingState::Failed, 'media_processing_failed', 5);
		$stored = $repository->find('v1');
		self::assertNotNull($stored);
		self::assertSame(MediaProcessingState::Failed, $stored->processingState);
		self::assertSame('media_processing_failed', $stored->processingError);
		self::assertSame(5, $stored->processingAttempts);

		// An unknown id must not create a row or throw.
		$repository->updateProcessing('missing', MediaProcessingState::Ready, null, 0);
		self::assertNull($repository->find('missing'));
	}

	public function testThumbnailAndCaptionKeysRoundTrip(): void
	{
		$repository = $this->repository();
		$repository->insert($this->video('v1', 'alice'));

		$repository->updateThumbnailKey('v1', 'media/v1/poster.jpg');
		$repository->updateCaptions('v1', 'media/v1/captions.vtt', 'en');

		$stored = $repository->find('v1');
		self::assertNotNull($stored);
		self::assertSame('media/v1/poster.jpg', $stored->thumbnailKey);
		self::assertSame('media/v1/captions.vtt', $stored->captionsKey);
		self::assertSame('en', $stored->captionLanguage);

		$repository->updateCaptions('v1', null, null);
		$stored = $repository->find('v1');
		self::assertNotNull($stored);
		self::assertNull($stored->captionsKey);
		self::assertNull($stored->captionLanguage);
	}

	public function testVideoBytesForOwnerSumsOnlyThatOwnersVideos(): void
	{
		$repository = $this->repository();
		$repository->insert($this->video('v1', 'alice'));
		$repository->insert($this->video('v2', 'bob'));
		$repository->insert($this->attachment('a1', 'alice'));

		self::assertSame(
			$this->video('x', 'x')->byteSize,
			$repository->videoBytesForOwner('alice'),
		);
		self::assertSame(
			$this->video('x', 'x')->byteSize,
			$repository->videoBytesForOwner('bob'),
		);
		self::assertSame(0, $repository->videoBytesForOwner('carol'));
	}

	public function testADuplicateIdIsRefused(): void
	{
		$repository = $this->repository();
		$repository->insert($this->attachment('a1', 'alice'));

		$this->expectException(DatabaseException::class);

		$repository->insert($this->attachment('a1', 'bob'));
	}

	public function testUpdateReplacesEveryColumnAndRemoteSourcesRoundTrip(): void
	{
		$repository = $this->repository();
		$repository->insert($this->attachment('a1', 'alice', 'old', 'https://remote.example/media/a.png'));

		$stored = $repository->find('a1');
		self::assertNotNull($stored);
		$repository->update($stored->withSource(
			storageKey: 'media/a1/original.webp',
			thumbnailKey: 'media/a1/thumbnail.webp',
			mimeType: 'image/webp',
			width: 400,
			height: 300,
			byteSize: 4321,
			kind: MediaKind::Image,
			durationSeconds: 0,
			animated: false,
			processingState: MediaProcessingState::Ready,
		));

		$refreshed = $repository->find('a1');
		self::assertNotNull($refreshed);
		self::assertSame('image/webp', $refreshed->mimeType);
		self::assertSame(400, $refreshed->width);
		self::assertSame(300, $refreshed->height);
		self::assertSame(4321, $refreshed->byteSize);
		self::assertSame('media/a1/original.webp', $refreshed->storageKey);
		self::assertSame('media/a1/thumbnail.webp', $refreshed->thumbnailKey);
		self::assertSame('old', $refreshed->altText);
		self::assertSame(
			'a1',
			$repository->findBySourceUrl('https://remote.example/media/a.png')?->id,
		);

		// An unknown id is a no-op, like the other targeted updates.
		$repository->update($this->attachment('missing', 'bob'));
		self::assertNull($repository->find('missing'));

		self::assertNull($repository->remoteSourceFor('https://remote.example/media/a.png'));
		$repository->recordRemoteSource(
			'https://remote.example/media/a.png',
			'"v1"',
			'Mon, 01 Dec 2025 10:00:00 GMT',
			'fp-1',
		);

		$source = $repository->remoteSourceFor('https://remote.example/media/a.png');
		self::assertNotNull($source);
		self::assertSame('"v1"', $source->etag);
		self::assertSame('Mon, 01 Dec 2025 10:00:00 GMT', $source->lastModified);
		self::assertSame('fp-1', $source->fingerprint);

		// Recording again replaces the validators wholesale.
		$repository->recordRemoteSource('https://remote.example/media/a.png', '"v2"', null, 'fp-2');

		$source = $repository->remoteSourceFor('https://remote.example/media/a.png');
		self::assertNotNull($source);
		self::assertSame('"v2"', $source->etag);
		self::assertNull($source->lastModified);
		self::assertSame('fp-2', $source->fingerprint);
	}

	protected function video(string $id, string $ownerId): Attachment
	{
		return new Attachment(
			id: $id,
			ownerId: $ownerId,
			storageKey: 'media/' . $id . '/original.mp4',
			thumbnailKey: '',
			mimeType: 'video/mp4',
			width: 640,
			height: 360,
			byteSize: 4096,
			altText: null,
			createdAt: Time::parse('2026-11-11T10:00:00Z'),
			kind: MediaKind::Video,
			durationSeconds: 2,
		);
	}

	protected function attachmentAt(string $id, string $createdAt): Attachment
	{
		return new Attachment(
			id: $id,
			ownerId: 'alice',
			storageKey: 'media/' . $id . '/original.png',
			thumbnailKey: 'media/' . $id . '/thumbnail.png',
			mimeType: 'image/png',
			width: 800,
			height: 600,
			byteSize: 1234,
			altText: null,
			createdAt: Time::parse($createdAt),
		);
	}

	protected function attachment(
		string $id,
		string $ownerId,
		?string $altText = 'a description',
		?string $sourceUrl = null,
	): Attachment
	{
		return new Attachment(
			id: $id,
			ownerId: $ownerId,
			storageKey: 'media/' . $id . '/original.png',
			thumbnailKey: 'media/' . $id . '/thumbnail.png',
			mimeType: 'image/png',
			width: 800,
			height: 600,
			byteSize: 1234,
			altText: $altText,
			createdAt: Time::parse('2026-11-11T10:00:00Z'),
			sourceUrl: $sourceUrl,
		);
	}
}
