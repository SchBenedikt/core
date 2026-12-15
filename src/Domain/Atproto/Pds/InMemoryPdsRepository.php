<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

/**
 * Ephemeral implementation used by inMemory() and focused service tests.
 */
final class InMemoryPdsRepository implements PdsRepository
{
	/** @var array<string, PdsIdentity> */
	private array $identities = [];

	/** @var array<string, PdsKey> */
	private array $keys = [];

	/** @var array<string, array<string, PdsRecord>> */
	private array $records = [];

	/** @var array<string, list<PdsCommit>> */
	private array $commits = [];

	/** @var array<string, array<string, string>> */
	private array $blocks = [];

	/** @var array<string, list<PdsPlcOperation>> */
	private array $operations = [];

	/** @var array<string, array<string, PdsBlob>> */
	private array $blobs = [];

	/** @var array<string, array<string, array<string, array{uri: string, recordCid: string}>>> did => cid => "collection/rkey" => reference */
	private array $blobRefs = [];

	/** @var array<string, int> named monotonic sequences (`firehose` backs event numbering, PDO parity) */
	private array $sequences = [];

	/** @var array<string, array<string, string>> */
	private array $meta = [];

	/** @var list<PdsEvent> */
	private array $events = [];

	public function identityForUser(string $localUserId): ?PdsIdentity
	{
		foreach ($this->identities as $identity) {
			if ($identity->localUserId === $localUserId) {
				return $identity;
			}
		}

		return null;
	}

	public function identityByDid(string $did): ?PdsIdentity
	{
		return $this->identities[$did] ?? null;
	}

	public function identityByHandle(string $handle): ?PdsIdentity
	{
		foreach ($this->identities as $identity) {
			if ($identity->handle === $handle) {
				return $identity;
			}
		}

		return null;
	}

	public function keys(string $did): array
	{
		$keys = [];
		foreach ($this->keys as $key) {
			if ($key->did === $did) {
				$keys[] = $key;
			}
		}

		return $keys;
	}

	public function key(string $did, string $keyId): ?PdsKey
	{
		$key = $this->keys[$keyId] ?? null;

		return $key !== null && $key->did === $did ? $key : null;
	}

	public function createIdentity(
		PdsIdentity $identity,
		PdsKey $signingKey,
		PdsKey $rotationKey,
		?PdsPlcOperation $operation,
		PdsCommit $commit,
		array $blocks,
	): void {
		$this->identities[$identity->did] = $identity;
		$this->keys[$signingKey->id] = $signingKey;
		$this->keys[$rotationKey->id] = $rotationKey;
		$this->records[$identity->did] = [];
		$this->commits[$identity->did] = [$commit];
		$this->blocks[$identity->did] = $blocks;
		// Preserve operations stored before the identity existed (the
		// account-move flow lands PLC operations first); PDO parity:
		// createIdentity never deletes from the operation table.
		$this->operations[$identity->did] ??= [];
		if ($operation !== null) {
			$this->operations[$identity->did][] = $operation;
		}
	}

	public function putPlcOperation(PdsPlcOperation $operation): void
	{
		$this->operations[$operation->did][] = $operation;
	}

	public function deleteIdentity(string $did, ?PdsEvent $deletionEvent = null): bool
	{
		if (!isset($this->identities[$did])) {
			return false;
		}

		unset(
			$this->identities[$did],
			$this->records[$did],
			$this->commits[$did],
			$this->blocks[$did],
			$this->blobRefs[$did],
			$this->blobs[$did],
			$this->meta[$did],
		);
		foreach ($this->keys as $keyId => $key) {
			if ($key->did === $did) {
				unset($this->keys[$keyId]);
			}
		}

		if ($deletionEvent !== null) {
			$this->appendEvent($deletionEvent);
		}

		return true;
	}

	public function rotateIdentity(
		PdsIdentity $identity,
		PdsKey $signingKey,
		PdsKey $rotationKey,
		array $retiredKeyIds,
		PdsPlcOperation $operation,
	): void {
		$this->identities[$identity->did] = $identity;
		$this->keys[$signingKey->id] = $signingKey;
		$this->keys[$rotationKey->id] = $rotationKey;

		foreach ($retiredKeyIds as $keyId) {
			$key = $this->keys[$keyId] ?? null;
			if ($key !== null) {
				$this->keys[$keyId] = new PdsKey(
					$key->id,
					$key->localUserId,
					$key->did,
					$key->role,
					$key->sealedPrivateKey,
					$key->publicKeyPem,
					$key->publicKeyMultibase,
					false,
					$key->createdAt,
					$identity->updatedAt,
				);
			}
		}

		$this->operations[$identity->did][] = $operation;
	}

	public function records(string $did): array
	{
		return $this->records[$did] ?? [];
	}

	public function countRecords(string $did): int
	{
		return count($this->records[$did] ?? []);
	}

	public function recordsPage(string $did, string $collection, int $limit, ?string $cursor, bool $reverse): array
	{
		$records = [];
		foreach ($this->records[$did] ?? [] as $record) {
			if ($record->collection !== $collection) {
				continue;
			}
			if ($cursor !== null && $cursor !== '') {
				$comparison = strcmp($record->rkey, $cursor);
				if ($reverse ? $comparison >= 0 : $comparison <= 0) {
					continue;
				}
			}
			$records[] = $record;
		}

		usort(
			$records,
			static fn (PdsRecord $left, PdsRecord $right): int => $reverse
				? strcmp($right->rkey, $left->rkey)
				: strcmp($left->rkey, $right->rkey),
		);

		return array_slice($records, 0, max(1, $limit));
	}

	public function collections(string $did): array
	{
		$collections = [];
		foreach ($this->records[$did] ?? [] as $record) {
			$collections[$record->collection] = true;
		}

		$names = array_keys($collections);
		sort($names);

		return $names;
	}

	public function record(string $did, string $collection, string $rkey): ?PdsRecord
	{
		return $this->records[$did][$collection . '/' . $rkey] ?? null;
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
		$this->identities[$identity->did] = $identity;
		$this->commits[$identity->did][] = $commit;
		foreach ($blocks as $cid => $bytes) {
			$this->blocks[$identity->did][$cid] = $bytes;
		}

		foreach ($deletes as $delete) {
			unset($this->records[$identity->did][$delete[0] . '/' . $delete[1]]);
			$this->removeBlobReferencesForRecord($identity->did, $delete[0], $delete[1]);
		}

		foreach ($puts as $put) {
			$this->records[$identity->did][$put->collection . '/' . $put->rkey] = $put;
			$this->removeBlobReferencesForRecord($identity->did, $put->collection, $put->rkey);
		}

		foreach ($blobReferences as $reference) {
			$uri = 'at://' . $identity->did . '/' . $reference['collection'] . '/' . $reference['rkey'];
			foreach ($reference['cids'] as $cid) {
				$this->blobRefs[$identity->did][$cid][$reference['collection'] . '/' . $reference['rkey']] = [
					'uri' => $uri,
					'recordCid' => $reference['recordCid'],
				];
			}
		}

		return $event === null ? null : $this->appendEvent($event);
	}

	public function blobReferencePage(string $did, int $limit, ?string $cursor): array
	{
		$byCid = [];
		foreach ($this->blobRefs[$did] ?? [] as $cid => $records) {
			if ($cursor !== null && $cursor !== '' && strcmp($cid, $cursor) <= 0) {
				continue;
			}
			$uris = array_map(static fn (array $reference): string => $reference['uri'], $records);
			sort($uris, SORT_STRING);
			$byCid[$cid] = $uris[0];
		}
		ksort($byCid, SORT_STRING);

		return array_map(
			static fn (string $cid, string $uri): PdsBlobReference => new PdsBlobReference($cid, $uri),
			array_keys(array_slice($byCid, 0, max(1, $limit), true)),
			array_slice($byCid, 0, max(1, $limit), true),
		);
	}

	public function blobReferenceIndexReady(string $did): bool
	{
		return ($this->meta[$did]['blob_refs_ready'] ?? null) === '1';
	}

	public function markBlobReferenceIndexReady(string $did): void
	{
		$this->meta[$did]['blob_refs_ready'] = '1';
	}

	public function putBlobReferencesIfCurrent(string $did, string $collection, string $rkey, string $recordCid, array $cids): void
	{
		$current = $this->records[$did][$collection . '/' . $rkey] ?? null;
		if ($current === null || $current->cid->toString() !== $recordCid) {
			return;
		}
		$uri = 'at://' . $did . '/' . $collection . '/' . $rkey;
		foreach ($cids as $cid) {
			$this->blobRefs[$did][$cid][$collection . '/' . $rkey] = [
				'uri' => $uri,
				'recordCid' => $recordCid,
			];
		}
	}

	private function removeBlobReferencesForRecord(string $did, string $collection, string $rkey): void
	{
		$key = $collection . '/' . $rkey;
		foreach ($this->blobRefs[$did] ?? [] as $cid => $records) {
			unset($this->blobRefs[$did][$cid][$key]);
			if ($this->blobRefs[$did][$cid] === []) {
				unset($this->blobRefs[$did][$cid]);
			}
		}
	}

	public function appendEvent(PdsEvent $event): PdsEvent
	{
		// Numbered from the named counter (PDO parity), not from the
		// last stored event: a cutover import may raise the counter
		// past the events it replayed.
		$next = ($this->sequences['firehose'] ?? 0) + 1;
		$this->sequences['firehose'] = $next;
		$stored = $event->withSeq($next);
		$this->events[] = $stored;

		return $stored;
	}

	public function eventsAfter(int $cursor, int $limit): array
	{
		$events = [];
		foreach ($this->events as $event) {
			if ($event->seq <= $cursor) {
				continue;
			}

			$events[] = $event;
			if (count($events) >= $limit) {
				break;
			}
		}

		return $events;
	}

	public function latestSeq(): int
	{
		return $this->events === [] ? 0 : $this->events[array_key_last($this->events)]->seq;
	}

	public function sequenceValue(string $name): int
	{
		return $this->sequences[$name] ?? 0;
	}

	public function raiseSequenceTo(string $name, int $value): void
	{
		if ($value > ($this->sequences[$name] ?? 0)) {
			$this->sequences[$name] = $value;
		}
	}

	public function identities(): array
	{
		return array_values($this->identities);
	}

	public function identitiesPage(int $limit, ?string $cursor): array
	{
		$identities = [];
		foreach ($this->identities as $identity) {
			if ($cursor !== null && $cursor !== '' && strcmp($identity->did, $cursor) <= 0) {
				continue;
			}
			$identities[] = $identity;
		}
		usort($identities, static fn (PdsIdentity $left, PdsIdentity $right): int => strcmp($left->did, $right->did));

		return array_slice($identities, 0, max(1, $limit));
	}

	public function blobs(string $did): array
	{
		return $this->blobs[$did] ?? [];
	}

	public function blobsPage(string $did, int $limit, ?string $cursor): array
	{
		$blobs = [];
		foreach ($this->blobs[$did] ?? [] as $blob) {
			if ($cursor !== null && $cursor !== '' && strcmp($blob->cid, $cursor) <= 0) {
				continue;
			}
			$blobs[] = $blob;
		}
		usort($blobs, static fn (PdsBlob $left, PdsBlob $right): int => strcmp($left->cid, $right->cid));

		return array_slice($blobs, 0, max(1, $limit));
	}

	public function countBlobs(string $did): int
	{
		return count($this->blobs[$did] ?? []);
	}

	public function blob(string $did, string $cid): ?PdsBlob
	{
		return $this->blobs[$did][$cid] ?? null;
	}

	public function putBlob(PdsBlob $blob): void
	{
		$this->blobs[$blob->did][$blob->cid] = $blob;
	}

	public function totalBlobBytes(string $did): int
	{
		$total = 0;
		foreach ($this->blobs[$did] ?? [] as $blob) {
			$total += $blob->size;
		}

		return $total;
	}

	public function commits(string $did): array
	{
		return $this->commits[$did] ?? [];
	}

	public function commitByCid(string $did, string $cid): ?PdsCommit
	{
		foreach ($this->commits[$did] ?? [] as $commit) {
			if ($commit->cid->toString() === $cid) {
				return $commit;
			}
		}

		return null;
	}

	public function commitByRev(string $did, string $rev): ?PdsCommit
	{
		foreach ($this->commits[$did] ?? [] as $commit) {
			if ($commit->rev === $rev) {
				return $commit;
			}
		}

		return null;
	}

	public function blocks(string $did): array
	{
		return $this->blocks[$did] ?? [];
	}

	public function block(string $did, string $cid): ?string
	{
		return $this->blocks[$did][$cid] ?? null;
	}

	public function plcOperations(string $did): array
	{
		return $this->operations[$did] ?? [];
	}

	public function latestPlcOperation(string $did): ?PdsPlcOperation
	{
		$operations = $this->operations[$did] ?? [];

		return $operations === [] ? null : $operations[array_key_last($operations)];
	}

	public function plcOperationByCid(string $did, string $cid): ?PdsPlcOperation
	{
		foreach ($this->operations[$did] ?? [] as $operation) {
			if ($operation->cid->toString() === $cid) {
				return $operation;
			}
		}

		return null;
	}

	public function countPlcOperations(string $did): int
	{
		return count($this->operations[$did] ?? []);
	}
}
