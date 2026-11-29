<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Tagging\PhotoTag;
use AlohaSocial\Core\Domain\Tagging\PhotoTagSchema;
use AlohaSocial\Core\Domain\Tagging\PdoPhotoTagRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The upgrade path creates the photo-tag table on an installation that has
 * none of it, and running it twice changes nothing.
 */
final class PhotoTagSchemaUpgradeTest extends TestCase
{
	public function testUpgradeCreatesThePhotoTagTableIdempotently(): void
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));

		PhotoTagSchema::upgrade($database);
		PhotoTagSchema::upgrade($database);

		$tables = array_column(
			$database->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"),
			'name',
		);
		self::assertContains(PhotoTagSchema::TABLE, $tables);

		$repository = new PdoPhotoTagRepository($database);
		$repository->replaceForPost('post-1', [new PhotoTag(
			postId: 'post-1',
			subject: 'alice',
			actorId: 'https://social.example/@alice',
			handle: 'alice',
			localId: 'alice',
			createdAt: Time::parse('2026-11-11T10:00:00Z'),
			taggedBy: 'author',
		)]);

		self::assertCount(1, $repository->tagsForPost('post-1'));
	}
}
