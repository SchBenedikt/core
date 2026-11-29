<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\AtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoInboundSchema;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

final class PdoAtprotoInboundRepositoryTest extends AtprotoInboundRepositoryTestCase
{
	protected function repository(): AtprotoInboundRepository
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));
		AtprotoInboundSchema::create($database);

		return new PdoAtprotoInboundRepository($database);
	}

	public function testUpgradeAddsLabelsJsonToAnExistingRecordTable(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$connection->execute('CREATE TABLE ' . AtprotoInboundSchema::RECORD_TABLE . ' ('
			. ' source VARCHAR(64) NOT NULL,'
			. ' uri VARCHAR(512) NOT NULL,'
			. ' did VARCHAR(512) NOT NULL,'
			. ' collection VARCHAR(128) NOT NULL,'
			. ' rkey VARCHAR(512) NOT NULL,'
			. ' cid VARCHAR(256) NULL,'
			. ' rev VARCHAR(64) NULL,'
			. ' sequence BIGINT NULL,'
			. ' record_json TEXT NOT NULL,'
			. ' deleted SMALLINT NOT NULL DEFAULT 0,'
			. ' published_at VARCHAR(20) NULL,'
			. ' received_at VARCHAR(20) NOT NULL,'
			. ' updated_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (source, uri))');
		$uri = 'at://did:plc:alice/app.bsky.feed.post/a';
		$connection->execute(
			'INSERT INTO ' . AtprotoInboundSchema::RECORD_TABLE
			. ' (source, uri, did, collection, rkey, cid, rev, sequence, record_json,'
			. ' deleted, published_at, received_at, updated_at)'
			. ' VALUES (:source, :uri, :did, :collection, :rkey, :cid, :rev, :sequence,'
			. ' :record, 0, :published, :received, :updated)',
			[
				'source' => 'relay',
				'uri' => $uri,
				'did' => 'did:plc:alice',
				'collection' => 'app.bsky.feed.post',
				'rkey' => 'a',
				'cid' => 'cid-a',
				'rev' => '3ka',
				'sequence' => 1,
				'record' => '{"text":"hello"}',
				'published' => '2026-11-15T10:00:00Z',
				'received' => '2026-11-15T10:00:00Z',
				'updated' => '2026-11-15T10:00:00Z',
			],
		);

		AtprotoInboundSchema::upgrade($connection);
		AtprotoInboundSchema::upgrade($connection);

		$columns = $connection->fetchAll('PRAGMA table_info(' . AtprotoInboundSchema::RECORD_TABLE . ')');
		self::assertSame(1, count(array_filter(
			$columns,
			static fn (array $column): bool => $column['name'] === 'labels_json',
		)));

		$record = (new PdoAtprotoInboundRepository($connection))->record('relay', $uri);
		self::assertNotNull($record);
		self::assertSame([], $record->labels);
	}
}
