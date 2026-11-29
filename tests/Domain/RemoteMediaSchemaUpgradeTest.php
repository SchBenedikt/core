<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePostSchema;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\AttachmentSchema;
use AlohaSocial\Core\Domain\Media\PdoAttachmentRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\TestCase;

use function array_column;
use function in_array;

/**
 * The per-link alt text and remote-source validator columns are added to
 * installations created before they existed, and running the helpers twice
 * changes nothing.
 */
final class RemoteMediaSchemaUpgradeTest extends TestCase
{
	public function testTheAttachmentAltTextUpgradeIsIdempotent(): void
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));
		$database->execute(
			'CREATE TABLE ' . RemotePostSchema::ATTACHMENT_TABLE . ' ('
			. ' activity_id VARCHAR(512) NOT NULL,'
			. ' attachment_id VARCHAR(64) NOT NULL,'
			. ' position INTEGER NOT NULL,'
			. ' PRIMARY KEY (activity_id, attachment_id)'
			. ')',
		);

		RemotePostSchema::upgradeAttachmentAltText($database);
		RemotePostSchema::upgradeAttachmentAltText($database);

		$columns = array_column(
			$database->fetchAll('PRAGMA table_info(' . RemotePostSchema::ATTACHMENT_TABLE . ')'),
			'name',
		);
		self::assertContains('alt_text', $columns);

		$repository = new PdoRemotePostRepository($database);
		$repository->linkAttachments('activity-1', ['att-1', 'att-2'], [
			'att-1' => 'first wording',
			'att-2' => null,
		]);

		self::assertSame(
			['activity-1' => ['att-1' => 'first wording', 'att-2' => null]],
			$repository->attachmentAltTextsFor(['activity-1']),
		);
	}

	public function testTheRemoteSourceValidatorUpgradeIsIdempotent(): void
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));
		$database->execute(
			'CREATE TABLE ' . AttachmentSchema::TABLE . ' ('
			. ' id VARCHAR(64) NOT NULL PRIMARY KEY,'
			. ' owner_id VARCHAR(255) NOT NULL,'
			. ' storage_key VARCHAR(512) NOT NULL,'
			. ' thumbnail_key VARCHAR(512) NOT NULL,'
			. ' mime_type VARCHAR(64) NOT NULL,'
			. ' width INTEGER NOT NULL,'
			. ' height INTEGER NOT NULL,'
			. ' byte_size INTEGER NOT NULL,'
			. ' alt_text VARCHAR(1000) NULL,'
			. ' created_at VARCHAR(20) NOT NULL,'
			. ' source_url VARCHAR(512) NULL,'
			. " media_kind VARCHAR(16) NOT NULL DEFAULT 'image',"
			. ' duration_seconds INTEGER NOT NULL DEFAULT 0,'
			. ' animated SMALLINT NOT NULL DEFAULT 0,'
			. ' focus_x REAL NULL,'
			. ' focus_y REAL NULL,'
			. " processing_state VARCHAR(16) NOT NULL DEFAULT 'ready',"
			. ' processing_error VARCHAR(255) NULL,'
			. ' processing_attempts INTEGER NOT NULL DEFAULT 0,'
			. ' captions_key VARCHAR(512) NULL,'
			. ' caption_language VARCHAR(35) NULL'
			. ')',
		);

		AttachmentSchema::upgradeRemoteSourceValidators($database);
		AttachmentSchema::upgradeRemoteSourceValidators($database);

		$columns = array_column(
			$database->fetchAll('PRAGMA table_info(' . AttachmentSchema::TABLE . ')'),
			'name',
		);
		foreach (['source_etag', 'source_last_modified', 'source_fingerprint'] as $column) {
			self::assertTrue(in_array($column, $columns, true), $column . ' is missing.');
		}

		$repository = new PdoAttachmentRepository($database);
		$repository->insert(new Attachment(
			id: 'att-1',
			ownerId: 'alice',
			storageKey: 'media/att-1/original.png',
			thumbnailKey: 'media/att-1/thumbnail.png',
			mimeType: 'image/png',
			width: 10,
			height: 10,
			byteSize: 100,
			altText: null,
			createdAt: Time::parse('2026-11-11T10:00:00Z'),
			sourceUrl: 'https://remote.example/media/a.png',
		));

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
	}
}
