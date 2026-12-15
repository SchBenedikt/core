<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use InvalidArgumentException;

/**
 * SQL implementation of the native PDS store.
 *
 * Every multi-row write runs in one database transaction so a crash cannot
 * leave a new record without its commit, or a commit without its blocks.
 */
final class PdoPdsRepository implements PdsRepository
{
	public function __construct(private readonly Connection $database)
	{
	}

	public function identityForUser(string $localUserId): ?PdsIdentity
	{
		return $this->identityWhere('local_user_id', $localUserId);
	}

	public function identityByDid(string $did): ?PdsIdentity
	{
		return $this->identityWhere('did', $did);
	}

	public function identityByHandle(string $handle): ?PdsIdentity
	{
		return $this->identityWhere('handle', $handle);
	}

	public function keys(string $did): array
	{
		$rows = $this->database->fetchAll(
			'SELECT * FROM ' . PdsSchema::KEY_TABLE . ' WHERE did = ? ORDER BY created_at ASC, id ASC',
			[$did],
		);

		return array_map(fn (array $row): PdsKey => $this->hydrateKey($row), $rows);
	}

	public function key(string $did, string $keyId): ?PdsKey
	{
		$row = $this->database->fetchOne(
			'SELECT * FROM ' . PdsSchema::KEY_TABLE . ' WHERE did = ? AND id = ?',
			[$did, $keyId],
		);

		return $row === null ? null : $this->hydrateKey($row);
	}

	public function createIdentity(
		PdsIdentity $identity,
		PdsKey $signingKey,
		PdsKey $rotationKey,
		?PdsPlcOperation $operation,
		PdsCommit $commit,
		array $blocks,
	): void {
		$this->database->transaction(function (Connection $database) use (
			$identity,
			$signingKey,
			$rotationKey,
			$operation,
			$commit,
			$blocks,
		): void {
			$this->insertIdentity($database, $identity);
			$this->insertKey($database, $signingKey);
			$this->insertKey($database, $rotationKey);
			$this->insertCommit($database, $commit);
			$this->insertBlocks($database, $identity->did, $blocks);
			if ($operation !== null) {
				$this->insertOperation($database, $operation);
			}
		});
	}

	public function putPlcOperation(PdsPlcOperation $operation): void
	{
		$this->database->transaction(
			fn (Connection $database) => $this->insertOperation($database, $operation),
		);
	}

	public function deleteIdentity(string $did, ?PdsEvent $deletionEvent = null): bool
	{
		return $this->database->transaction(function (Connection $database) use ($did, $deletionEvent): bool {
			$existing = $database->fetchValue(
				'SELECT did FROM ' . PdsSchema::IDENTITY_TABLE . ' WHERE did = ?',
				[$did],
			);
			if ($existing === null) {
				return false;
			}

			foreach ([
				PdsSchema::KEY_TABLE,
				PdsSchema::RECORD_TABLE,
				PdsSchema::COMMIT_TABLE,
				PdsSchema::BLOCK_TABLE,
				PdsSchema::BLOB_REF_TABLE,
				PdsSchema::BLOB_TABLE,
				PdsSchema::META_TABLE,
			] as $table) {
				$database->execute('DELETE FROM ' . $table . ' WHERE did = ?', [$did]);
			}
			$database->execute('DELETE FROM ' . PdsSchema::IDENTITY_TABLE . ' WHERE did = ?', [$did]);

			if ($deletionEvent !== null) {
				$this->insertEvent($database, $deletionEvent);
			}

			return true;
		});
	}

	public function rotateIdentity(
		PdsIdentity $identity,
		PdsKey $signingKey,
		PdsKey $rotationKey,
		array $retiredKeyIds,
		PdsPlcOperation $operation,
	): void {
		$this->database->transaction(function (Connection $database) use (
			$identity,
			$signingKey,
			$rotationKey,
			$retiredKeyIds,
			$operation,
		): void {
			$database->execute(
				'UPDATE ' . PdsSchema::IDENTITY_TABLE
				. ' SET signing_key_id = ?, rotation_key_id = ?, updated_at = ? WHERE did = ?',
				[$identity->signingKeyId, $identity->rotationKeyId, $identity->updatedAt, $identity->did],
			);
			$this->insertKey($database, $signingKey);
			$this->insertKey($database, $rotationKey);

			foreach ($retiredKeyIds as $keyId) {
				$database->execute(
					'UPDATE ' . PdsSchema::KEY_TABLE
					. ' SET active = 0, retired_at = ? WHERE did = ? AND id = ?',
					[$identity->updatedAt, $identity->did, $keyId],
				);
			}

			$this->insertOperation($database, $operation);
		});
	}

	public function records(string $did): array
	{
		$rows = $this->database->fetchAll(
			'SELECT * FROM ' . PdsSchema::RECORD_TABLE . ' WHERE did = ? ORDER BY collection ASC, rkey ASC',
			[$did],
		);

		$records = [];
		foreach ($rows as $row) {
			$record = $this->hydrateRecord($row);
			$records[$record->collection . '/' . $record->rkey] = $record;
		}

		return $records;
	}

	public function countRecords(string $did): int
	{
		$value = $this->database->fetchValue(
			'SELECT COUNT(*) FROM ' . PdsSchema::RECORD_TABLE . ' WHERE did = ?',
			[$did],
		);

		return (int) ($value ?? 0);
	}

	public function recordsPage(string $did, string $collection, int $limit, ?string $cursor, bool $reverse): array
	{
		$limit = max(1, $limit);
		$sql = 'SELECT * FROM ' . PdsSchema::RECORD_TABLE . ' WHERE did = ? AND collection = ?';
		$parameters = [$did, $collection];
		if ($cursor !== null && $cursor !== '') {
			$sql .= $reverse ? ' AND rkey < ?' : ' AND rkey > ?';
			$parameters[] = $cursor;
		}
		// The limit is a clamped int by construction (internal callers clamp
		// to 100); interpolate it like the other LIMITs in this repository
		// rather than binding, which several drivers reject for LIMIT.
		$sql .= ' ORDER BY rkey ' . ($reverse ? 'DESC' : 'ASC') . ' LIMIT ' . $limit;

		return array_map(
			fn (array $row): PdsRecord => $this->hydrateRecord($row),
			$this->database->fetchAll($sql, $parameters),
		);
	}

	public function collections(string $did): array
	{
		$rows = $this->database->fetchAll(
			'SELECT DISTINCT collection FROM ' . PdsSchema::RECORD_TABLE . ' WHERE did = ? ORDER BY collection ASC',
			[$did],
		);

		return array_map(static fn (array $row): string => (string) $row['collection'], $rows);
	}

	public function record(string $did, string $collection, string $rkey): ?PdsRecord
	{
		$row = $this->database->fetchOne(
			'SELECT * FROM ' . PdsSchema::RECORD_TABLE . ' WHERE did = ? AND collection = ? AND rkey = ?',
			[$did, $collection, $rkey],
		);

		return $row === null ? null : $this->hydrateRecord($row);
	}

	public function applyCommit(
		PdsIdentity $identity,
		PdsCommit $commit,
		array $blocks,
		array $puts,
		array $deletes,
		?PdsEvent $event = null,
		array $blobReferences = [],
	): ?PdsEvent {
		return $this->database->transaction(function (Connection $database) use (
			$identity,
			$commit,
			$blocks,
			$puts,
			$deletes,
			$event,
			$blobReferences,
		): ?PdsEvent {
			$database->execute(
				'UPDATE ' . PdsSchema::IDENTITY_TABLE
				. ' SET head_cid = ?, head_rev = ?, seq = ?, updated_at = ? WHERE did = ?',
				[
					$identity->head?->toString(),
					$identity->headRev,
					$identity->seq,
					$identity->updatedAt,
					$identity->did,
				],
			);

			$this->insertCommit($database, $commit);
			$this->insertBlocks($database, $identity->did, $blocks);

			foreach ($deletes as $delete) {
				$database->execute(
					'DELETE FROM ' . PdsSchema::RECORD_TABLE . ' WHERE did = ? AND collection = ? AND rkey = ?',
					[$identity->did, $delete[0], $delete[1]],
				);
				$database->execute(
					'DELETE FROM ' . PdsSchema::BLOB_REF_TABLE . ' WHERE did = ? AND collection = ? AND rkey = ?',
					[$identity->did, $delete[0], $delete[1]],
				);
			}

			foreach ($puts as $put) {
				$database->execute(
					'DELETE FROM ' . PdsSchema::RECORD_TABLE . ' WHERE did = ? AND collection = ? AND rkey = ?',
					[$put->did, $put->collection, $put->rkey],
				);
				$database->execute(
					'INSERT INTO ' . PdsSchema::RECORD_TABLE
					. ' (did, collection, rkey, cid, record_cbor, created_at, updated_at)'
					. ' VALUES (?, ?, ?, ?, ?, ?, ?)',
					[
						$put->did,
						$put->collection,
						$put->rkey,
						$put->cid->toString(),
						base64_encode($put->cbor),
						$put->createdAt,
						$put->updatedAt,
					],
				);
			}

			// Blob-reference index, in the same transaction: replace the
			// touched records' references wholesale (puts may not carry
			// a $blobReferences entry when the caller has none).
			foreach ($puts as $put) {
				$database->execute(
					'DELETE FROM ' . PdsSchema::BLOB_REF_TABLE . ' WHERE did = ? AND collection = ? AND rkey = ?',
					[$put->did, $put->collection, $put->rkey],
				);
			}
			foreach ($blobReferences as $reference) {
				foreach ($reference['cids'] as $cid) {
					$database->execute(
						'INSERT INTO ' . PdsSchema::BLOB_REF_TABLE
						. ' (did, cid, collection, rkey, record_uri, record_cid) VALUES (?, ?, ?, ?, ?, ?)',
						[
							$identity->did,
							$cid,
							$reference['collection'],
							$reference['rkey'],
							'at://' . $identity->did . '/' . $reference['collection'] . '/' . $reference['rkey'],
							$reference['recordCid'],
						],
					);
				}
			}

			return $event === null ? null : $this->insertEvent($database, $event);
		});
	}

	public function appendEvent(PdsEvent $event): PdsEvent
	{
		return $this->database->transaction(
			fn (Connection $database): PdsEvent => $this->insertEvent($database, $event),
		);
	}

	public function eventsAfter(int $cursor, int $limit): array
	{
		$rows = $this->database->fetchAll(
			'SELECT * FROM ' . PdsSchema::EVENT_TABLE . ' WHERE seq > ? ORDER BY seq ASC LIMIT ?',
			[$cursor, max(1, $limit)],
		);

		return array_map(fn (array $row): PdsEvent => $this->hydrateEvent($row), $rows);
	}

	public function latestSeq(): int
	{
		$value = $this->database->fetchValue(
			'SELECT COALESCE(MAX(seq), 0) FROM ' . PdsSchema::EVENT_TABLE,
		);

		return (int) ($value ?? 0);
	}

	public function identities(): array
	{
		$rows = $this->database->fetchAll(
			'SELECT * FROM ' . PdsSchema::IDENTITY_TABLE . ' ORDER BY created_at ASC, did ASC',
		);

		return array_map(fn (array $row): PdsIdentity => $this->hydrateIdentity($row), $rows);
	}

	public function identitiesPage(int $limit, ?string $cursor): array
	{
		$limit = max(1, $limit);
		$sql = 'SELECT * FROM ' . PdsSchema::IDENTITY_TABLE;
		$parameters = [];
		if ($cursor !== null && $cursor !== '') {
			$sql .= ' WHERE did > ?';
			$parameters[] = $cursor;
		}
		// Clamped int interpolated, mirroring recordsPage(): several
		// drivers reject bound LIMIT parameters.
		$sql .= ' ORDER BY did ASC LIMIT ' . $limit;

		return array_map(
			fn (array $row): PdsIdentity => $this->hydrateIdentity($row),
			$this->database->fetchAll($sql, $parameters),
		);
	}

	public function blobs(string $did): array
	{
		$rows = $this->database->fetchAll(
			'SELECT * FROM ' . PdsSchema::BLOB_TABLE . ' WHERE did = ? ORDER BY cid ASC',
			[$did],
		);

		$blobs = [];
		foreach ($rows as $row) {
			$blob = $this->hydrateBlob($row);
			$blobs[$blob->cid] = $blob;
		}

		return $blobs;
	}

	public function blobsPage(string $did, int $limit, ?string $cursor): array
	{
		$limit = max(1, $limit);
		$sql = 'SELECT * FROM ' . PdsSchema::BLOB_TABLE . ' WHERE did = ?';
		$parameters = [$did];
		if ($cursor !== null && $cursor !== '') {
			$sql .= ' AND cid > ?';
			$parameters[] = $cursor;
		}
		// Clamped int interpolated, mirroring recordsPage(): several
		// drivers reject bound LIMIT parameters.
		$sql .= ' ORDER BY cid ASC LIMIT ' . $limit;

		return array_map(
			fn (array $row): PdsBlob => $this->hydrateBlob($row),
			$this->database->fetchAll($sql, $parameters),
		);
	}

	public function blob(string $did, string $cid): ?PdsBlob
	{
		$row = $this->database->fetchOne(
			'SELECT * FROM ' . PdsSchema::BLOB_TABLE . ' WHERE did = ? AND cid = ?',
			[$did, $cid],
		);

		return $row === null ? null : $this->hydrateBlob($row);
	}

	public function blobReferencePage(string $did, int $limit, ?string $cursor): array
	{
		$limit = max(1, $limit);
		$sql = 'SELECT cid, MIN(record_uri) AS record_uri FROM ' . PdsSchema::BLOB_REF_TABLE . ' WHERE did = ?';
		$parameters = [$did];
		if ($cursor !== null && $cursor !== '') {
			$sql .= ' AND cid > ?';
			$parameters[] = $cursor;
		}
		// Grouped representative per CID; clamped int interpolated,
		// mirroring recordsPage(): several drivers reject bound LIMITs.
		$sql .= ' GROUP BY cid ORDER BY cid ASC LIMIT ' . $limit;

		return array_map(
			static fn (array $row): PdsBlobReference => new PdsBlobReference((string) $row['cid'], (string) $row['record_uri']),
			$this->database->fetchAll($sql, $parameters),
		);
	}

	public function blobReferenceIndexReady(string $did): bool
	{
		$value = $this->database->fetchValue(
			'SELECT meta_value FROM ' . PdsSchema::META_TABLE . ' WHERE did = ? AND meta_key = ?',
			[$did, 'blob_refs_ready'],
		);

		return $value === '1';
	}

	public function markBlobReferenceIndexReady(string $did): void
	{
		$table = PdsSchema::META_TABLE;
		$this->database->execute(
			"INSERT INTO {$table} (did, meta_key, meta_value) SELECT ?, 'blob_refs_ready', '1'"
			. " WHERE NOT EXISTS (SELECT 1 FROM {$table} WHERE did = ? AND meta_key = 'blob_refs_ready')",
			[$did, $did],
		);
	}

	public function putBlobReferencesIfCurrent(string $did, string $collection, string $rkey, string $recordCid, array $cids): void
	{
		$uri = 'at://' . $did . '/' . $collection . '/' . $rkey;
		foreach ($cids as $cid) {
			// NOT EXISTS keeps the backfill idempotent against references
			// live commits already indexed (and against itself on retry).
			$this->database->execute(
				'INSERT INTO ' . PdsSchema::BLOB_REF_TABLE
				. ' (did, cid, collection, rkey, record_uri, record_cid)'
				. ' SELECT ?, ?, ?, ?, ?, ?'
				. ' WHERE EXISTS (SELECT 1 FROM ' . PdsSchema::RECORD_TABLE . ' WHERE did = ? AND collection = ? AND rkey = ? AND cid = ?)'
				. ' AND NOT EXISTS (SELECT 1 FROM ' . PdsSchema::BLOB_REF_TABLE . ' WHERE did = ? AND cid = ? AND collection = ? AND rkey = ?)',
				[$did, $cid, $collection, $rkey, $uri, $recordCid, $did, $collection, $rkey, $recordCid, $did, $cid, $collection, $rkey],
			);
		}
	}

	public function putBlob(PdsBlob $blob): void
	{
		$this->database->execute(
			'INSERT INTO ' . PdsSchema::BLOB_TABLE
			. ' (did, cid, mime_type, size, created_at) VALUES (?, ?, ?, ?, ?)',
			[$blob->did, $blob->cid, $blob->mimeType, $blob->size, $blob->createdAt],
		);
	}

	public function countBlobs(string $did): int
	{
		$value = $this->database->fetchValue(
			'SELECT COUNT(*) FROM ' . PdsSchema::BLOB_TABLE . ' WHERE did = ?',
			[$did],
		);

		return (int) ($value ?? 0);
	}

	public function totalBlobBytes(string $did): int
	{
		$value = $this->database->fetchValue(
			'SELECT COALESCE(SUM(size), 0) FROM ' . PdsSchema::BLOB_TABLE . ' WHERE did = ?',
			[$did],
		);

		return (int) ($value ?? 0);
	}

	public function commits(string $did): array
	{
		$rows = $this->database->fetchAll(
			'SELECT * FROM ' . PdsSchema::COMMIT_TABLE . ' WHERE did = ? ORDER BY seq ASC',
			[$did],
		);

		return array_map(fn (array $row): PdsCommit => $this->hydrateCommit($row), $rows);
	}

	public function commitByCid(string $did, string $cid): ?PdsCommit
	{
		$row = $this->database->fetchOne(
			'SELECT * FROM ' . PdsSchema::COMMIT_TABLE . ' WHERE did = ? AND cid = ?',
			[$did, $cid],
		);

		return $row === null ? null : $this->hydrateCommit($row);
	}

	public function commitByRev(string $did, string $rev): ?PdsCommit
	{
		$row = $this->database->fetchOne(
			'SELECT * FROM ' . PdsSchema::COMMIT_TABLE . ' WHERE did = ? AND rev = ?',
			[$did, $rev],
		);

		return $row === null ? null : $this->hydrateCommit($row);
	}

	public function blocks(string $did): array
	{
		$rows = $this->database->fetchAll(
			'SELECT cid, block_cbor FROM ' . PdsSchema::BLOCK_TABLE . ' WHERE did = ?',
			[$did],
		);

		$blocks = [];
		foreach ($rows as $row) {
			$blocks[(string) $row['cid']] = base64_decode((string) $row['block_cbor'], true) ?: '';
		}

		return $blocks;
	}

	public function block(string $did, string $cid): ?string
	{
		$row = $this->database->fetchOne(
			'SELECT block_cbor FROM ' . PdsSchema::BLOCK_TABLE . ' WHERE did = ? AND cid = ?',
			[$did, $cid],
		);

		return $row === null ? null : (base64_decode((string) $row['block_cbor'], true) ?: '');
	}

	public function plcOperations(string $did): array
	{
		$rows = $this->database->fetchAll(
			'SELECT * FROM ' . PdsSchema::PLC_TABLE . ' WHERE did = ? ORDER BY seq ASC',
			[$did],
		);

		return array_map(fn (array $row): PdsPlcOperation => $this->hydratePlcOperation($row), $rows);
	}

	public function latestPlcOperation(string $did): ?PdsPlcOperation
	{
		$row = $this->database->fetchOne(
			'SELECT * FROM ' . PdsSchema::PLC_TABLE . ' WHERE did = ? ORDER BY seq DESC LIMIT 1',
			[$did],
		);

		return $row === null ? null : $this->hydratePlcOperation($row);
	}

	public function plcOperationByCid(string $did, string $cid): ?PdsPlcOperation
	{
		$row = $this->database->fetchOne(
			'SELECT * FROM ' . PdsSchema::PLC_TABLE . ' WHERE did = ? AND cid = ?',
			[$did, $cid],
		);

		return $row === null ? null : $this->hydratePlcOperation($row);
	}

	public function countPlcOperations(string $did): int
	{
		$value = $this->database->fetchValue(
			'SELECT COUNT(*) FROM ' . PdsSchema::PLC_TABLE . ' WHERE did = ?',
			[$did],
		);

		return (int) ($value ?? 0);
	}

	/** @param array<string, mixed> $row */
	private function hydratePlcOperation(array $row): PdsPlcOperation
	{
		return new PdsPlcOperation(
			(string) $row['did'],
			Cid::fromString((string) $row['cid']),
			(int) $row['seq'],
			base64_decode((string) $row['operation_cbor'], true) ?: '',
			(string) $row['created_at'],
		);
	}

	private function identityWhere(string $column, string $value): ?PdsIdentity
	{
		if (!in_array($column, ['local_user_id', 'did', 'handle'], true)) {
			throw new InvalidArgumentException('Unsupported PDS identity lookup column.');
		}

		$row = $this->database->fetchOne(
			'SELECT * FROM ' . PdsSchema::IDENTITY_TABLE . ' WHERE ' . $column . ' = ?',
			[$value],
		);

		return $row === null ? null : $this->hydrateIdentity($row);
	}

	private function insertIdentity(Connection $database, PdsIdentity $identity): void
	{
		$database->execute(
			'INSERT INTO ' . PdsSchema::IDENTITY_TABLE
			. ' (local_user_id, did, handle, signing_key_id, rotation_key_id, head_cid, head_rev, seq, created_at, updated_at)'
			. ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			[
				$identity->localUserId,
				$identity->did,
				$identity->handle,
				$identity->signingKeyId,
				$identity->rotationKeyId,
				$identity->head?->toString(),
				$identity->headRev,
				$identity->seq,
				$identity->createdAt,
				$identity->updatedAt,
			],
		);
	}

	private function insertKey(Connection $database, PdsKey $key): void
	{
		$database->execute(
			'INSERT INTO ' . PdsSchema::KEY_TABLE
			. ' (id, local_user_id, did, role, private_key_sealed, public_key, public_key_multibase, active, created_at, retired_at)'
			. ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			[
				$key->id,
				$key->localUserId,
				$key->did,
				$key->role,
				$key->sealedPrivateKey,
				$key->publicKeyPem,
				$key->publicKeyMultibase,
				$key->active,
				$key->createdAt,
				$key->retiredAt,
			],
		);
	}

	private function insertCommit(Connection $database, PdsCommit $commit): void
	{
		$database->execute(
			'INSERT INTO ' . PdsSchema::COMMIT_TABLE
			. ' (did, cid, seq, rev, data_cid, prev_cid, signing_key_id, commit_cbor, created_at)'
			. ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
			[
				$commit->did,
				$commit->cid->toString(),
				$commit->seq,
				$commit->rev,
				$commit->dataCid->toString(),
				$commit->previousCid?->toString(),
				$commit->signingKeyId,
				base64_encode($commit->bytes),
				$commit->createdAt,
			],
		);
	}

	/**
	 * @param array<string, string> $blocks
	 */
	private function insertBlocks(Connection $database, string $did, array $blocks): void
	{
		foreach ($blocks as $cid => $bytes) {
			$exists = $database->fetchValue(
				'SELECT 1 FROM ' . PdsSchema::BLOCK_TABLE . ' WHERE did = ? AND cid = ?',
				[$did, $cid],
			);
			if ($exists === null) {
				$database->execute(
					'INSERT INTO ' . PdsSchema::BLOCK_TABLE . ' (did, cid, block_cbor) VALUES (?, ?, ?)',
					[$did, $cid, base64_encode($bytes)],
				);
			}
		}
	}

	private function insertEvent(Connection $database, PdsEvent $event): PdsEvent
	{
		$seq = $this->nextSequence($database);
		$stored = $event->withSeq($seq);
		$database->execute(
			'INSERT INTO ' . PdsSchema::EVENT_TABLE
			. ' (seq, did, commit_cid, rev, since_rev, ops_json, blocks_car, blobs_json, created_at)'
			. ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
			[
				$stored->seq,
				$stored->did,
				$stored->commitCid,
				$stored->rev,
				$stored->sinceRev,
				json_encode($stored->ops, JSON_THROW_ON_ERROR),
				base64_encode($stored->blocks),
				json_encode($stored->blobs, JSON_THROW_ON_ERROR),
				$stored->createdAt,
			],
		);

		return $stored;
	}

	public function sequenceValue(string $name): int
	{
		$value = $this->database->fetchValue(
			'SELECT value FROM ' . PdsSchema::SEQUENCE_TABLE . ' WHERE name = ?',
			[$name],
		);

		return $value === null ? 0 : (int) $value;
	}

	public function raiseSequenceTo(string $name, int $value): void
	{
		$this->database->transaction(function (Connection $database) use ($name, $value): void {
			$current = $database->fetchValue(
				'SELECT value FROM ' . PdsSchema::SEQUENCE_TABLE . ' WHERE name = ?',
				[$name],
			);
			if ($current === null) {
				$database->execute(
					'INSERT INTO ' . PdsSchema::SEQUENCE_TABLE . ' (name, value) VALUES (?, ?)',
					[$name, $value],
				);
			} elseif ($value > (int) $current) {
				$database->execute(
					'UPDATE ' . PdsSchema::SEQUENCE_TABLE . ' SET value = ? WHERE name = ?',
					[$value, $name],
				);
			}
		});
	}

	private function nextSequence(Connection $database): int
	{
		$value = $database->fetchValue(
			'SELECT value FROM ' . PdsSchema::SEQUENCE_TABLE . ' WHERE name = ?',
			['firehose'],
		);
		if ($value === null) {
			$database->execute(
				'INSERT INTO ' . PdsSchema::SEQUENCE_TABLE . ' (name, value) VALUES (?, ?)',
				['firehose', 1],
			);

			return 1;
		}

		$database->execute(
			'UPDATE ' . PdsSchema::SEQUENCE_TABLE . ' SET value = value + 1 WHERE name = ?',
			['firehose'],
		);

		return (int) $database->fetchValue(
			'SELECT value FROM ' . PdsSchema::SEQUENCE_TABLE . ' WHERE name = ?',
			['firehose'],
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrateEvent(array $row): PdsEvent
	{
		$ops = json_decode((string) $row['ops_json'], true);
		$blobs = json_decode((string) $row['blobs_json'], true);

		return new PdsEvent(
			(int) $row['seq'],
			(string) $row['did'],
			(string) $row['commit_cid'],
			(string) $row['rev'],
			(string) $row['since_rev'],
			is_array($ops) ? $ops : [],
			base64_decode((string) $row['blocks_car'], true) ?: '',
			is_array($blobs) ? array_values(array_map('strval', $blobs)) : [],
			(string) $row['created_at'],
		);
	}

	private function insertOperation(Connection $database, PdsPlcOperation $operation): void
	{
		$database->execute(
			'INSERT INTO ' . PdsSchema::PLC_TABLE
			. ' (did, cid, seq, operation_cbor, created_at) VALUES (?, ?, ?, ?, ?)',
			[
				$operation->did,
				$operation->cid->toString(),
				$operation->seq,
				base64_encode($operation->bytes),
				$operation->createdAt,
			],
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrateIdentity(array $row): PdsIdentity
	{
		return new PdsIdentity(
			(string) $row['local_user_id'],
			(string) $row['did'],
			(string) $row['handle'],
			(string) $row['signing_key_id'],
			(string) $row['rotation_key_id'],
			$row['head_cid'] === null ? null : Cid::fromString((string) $row['head_cid']),
			$row['head_rev'] === null ? null : (string) $row['head_rev'],
			(int) $row['seq'],
			(string) $row['created_at'],
			(string) $row['updated_at'],
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrateKey(array $row): PdsKey
	{
		return new PdsKey(
			(string) $row['id'],
			(string) $row['local_user_id'],
			(string) $row['did'],
			(string) $row['role'],
			(string) $row['private_key_sealed'],
			(string) $row['public_key'],
			(string) $row['public_key_multibase'],
			(int) $row['active'] === 1,
			(string) $row['created_at'],
			$row['retired_at'] === null ? null : (string) $row['retired_at'],
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrateRecord(array $row): PdsRecord
	{
		return new PdsRecord(
			(string) $row['did'],
			(string) $row['collection'],
			(string) $row['rkey'],
			Cid::fromString((string) $row['cid']),
			base64_decode((string) $row['record_cbor'], true) ?: '',
			(string) $row['created_at'],
			(string) $row['updated_at'],
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrateBlob(array $row): PdsBlob
	{
		return new PdsBlob(
			(string) $row['did'],
			(string) $row['cid'],
			(string) $row['mime_type'],
			(int) $row['size'],
			(string) $row['created_at'],
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrateCommit(array $row): PdsCommit
	{
		return new PdsCommit(
			(string) $row['did'],
			Cid::fromString((string) $row['cid']),
			(int) $row['seq'],
			(string) $row['rev'],
			Cid::fromString((string) $row['data_cid']),
			$row['prev_cid'] === null ? null : Cid::fromString((string) $row['prev_cid']),
			(string) $row['signing_key_id'],
			base64_decode((string) $row['commit_cbor'], true) ?: '',
			(string) $row['created_at'],
		);
	}
}
