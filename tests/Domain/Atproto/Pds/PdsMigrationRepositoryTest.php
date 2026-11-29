<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain\Atproto\Pds;

use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsMigrationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigration;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationDirection;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationSchema;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationState;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsMigrationRepository;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The migration checkpoint store behaves identically in memory and SQL:
 * newest-first listing, active-DID lookup and full checkpoint round-trips.
 */
final class PdsMigrationRepositoryTest extends TestCase
{
	public function testSqlRepositoryRoundTripsTheCheckpoint(): void
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));
		PdsMigrationSchema::create($database);

		$this->assertRepositoryBehaviour(new PdoPdsMigrationRepository($database));
	}

	public function testSqlRepositoryCreatesItsSchemaIdempotently(): void
	{
		$database = new PdoConnection(new PDO('sqlite::memory:'));
		PdsMigrationSchema::create($database);
		PdsMigrationSchema::upgrade($database);
		PdsMigrationSchema::upgrade($database);

		$repository = new PdoPdsMigrationRepository($database);
		$migration = $this->migration('m-1', 'local-1', 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa');
		$repository->insert($migration);

		self::assertSame($migration->toArray(), $repository->find('m-1')?->toArray());
	}

	public function testInMemoryRepositoryMatches(): void
	{
		$this->assertRepositoryBehaviour(new InMemoryPdsMigrationRepository());
	}

	private function assertRepositoryBehaviour(PdsMigrationRepository $repository): void
	{
		$first = $this->migration('m-1', 'local-1', 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa');
		$second = $this->migration('m-2', 'local-1', 'did:plc:bbbbbbbbbbbbbbbbbbbbbbbb', PdsMigrationDirection::MoveOut);
		$foreign = $this->migration('m-3', 'local-2', 'did:plc:cccccccccccccccccccccccc');

		$repository->insert($first);
		$repository->insert($second);
		$repository->insert($foreign);

		self::assertSame($first->toArray(), $repository->find('m-1')?->toArray());
		self::assertNull($repository->find('missing'));

		$listed = $repository->listForUser('local-1');
		self::assertCount(2, $listed);
		// Newest first: m-2 was inserted after m-1.
		self::assertSame('m-2', $listed[0]->id);
		self::assertSame('m-1', $listed[1]->id);

		$active = $repository->findActiveForDid('did:plc:aaaaaaaaaaaaaaaaaaaaaaaa', PdsMigrationDirection::MoveIn);
		self::assertNotNull($active);
		self::assertSame('m-1', $active->id);

		// The checkpoint survives the round-trip byte for byte.
		$checkpoint = ['peer' => 'https://source.example', 'blob_cursor' => 'bafyblob', 'nested' => ['a' => 1]];
		$updated = $first->with(
			Time::parse('2026-11-29T13:00:00Z'),
			state: PdsMigrationState::InProgress,
			step: 'blobs',
			checkpoint: $checkpoint,
		);
		$repository->save($updated);

		$stored = $repository->find('m-1');
		self::assertNotNull($stored);
		self::assertSame($checkpoint, $stored->checkpoint);
		self::assertSame(PdsMigrationState::InProgress, $stored->state);
		self::assertSame('blobs', $stored->step);

		// Terminal rows drop out of the active lookup.
		$done = $stored->with(Time::parse('2026-11-29T14:00:00Z'), state: PdsMigrationState::Completed, step: 'done');
		$repository->save($done);
		self::assertNull($repository->findActiveForDid('did:plc:aaaaaaaaaaaaaaaaaaaaaaaa', PdsMigrationDirection::MoveIn));
	}

	private function migration(
		string $id,
		string $user,
		string $did,
		PdsMigrationDirection $direction = PdsMigrationDirection::MoveIn,
	): PdsMigration {
		$now = '2026-11-29T12:00:00Z';

		return new PdsMigration(
			id: $id,
			direction: $direction,
			localUserId: $user,
			did: $did,
			handle: 'alice.pds.example',
			peer: 'https://source.example',
			state: PdsMigrationState::AwaitingConfirmation,
			step: 'start',
			checkpoint: ['peer' => 'https://source.example'],
			confirmedAt: null,
			lastError: null,
			createdAt: $now,
			updatedAt: $now,
		);
	}
}
