<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

/**
 * Persistence boundary for the native PDS.
 *
 	 * Writes that change the commit head are atomic repository operations: a
 * commit, its new blocks, the affected records, the identity head and the
 * firehose event either all become visible together or none do.
 */
interface PdsRepository
{
	public function identityForUser(string $localUserId): ?PdsIdentity;

	public function identityByDid(string $did): ?PdsIdentity;

	public function identityByHandle(string $handle): ?PdsIdentity;

	/**
	 * @return list<PdsKey>
	 */
	public function keys(string $did): array;

	public function key(string $did, string $keyId): ?PdsKey;

	/**
	 * @param array<string, string> $blocks CID string to block bytes
	 *
	 * The PLC operation is null for an identity provisioned by an account
	 * move: its DID already exists in the directory, so the rotation-signed
	 * operation that re-points it arrives later through {@see putPlcOperation}.
	 */
	public function createIdentity(
		PdsIdentity $identity,
		PdsKey $signingKey,
		PdsKey $rotationKey,
		?PdsPlcOperation $operation,
		PdsCommit $commit,
		array $blocks,
	): void;

	/**
	 * Store an additional signed PLC operation for a hosted DID, in order.
	 */
	public function putPlcOperation(PdsPlcOperation $operation): void;

	/**
	 * Tear down a hosted identity and all of its repository state
	 * (keys, records, commits, blocks, blob references and blob
	 * metadata) in one transaction, optionally appending the
	 * account-deletion firehose event (renumbered by the repository)
	 * so subscribers observe the same lifecycle the source instance
	 * published. Event history and PLC operations are directory
	 * history and survive: a cutover is a move, not an erasure.
	 * Returns false (and appends nothing) when the DID is unknown.
	 */
	public function deleteIdentity(string $did, ?PdsEvent $deletionEvent = null): bool;

	/**
	 * @param list<string> $retiredKeyIds
	 */
	public function rotateIdentity(
		PdsIdentity $identity,
		PdsKey $signingKey,
		PdsKey $rotationKey,
		array $retiredKeyIds,
		PdsPlcOperation $operation,
	): void;

	/**
	 * @return array<string, PdsRecord> keyed by collection/rkey
	 */
	public function records(string $did): array;

	/**
	 * How many records the repository holds, without loading them: describe
	 * and empty-repository guards must stay O(1) in the repository size.
	 */
	public function countRecords(string $did): int;

	/**
	 * One page of a single collection in rkey order, without loading the
	 * rest of the repository. The cursor continues strictly after the last
	 * rkey of the previous page (`>` ascending, `<` descending); callers
	 * fetch limit+1 rows to learn whether another page exists.
	 *
	 * @return list<PdsRecord>
	 */
	public function recordsPage(string $did, string $collection, int $limit, ?string $cursor, bool $reverse): array;

	/**
	 * The repository's collection names, sorted ascending, without loading
	 * any record bodies.
	 *
	 * @return list<string>
	 */
	public function collections(string $did): array;

	public function record(string $did, string $collection, string $rkey): ?PdsRecord;

	/**
	 * @param array<string, string> $blocks CID string to block bytes
	 * @param list<PdsRecord> $puts
	 * @param list<array{0: string, 1: string}> $deletes collection and record key
	 * @param list<array{collection: string, rkey: string, recordCid: string, cids: list<string>}> $blobReferences
	 *        blob references of the puts, indexed atomically with the commit;
	 *        references of every touched key (puts and deletes) are replaced
	 */
	public function applyCommit(
		PdsIdentity $identity,
		PdsCommit $commit,
		array $blocks,
		array $puts,
		array $deletes,
		?PdsEvent $event = null,
		array $blobReferences = [],
	): ?PdsEvent;

	/**
	 * One page of indexed blob references grouped by CID, in CID order,
	 * each with its representative (smallest) record URI. The cursor
	 * continues strictly after the last CID of the previous page.
	 *
	 * @return list<PdsBlobReference>
	 */
	public function blobReferencePage(string $did, int $limit, ?string $cursor): array;

	/**
	 * Whether the blob-reference index for this repository has been
	 * backfilled from its records (see the service-side lazy backfill).
	 */
	public function blobReferenceIndexReady(string $did): bool;

	public function markBlobReferenceIndexReady(string $did): void;

	/**
	 * Index blob references for one record only if the stored record is
	 * still the scanned revision — the backfill guard that keeps a
	 * racing write/delete from resurrecting stale references.
	 *
	 * @param list<string> $cids
	 */
	public function putBlobReferencesIfCurrent(string $did, string $collection, string $rkey, string $recordCid, array $cids): void;

	public function appendEvent(PdsEvent $event): PdsEvent;

	/**
	 * @return list<PdsEvent>
	 */
	public function eventsAfter(int $cursor, int $limit): array;

	public function latestSeq(): int;

	/**
	 * Current value of a named monotonic repository sequence (the
	 * firehose counter backs event numbering); 0 when unset. The raw
	 * counter is exposed separately from {@see latestSeq()} because a
	 * cutover import must restore the exported counter even when the
	 * destination renumbered the replayed events.
	 */
	public function sequenceValue(string $name): int;

	/**
	 * Raise a named sequence to at least $value. Never lowers it: a
	 * destination that has already moved past the exported value
	 * keeps its own.
	 */
	public function raiseSequenceTo(string $name, int $value): void;

	/**
	 * Every identity in creation order. Reserved for tests and small
	 * admin inspections: paged callers use {@see identitiesPage()} so a
	 * list endpoint never materializes the whole identity table.
	 *
	 * @return list<PdsIdentity> ordered by creation time
	 */
	public function identities(): array;

	/**
	 * One page of identities in DID order, without loading the rest.
	 * The cursor continues strictly after the last DID of the previous
	 * page; callers fetch limit+1 rows to learn whether another page
	 * exists (same convention as {@see recordsPage()}).
	 *
	 * @return list<PdsIdentity>
	 */
	public function identitiesPage(int $limit, ?string $cursor): array;

	/**
	 * Every blob of the repository, keyed by CID. Reserved for tests and
	 * small admin inspections: paged callers use {@see blobsPage()} so a
	 * list endpoint never materializes the whole blob table.
	 *
	 * @return array<string, PdsBlob> keyed by CID
	 */
	public function blobs(string $did): array;

	/**
	 * One page of blob metadata in CID order, without loading the rest.
	 * The cursor continues strictly after the last CID of the previous
	 * page; callers fetch limit+1 rows to learn whether another page
	 * exists (same convention as {@see recordsPage()}).
	 *
	 * @return list<PdsBlob>
	 */
	public function blobsPage(string $did, int $limit, ?string $cursor): array;

	public function blob(string $did, string $cid): ?PdsBlob;

	public function putBlob(PdsBlob $blob): void;

	public function totalBlobBytes(string $did): int;

	/**
	 * How many blobs the repository holds, without loading their metadata.
	 */
	public function countBlobs(string $did): int;

	/**
	 * Every commit in sequence order. Reserved for tests and inspections:
	 * sync diffs walk the ancestor chain through {@see commitByCid()}
	 * instead of loading the whole commit history per request.
	 *
	 * @return list<PdsCommit>
	 */
	public function commits(string $did): array;

	public function commitByCid(string $did, string $cid): ?PdsCommit;

	public function commitByRev(string $did, string $rev): ?PdsCommit;

	/**
	 * Every block of the repository, keyed by CID. Reserved for tests and
	 * import verification: CAR export walks the tree reachable from the
	 * pinned head commit and fetches single blocks through
	 * {@see block()}, so exporting a large repository never holds every
	 * block in memory at once — and concurrent writes cannot leak
	 * blocks into a pinned snapshot.
	 *
	 * @return array<string, string> CID string to block bytes
	 */
	public function blocks(string $did): array;

	public function block(string $did, string $cid): ?string;

	/**
	 * Every PLC operation of the DID in sequence order. Reserved for
	 * tests and inspections: the rotation paths read {@see latestPlcOperation()},
	 * {@see plcOperationByCid()} and {@see countPlcOperations()} instead.
	 *
	 * @return list<PdsPlcOperation>
	 */
	public function plcOperations(string $did): array;

	public function latestPlcOperation(string $did): ?PdsPlcOperation;

	public function plcOperationByCid(string $did, string $cid): ?PdsPlcOperation;

	/**
	 * How many PLC operations the DID holds, without loading them.
	 */
	public function countPlcOperations(string $did): int;
}
