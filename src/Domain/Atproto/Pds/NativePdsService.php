<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto\Pds;

use AlohaSocial\Core\Domain\Atproto\AtprotoIdentifiers;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Storage\BlobStore;
use AlohaSocial\Core\Protocol\Atproto\AtprotoPostRecord;
use AlohaSocial\Core\Protocol\Atproto\AtprotoReplyException;
use AlohaSocial\Core\Protocol\Atproto\AtprotoReplyValidator;
use AlohaSocial\Core\Protocol\Atproto\Repository\Bytes;
use AlohaSocial\Core\Protocol\Atproto\Repository\Car;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Protocol\Atproto\Repository\DagCbor;
use AlohaSocial\Core\Protocol\Atproto\Repository\Mst;
use AlohaSocial\Core\Protocol\Atproto\Repository\MstBuilder;
use AlohaSocial\Core\Protocol\Atproto\Repository\MstNode;
use AlohaSocial\Core\Protocol\Atproto\Repository\RepoCommit;
use AlohaSocial\Core\Protocol\Atproto\Tid;
use AlohaSocial\Core\Security\SecretBox;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A native AT Protocol repository service.
 *
 * It owns the pieces a PDS must own: account identity, a signed commit per
 * write, an MST root that changes with every write, record create/update/delete
 * (including atomic batches), blob metadata and bytes, DID documents backed by
 * rotation keys, and CAR export and sync metadata. The host still owns HTTP
 * authentication and account existence; this service only accepts a local
 * user id that the host has already authenticated.
 */
final class NativePdsService
{
	private const MAX_RECORDS = 10_000;

	private const MAX_WRITES = 200;

	private const MAX_BLOB_BYTES = 5_242_880;

	private const MAX_BLOB_QUOTA = 52_428_800;

	public function __construct(
		private readonly Config $config,
		private readonly PdsRepository $repository,
		private readonly SecretBox $secrets,
		private readonly Clock $clock,
		private readonly ?BlobStore $blobs = null,
		private readonly ?PdsDirectory $directory = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function createIdentity(string $localUserId, ?string $handle = null): array
	{
		$localUserId = trim($localUserId);
		if ($localUserId === '') {
			throw PdsError::invalid('An authenticated local user is required.');
		}

		$existing = $this->repository->identityForUser($localUserId);
		if ($existing !== null) {
			return $this->identityView($existing);
		}

		$handle = strtolower(trim((string) $handle));
		if ($handle === '') {
			$handle = PdsHandle::defaultFor($localUserId, PdsConfig::handleDomain($this->config));
		}

		try {
			PdsHandle::assertValid($handle);
		} catch (InvalidArgumentException $e) {
			throw PdsError::invalid($e->getMessage());
		}

		if ($this->repository->identityByHandle($handle) !== null) {
			throw PdsError::invalid('That handle is already in use.');
		}

		$now = $this->clock->now();
		$createdAt = Time::format($now);
		$did = PdsDid::generate($localUserId . '|' . $handle . '|' . bin2hex(random_bytes(16)));

		$signingMaterial = PdsKeyGenerator::generate();
		$rotationMaterial = PdsKeyGenerator::generate();
		$signing = $this->makeKey($localUserId, $did, PdsKey::ROLE_SIGNING, $signingMaterial, $createdAt);
		$rotation = $this->makeKey($localUserId, $did, PdsKey::ROLE_ROTATION, $rotationMaterial, $createdAt);

		$identity = new PdsIdentity(
			$localUserId,
			$did,
			$handle,
			$signing->id,
			$rotation->id,
			null,
			null,
			0,
			$createdAt,
			$createdAt,
		);

		$pdsUrl = $this->pdsUrl();
		$genesis = PdsPlc::operation($identity, $signing, $rotation, $pdsUrl, null, $rotationMaterial['private']);
		$operation = new PdsPlcOperation($did, $genesis['cid'], 1, $genesis['bytes'], $createdAt);

		$empty = (new MstBuilder())->build([]);
		$rev = $this->nextRev(null, $now);
		$commit = RepoCommit::sign($did, $rev, null, $empty['root'], $signingMaterial['private']);
		$blocks = $empty['blocks'];
		$blocks[$commit->cid()->toString()] = $commit->bytes();

		$storedCommit = new PdsCommit(
			$did,
			$commit->cid(),
			1,
			$rev,
			$empty['root'],
			null,
			$signing->id,
			$commit->bytes(),
			$createdAt,
		);
		$identity = $identity->withHead($commit->cid(), $rev, 1, $createdAt);

		$this->repository->createIdentity($identity, $signing, $rotation, $operation, $storedCommit, $blocks);
		// A brand-new repository has no records, so its blob-reference
		// index starts ready; live commits maintain it from here. (The
		// lazy backfill exists for repositories created before the index.)
		$this->repository->markBlobReferenceIndexReady($did);
		$this->publishOperation($operation);

		return $this->identityView($identity);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function resolveDid(string $did): array
	{
		$identity = $this->repository->identityByDid(trim($did));
		if ($identity === null) {
			throw PdsError::repoNotFound('The DID is not hosted by this PDS.');
		}

		return $this->didDocument($identity);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function resolveHandle(string $handle): array
	{
		$identity = $this->repository->identityByHandle(strtolower(trim($handle)));
		if ($identity === null) {
			throw PdsError::handleNotFound();
		}

		return ['did' => $identity->did];
	}

	/**
	 * @return array{did: string, handle: string, didDoc: array<string, mixed>}
	 */
	public function resolveIdentity(string $identifier): array
	{
		$identifier = trim($identifier);
		if ($identifier === '') {
			throw PdsError::invalid('identifier is required.');
		}
		if (str_starts_with($identifier, 'did:')) {
			$identity = $this->repository->identityByDid($identifier);
			if ($identity === null) {
				throw new PdsError(404, 'DidNotFound', 'The DID is not hosted by this PDS.');
			}
		} else {
			try {
				PdsHandle::assertValid($identifier);
			} catch (InvalidArgumentException $e) {
				throw PdsError::invalid('Not an atproto identifier.');
			}
			$identity = $this->repository->identityByHandle(strtolower($identifier));
			if ($identity === null) {
				throw new PdsError(404, 'HandleNotFound', 'The handle is not hosted by this PDS.');
			}
		}

		return ['did' => $identity->did, 'handle' => $identity->handle, 'didDoc' => $this->didDocument($identity)];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function rotateKeys(string $localUserId): array
	{
		$identity = $this->requireIdentityForUser($localUserId);
		$oldSigning = $this->key($identity, $identity->signingKeyId);
		$oldRotation = $this->key($identity, $identity->rotationKeyId);

		$now = $this->clock->now();
		$timestamp = Time::format($now);
		$signingMaterial = PdsKeyGenerator::generate();
		$rotationMaterial = PdsKeyGenerator::generate();
		$signing = $this->makeKey($identity->localUserId, $identity->did, PdsKey::ROLE_SIGNING, $signingMaterial, $timestamp);
		$rotation = $this->makeKey($identity->localUserId, $identity->did, PdsKey::ROLE_ROTATION, $rotationMaterial, $timestamp);

		$rotated = new PdsIdentity(
			$identity->localUserId,
			$identity->did,
			$identity->handle,
			$signing->id,
			$rotation->id,
			$identity->head,
			$identity->headRev,
			$identity->seq,
			$identity->createdAt,
			$timestamp,
		);

		$operations = $this->repository->plcOperations($identity->did);
		$previous = $operations === [] ? null : $operations[array_key_last($operations)]->cid;
		$rotationPrivate = $this->secrets->open($oldRotation->sealedPrivateKey);
		$generated = PdsPlc::operation(
			$rotated,
			$signing,
			$rotation,
			$this->pdsUrl(),
			$previous,
			$rotationPrivate,
		);
		$operation = new PdsPlcOperation(
			$identity->did,
			$generated['cid'],
			count($operations) + 1,
			$generated['bytes'],
			$timestamp,
		);

		$this->repository->rotateIdentity(
			$rotated,
			$signing,
			$rotation,
			[$oldSigning->id, $oldRotation->id],
			$operation,
		);
		$this->publishOperation($operation);

		return $this->identityView($rotated);
	}

	/**
	 * Re-submit the newest signed PLC operation after a directory outage.
	 *
	 * @return array<string, mixed>
	 */
	public function submitPlcOperation(string $localUserId): array
	{
		if ($this->directory === null) {
			throw PdsError::directoryNotConfigured();
		}

		$identity = $this->requireIdentityForUser($localUserId);
		$operations = $this->repository->plcOperations($identity->did);
		if ($operations === []) {
			throw PdsError::internal('The identity has no PLC operation.');
		}

		$operation = $operations[array_key_last($operations)];
		$this->publishOperation($operation);

		return [
			'did' => $identity->did,
			'cid' => $operation->cid->toString(),
			'seq' => $operation->seq,
		];
	}

	/**
	 * Provision a repository for a DID that already exists in the PLC
	 * directory — the first half of an account move-in.
	 *
	 * Unlike {@see createIdentity} this publishes no PLC operation: the DID
	 * is live elsewhere, and only the rotation-signed operation the account
	 * owner produces can re-point it. That operation arrives later through
	 * {@see stagePlcOperation} and is published by {@see submitPlcOperation}
	 * once the imported repository and its blobs are verified in place.
	 *
	 * The call is idempotent for resume: an existing identity for the same
	 * user and DID returns its view instead of failing.
	 *
	 * @return array<string, mixed>
	 */
	public function provisionMovedIdentity(string $localUserId, string $did, ?string $handle = null): array
	{
		$localUserId = trim($localUserId);
		if ($localUserId === '') {
			throw PdsError::invalid('An authenticated local user is required.');
		}

		$did = trim($did);
		try {
			PdsDid::assertValid($did);
		} catch (InvalidArgumentException $e) {
			throw PdsError::invalid($e->getMessage());
		}

		$existing = $this->repository->identityForUser($localUserId);
		if ($existing !== null) {
			if ($existing->did === $did) {
				return $this->identityView($existing);
			}

			throw PdsError::invalid('The account already hosts a different repository.');
		}

		if ($this->repository->identityByDid($did) !== null) {
			throw PdsError::invalid('That DID is already hosted by this PDS.');
		}

		$handle = strtolower(trim((string) $handle));
		if ($handle === '') {
			$handle = PdsHandle::defaultFor($localUserId, PdsConfig::handleDomain($this->config));
		}

		try {
			PdsHandle::assertValid($handle);
		} catch (InvalidArgumentException $e) {
			throw PdsError::invalid($e->getMessage());
		}

		if ($this->repository->identityByHandle($handle) !== null) {
			throw PdsError::invalid('That handle is already in use.');
		}

		$now = $this->clock->now();
		$createdAt = Time::format($now);

		$signingMaterial = PdsKeyGenerator::generate();
		$rotationMaterial = PdsKeyGenerator::generate();
		$signing = $this->makeKey($localUserId, $did, PdsKey::ROLE_SIGNING, $signingMaterial, $createdAt);
		$rotation = $this->makeKey($localUserId, $did, PdsKey::ROLE_ROTATION, $rotationMaterial, $createdAt);

		$identity = new PdsIdentity(
			$localUserId,
			$did,
			$handle,
			$signing->id,
			$rotation->id,
			null,
			null,
			0,
			$createdAt,
			$createdAt,
		);

		$empty = (new MstBuilder())->build([]);
		$rev = $this->nextRev(null, $now);
		$commit = RepoCommit::sign($did, $rev, null, $empty['root'], $signingMaterial['private']);
		$blocks = $empty['blocks'];
		$blocks[$commit->cid()->toString()] = $commit->bytes();

		$storedCommit = new PdsCommit(
			$did,
			$commit->cid(),
			1,
			$rev,
			$empty['root'],
			null,
			$signing->id,
			$commit->bytes(),
			$createdAt,
		);
		$identity = $identity->withHead($commit->cid(), $rev, 1, $createdAt);

		$this->repository->createIdentity($identity, $signing, $rotation, null, $storedCommit, $blocks);

		return $this->identityView($identity);
	}

	/**
	 * Stage the rotation-signed PLC operation that completes a move-in.
	 *
	 * The operation is checked against this identity before it is stored:
	 * it must be a `plc_operation`, name this PDS as the `atproto_pds`
	 * endpoint, carry this identity's signing key as `verificationMethods.
	 * atproto`, keep this identity's rotation key in `rotationKeys`, and keep
	 * the `at://` handle in `alsoKnownAs`. The signature itself and the `prev`
	 * link are enforced by the PLC directory on submission — a forged or
	 * stale operation is refused there, never here.
	 *
	 * @return array{cid: string, seq: int, duplicate: bool}
	 */
	public function stagePlcOperation(string $localUserId, string $operationBytes): array
	{
		$identity = $this->requireIdentityForUser($localUserId);
		if (trim($operationBytes) === '') {
			throw PdsError::invalid('A signed PLC operation is required.');
		}

		try {
			$value = DagCbor::decode($operationBytes);
		} catch (InvalidArgumentException $e) {
			throw PdsError::invalid('The PLC operation is not valid DAG-CBOR: ' . $e->getMessage());
		}

		if (!is_array($value) || array_is_list($value)) {
			throw PdsError::invalid('The PLC operation must be a DAG-CBOR map.');
		}
		if (($value['type'] ?? null) !== PdsPlc::TYPE) {
			throw PdsError::invalid('The PLC operation has an unexpected type.');
		}
		if (!(($value['sig'] ?? null) instanceof Bytes)) {
			throw PdsError::invalid('The PLC operation is missing its signature.');
		}

		$services = $value['services'] ?? null;
		$endpoint = is_array($services) ? ($services['atproto_pds']['endpoint'] ?? null) : null;
		if ($endpoint !== $this->pdsUrl()) {
			throw PdsError::forbidden('The PLC operation does not name this PDS as its endpoint.');
		}

		$signing = $this->key($identity, $identity->signingKeyId);
		$rotation = $this->key($identity, $identity->rotationKeyId);
		$verification = $value['verificationMethods'] ?? null;
		$atproto = is_array($verification) ? ($verification['atproto'] ?? null) : null;
		if ($atproto !== 'did:key:' . $signing->publicKeyMultibase) {
			throw PdsError::forbidden('The PLC operation does not carry this repository\'s signing key.');
		}

		$rotationKeys = $value['rotationKeys'] ?? null;
		if (!is_array($rotationKeys)
			|| !in_array('did:key:' . $rotation->publicKeyMultibase, $rotationKeys, true)
		) {
			throw PdsError::forbidden('The PLC operation does not keep this repository\'s rotation key.');
		}

		$alsoKnownAs = $value['alsoKnownAs'] ?? null;
		if (!is_array($alsoKnownAs) || !in_array('at://' . $identity->handle, $alsoKnownAs, true)) {
			throw PdsError::forbidden('The PLC operation does not keep this repository\'s handle.');
		}

		$cid = Cid::forData($operationBytes);
		foreach ($this->repository->plcOperations($identity->did) as $operation) {
			if ($operation->cid->equals($cid)) {
				return ['cid' => $cid->toString(), 'seq' => $operation->seq, 'duplicate' => true];
			}
		}

		$operation = new PdsPlcOperation(
			$identity->did,
			$cid,
			count($this->repository->plcOperations($identity->did)) + 1,
			$operationBytes,
			Time::format($this->clock->now()),
		);
		$this->repository->putPlcOperation($operation);

		return ['cid' => $cid->toString(), 'seq' => $operation->seq, 'duplicate' => false];
	}

	/**
	 * The export snapshot a move-out package is built from.
	 *
	 * Counts come from the repository itself so the manifest a migrating user
	 * sees matches what `getRepo`, `listRecords` and `listBlobs` will serve.
	 *
	 * @return array{did: string, handle: string, head: ?string, rev: ?string,
	 *     recordCount: int, blobCount: int, blobBytes: int}
	 */
	public function moveOutSnapshot(string $localUserId): array
	{
		$identity = $this->requireIdentityForUser($localUserId);

		return [
			'did' => $identity->did,
			'handle' => $identity->handle,
			'head' => $identity->head?->toString(),
			'rev' => $identity->headRev,
			'recordCount' => $this->repository->countRecords($identity->did),
			'blobCount' => $this->repository->countBlobs($identity->did),
			// SUM(size) in the repository: summing hydrated blobs here
			// loaded the whole blob table to answer one integer.
			'blobBytes' => $this->repository->totalBlobBytes($identity->did),
		];
	}

	private function publishOperation(PdsPlcOperation $operation): void
	{
		if ($this->directory === null) {
			return;
		}

		try {
			$this->directory->submit($operation);
		} catch (PdsError $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw PdsError::directoryFailure($e->getMessage());
		}
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function createRecord(string $localUserId, array $input): array
	{
		return $this->writeRecord($localUserId, $input, false);
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function putRecord(string $localUserId, array $input): array
	{
		return $this->writeRecord($localUserId, $input, true);
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function deleteRecord(string $localUserId, array $input): array
	{
		$identity = $this->requireIdentityForUser($localUserId);
		$this->assertRepo($identity, $input['repo'] ?? null);

		$collection = $this->validatedCollection($input['collection'] ?? null);
		$rkey = $this->validatedRkey($input['rkey'] ?? null, true);
		$existing = $this->repository->record($identity->did, $collection, $rkey);
		if ($existing === null) {
			throw PdsError::recordNotFound();
		}

		$now = $this->clock->now();

		$commit = $this->commit(
			$identity,
			[$collection . '/' . $rkey => null],
			[],
			[[$collection, $rkey]],
			$now,
			[['action' => 'delete', 'path' => $collection . '/' . $rkey]],
		);

		return ['commit' => $commit];
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function applyWrites(string $localUserId, array $input): array
	{
		$identity = $this->requireIdentityForUser($localUserId);
		$this->assertRepo($identity, $input['repo'] ?? null);

		$writes = $input['writes'] ?? null;
		if (!is_array($writes) || !array_is_list($writes) || $writes === []) {
			throw PdsError::invalid('writes must be a non-empty array.');
		}

		if (count($writes) > self::MAX_WRITES) {
			throw PdsError::invalid('writes may contain at most ' . self::MAX_WRITES . ' operations.');
		}

		$now = $this->clock->now();
		$timestamp = Time::format($now);
		$swapCommit = $input['swapCommit'] ?? null;
		if ($swapCommit !== null && (!is_string($swapCommit) || $identity->head->toString() !== $swapCommit)) {
			throw PdsError::invalidSwap();
		}
		// Batch overlay over the stored state: touched keys resolve from
		// here (null = deleted in this batch) so the loop never loads
		// the whole repository just to stage a handful of writes.
		$batch = [];
		$changes = [];
		$puts = [];
		$deletes = [];
		$ops = [];
		$results = [];
		$seen = [];
		$replyWrites = [];
		$created = 0;
		$deleted = 0;

		foreach ($writes as $write) {
			if (!is_array($write) || array_is_list($write)) {
				throw PdsError::invalid('Every write must be an object.');
			}

			$action = $write['action'] ?? null;
			if (!in_array($action, ['create', 'update', 'delete'], true)) {
				throw PdsError::invalid('write.action must be create, update or delete.');
			}

			$collection = $this->validatedCollection($write['collection'] ?? null);
			$rkey = $this->validatedRkey($write['rkey'] ?? null, $action !== 'create');
			if ($rkey === null) {
				$rkey = $this->newRkey(
					$identity->did,
					$collection,
					$now,
					fn (string $c, string $r): bool => isset($seen[$c . '/' . $r])
						|| $this->repository->record($identity->did, $c, $r) !== null,
				);
			}

			$key = $collection . '/' . $rkey;
			if (isset($seen[$key])) {
				throw PdsError::invalid('A batch may not touch the same record twice.');
			}
			$seen[$key] = true;

			$existing = $this->repository->record($identity->did, $collection, $rkey);
			if ($action === 'create' && $existing !== null) {
				throw PdsError::recordExists();
			}
			if ($action !== 'create' && $existing === null) {
				throw PdsError::recordNotFound();
			}
			$swapRecord = $write['swapRecord'] ?? null;
			if ($action !== 'create' && $swapRecord !== null
				&& (!is_string($swapRecord) || $existing->cid->toString() !== $swapRecord)
			) {
				throw PdsError::invalidSwap();
			}

			if ($action === 'delete') {
				$batch[$key] = null;
				$changes[$key] = null;
				++$deleted;
				$deletes[] = [$collection, $rkey];
				$ops[] = ['action' => 'delete', 'path' => $collection . '/' . $rkey];
				$results[] = ['uri' => 'at://' . $identity->did . '/' . $collection . '/' . $rkey];
				continue;
			}

			$record = $this->validatedRecord($write['value'] ?? null, $collection);
			if ($collection === AtprotoPostRecord::COLLECTION) {
				$replyWrites[$key] = $record;
			}
			$cbor = DagCbor::encode($record);
			$cid = Cid::forData($cbor);
			$stored = new PdsRecord(
				$identity->did,
				$collection,
				$rkey,
				$cid,
				$cbor,
				$existing?->createdAt ?? $timestamp,
				$timestamp,
			);
			$batch[$key] = $stored;
			$changes[$key] = $cid;
			if ($action === 'create') {
				++$created;
			}
			$puts[] = $stored;
			$ops[] = [
				'action' => $action,
				'path' => $collection . '/' . $rkey,
				'cid' => $cid->toString(),
			];
			$results[] = [
				'uri' => $stored->uri(),
				'cid' => $cid->toString(),
				'validationStatus' => 'valid',
			];
		}

		// Reply invariants are checked against the batch's final state, so a
		// reply may target a record created or retargeted earlier in the same
		// atomic write — and a cycle inside the batch is still refused.
		$findRecord = function (string $c, string $r) use ($identity, $batch): ?PdsRecord {
			$batchKey = $c . '/' . $r;
			if (array_key_exists($batchKey, $batch)) {
				return $batch[$batchKey];
			}

			return $this->repository->record($identity->did, $c, $r);
		};
		foreach ($replyWrites as $key => $value) {
			$separator = strpos($key, '/');
			$this->assertReplyInvariants(
				$identity->did,
				$findRecord,
				substr($key, 0, $separator),
				substr($key, $separator + 1),
				$value,
			);
		}

		if ($this->repository->countRecords($identity->did) + $created - $deleted > self::MAX_RECORDS) {
			throw PdsError::invalid('The repository has reached the local record limit.');
		}

		$commit = $this->commit($identity, $changes, $puts, $deletes, $now, $ops);

		return [
			'commit' => $commit,
			'results' => $results,
			'validationStatus' => 'valid',
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getRecord(string $repo, string $collection, string $rkey, ?string $cid = null): array
	{
		$identity = $this->identityForRepo($repo);
		$record = $this->repository->record($identity->did, $collection, $rkey);
		if ($record === null) {
			throw PdsError::recordNotFound();
		}

		if ($cid !== null && $cid !== '' && $cid !== $record->cid->toString()) {
			throw PdsError::recordNotFound('The record CID does not match the stored value.');
		}

		$value = DagCbor::decode($record->cbor);
		if (!is_array($value)) {
			throw PdsError::internal('The stored record is not a DAG-CBOR map.');
		}

		return [
			'uri' => $record->uri(),
			'cid' => $record->cid->toString(),
			'value' => $this->presentRecordBlobs($value),
		];
	}

	public function getSyncRecord(string $did, string $collection, string $rkey): string
	{
		$identity = $this->identityForRepo($did);
		$record = $this->repository->record($identity->did, $collection, $rkey);
		if ($record === null) {
			throw PdsError::recordNotFound();
		}
		if ($identity->head === null) {
			throw PdsError::repoNotFound('The repository has no commits.');
		}

		$headCid = $identity->head->toString();
		$commitBytes = $this->repository->block($identity->did, $headCid);
		if ($commitBytes === null) {
			throw PdsError::internal('The repository head block is missing.');
		}
		try {
			$commit = RepoCommit::decode($commitBytes);
		} catch (InvalidArgumentException $e) {
			throw PdsError::internal('The repository head commit is invalid.');
		}
		if ($commit->did !== $identity->did) {
			throw PdsError::internal('The repository head commit belongs to another DID.');
		}

		// The proof path visits only the nodes on the way to the record,
		// so blocks load through the repository one at a time instead of
		// materializing the whole block table for one proof.
		$mst = Mst::withBlockLoader(
			$commit->data,
			fn (string $cid): ?string => $this->repository->block($identity->did, $cid),
		);
		$path = $mst->proofPath($collection . '/' . $rkey);
		if ($path === [] || $mst->lookup($collection . '/' . $rkey)?->toString() !== $record->cid->toString()) {
			throw PdsError::internal('The repository record is missing from its MST proof path.');
		}
		$proof = [$headCid => $commitBytes] + $path;
		$proof[$record->cid->toString()] = $record->cbor;

		return $this->collectCar(Car::chunks($identity->head, $proof, false));
	}

	/** @return array{did: string, active: true, rev?: string} */
	public function getRepoStatus(string $did): array
	{
		$identity = $this->repository->identityByDid(trim($did));
		if ($identity === null) {
			throw new PdsError(404, 'RepoNotFound', 'Could not find repo.');
		}
		$status = ['did' => $identity->did, 'active' => true];
		if ($identity->headRev !== null) {
			$status['rev'] = $identity->headRev;
		}

		return $status;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function listRecords(
		string $repo,
		string $collection,
		int $limit = 50,
		?string $cursor = null,
		bool $reverse = false,
	): array {
		$identity = $this->identityForRepo($repo);
		$limit = max(1, min(100, $limit));
		// One bounded page fetched by the repository (limit+1 rows prove a
		// successor exists); the whole-repository scan this replaced loaded
		// every record of every collection to answer for one page.
		$fetched = $this->repository->recordsPage(
			$identity->did,
			$collection,
			$limit + 1,
			$cursor,
			$reverse,
		);
		$hasMore = count($fetched) > $limit;
		$page = array_slice($fetched, 0, $limit);
		$output = [];
		foreach ($page as $record) {
			$value = DagCbor::decode($record->cbor);
			if (!is_array($value)) {
				throw PdsError::internal('A stored record is not a DAG-CBOR map.');
			}

			$output[] = [
				'uri' => $record->uri(),
				'cid' => $record->cid->toString(),
				'value' => $this->presentRecordBlobs($value),
			];
		}

		$result = ['records' => $output];
		if ($hasMore) {
			// $hasMore means the fetched page overflowed the limit, so the
			// page itself is non-empty and its last rkey is the cursor.
			$result['cursor'] = $page[array_key_last($page)]->rkey;
		}

		return $result;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function describeRepo(string $repo): array
	{
		$identity = $this->identityForRepo($repo);
		$collections = $this->repository->collections($identity->did);

		return [
			'did' => $identity->did,
			'handle' => $identity->handle,
			'didDoc' => $this->didDocument($identity),
			'collections' => $collections,
			'handleIsCorrect' => true,
		];
	}

	public function getRepo(string $repo, ?string $since = null): string
	{
		return $this->collectCar($this->getRepoChunks($repo, $since));
	}

	/**
	 * The repository CAR as a lazy chunk stream (header first, then one
	 * chunk per block). The export is pinned to the head commit read
	 * here: a full export walks only the tree reachable from that
	 * commit's data root, a diff export emits only the CID list selected
	 * against it. Blocks are content-addressed and never deleted or
	 * rewritten, so concurrent writes after the pin can neither leak
	 * into the archive nor remove blocks it still needs — the stream
	 * is a consistent snapshot of the pinned head. Validation and the
	 * diff selection run eagerly, so callers streaming to an HTTP
	 * response still fail with a proper error status before the first
	 * byte; a failure mid-iteration can only be repository corruption.
	 * Duplicate tracking is off because both sources (tree walk,
	 * diff CID list) are unique by construction.
	 *
	 * @return iterable<string>
	 */
	public function getRepoChunks(string $repo, ?string $since = null): iterable
	{
		$identity = $this->identityForRepo($repo);
		if ($identity->head === null) {
			throw PdsError::repoNotFound('The repository has no commits.');
		}
		$headCommit = $this->repository->commitByCid($identity->did, $identity->head->toString());
		if ($headCommit === null || $this->repository->block($identity->did, $identity->head->toString()) === null) {
			throw PdsError::internal('The repository head block is missing.');
		}

		$diffCids = null;
		if ($since !== null && $since !== '') {
			$diffCids = $this->repoSince($identity, $headCommit, $since);
		}

		return Car::chunks($headCommit->cid, $this->exportBlocks($identity->did, $headCommit, $diffCids), false);
	}

	/**
	 * The repository CAR written to a bounded temporary stream
	 * (php://temp spills to disk past its memory threshold), rewound
	 * and ready to read. When $maxBytes is set the write refuses to
	 * cross it (InvalidArgumentException) — an oversized export then
	 * fails after at most limit+chunk bytes instead of materializing
	 * the whole archive first. The caller owns the stream.
	 *
	 * @return resource
	 */
	public function getRepoTempStream(string $repo, ?string $since = null, ?int $maxBytes = null): mixed
	{
		$stream = fopen('php://temp/maxmemory:2097152', 'r+b');
		if ($stream === false) {
			throw PdsError::internal('A temporary export stream could not be opened.');
		}

		$written = 0;
		try {
			foreach ($this->getRepoChunks($repo, $since) as $chunk) {
				$written += strlen($chunk);
				if ($maxBytes !== null && $written > $maxBytes) {
					throw new InvalidArgumentException('The repository export exceeds the size limit.');
				}
				if (fwrite($stream, $chunk) === false) {
					throw PdsError::internal('The repository export could not be written to the temporary stream.');
				}
			}
		} catch (\Throwable $e) {
			fclose($stream);

			throw $e;
		}
		rewind($stream);

		return $stream;
	}

	/**
	 * Blocks to emit for a CAR export pinned at $headCommit, fetched one
	 * at a time: a diff export emits exactly the CIDs repoSince selected;
	 * a full export emits the head commit block plus every block
	 * reachable from its MST root — nothing newer (concurrent commits),
	 * nothing orphaned or deleted. Peak memory while consuming is the
	 * walk's seen-CID set plus the current chunk.
	 *
	 * @param list<string>|null $onlyCids
	 *
	 * @return iterable<string, string>
	 */
	private function exportBlocks(string $did, PdsCommit $headCommit, ?array $onlyCids): iterable
	{
		if ($onlyCids !== null) {
			foreach ($onlyCids as $cid) {
				yield $cid => $this->repository->block($did, $cid)
					?? throw PdsError::internal('A repository block is missing.');
			}

			return;
		}

		yield $headCommit->cid->toString() => $headCommit->bytes;
		$load = fn (string $cid): ?string => $this->repository->block($did, $cid);
		foreach ($this->walkTree($headCommit->dataCid, $load, true) as $entry) {
			yield $entry['cid'] => $entry['bytes'];
		}
	}

	/**
	 * Depth-first walk of the MST under $dataRoot, yielding each
	 * reachable block once: tree nodes always (their bytes are needed
	 * to descend), record blocks only when $loadRecords is set — the
	 * CID-stream mode used for diff selection never fetches record
	 * bytes. A repeated CID (a cycle in a corrupt tree, or the same
	 * record block stored under two keys) is yielded once.
	 *
	 * @param callable(string): ?string $load
	 *
	 * @return iterable<array{cid: string, bytes: ?string, node: bool}>
	 */
	private function walkTree(Cid $dataRoot, callable $load, bool $loadRecords): iterable
	{
		$seen = [];
		$stack = [$dataRoot];
		while ($stack !== []) {
			$cid = array_pop($stack);
			$key = $cid->toString();
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;

			$bytes = $load($key) ?? throw PdsError::internal('A repository block is missing.');
			$node = MstNode::decode($cid, $bytes);
			yield ['cid' => $key, 'bytes' => $bytes, 'node' => true];

			if ($node->left !== null) {
				$stack[] = $node->left;
			}
			foreach ($node->entries as $entry) {
				$valueKey = $entry->value->toString();
				if (!isset($seen[$valueKey])) {
					$seen[$valueKey] = true;
					yield [
						'cid' => $valueKey,
						'bytes' => $loadRecords
							? ($load($valueKey) ?? throw PdsError::internal('A record block is missing.'))
							: null,
						'node' => false,
					];
				}
				if ($entry->right !== null) {
					$stack[] = $entry->right;
				}
			}
		}
	}

	/**
	 * Collect streamed CAR chunks into the one string the string-returning
	 * callers need. Peak memory is the archive plus the current chunk:
	 * no intermediate chunk list and no second full copy via implode.
	 *
	 * @param iterable<string> $chunks
	 */
	private function collectCar(iterable $chunks): string
	{
		$car = '';
		foreach ($chunks as $chunk) {
			$car .= $chunk;
		}

		return $car;
	}

	/**
	 * CIDs reachable from the pinned head commit but not from an earlier
	 * commit, or null when the export must fall back to a complete CAR.
	 *
	 * An unknown or non-ancestor rev falls back to a complete export instead of
	 * producing a CAR a client cannot apply. The pinned commit is always the
	 * root, even when it was requested through `since`. Only CID strings are
	 * collected here: the ancestor walk loads one commit at a time and the
	 * tree walks load MST nodes only (never record bytes), so a sync request
	 * costs one lazy chain walk instead of the whole block table plus commit
	 * history. Memory is the old tree's CID set plus the diff list — the
	 * current tree is streamed past the set, not materialized as a second
	 * map. Block bytes for the diff are fetched later by exportBlocks.
	 * Selection is budgeted (see syncDiffBudgets): exceeding the ancestor,
	 * CID-set, block-load or deadline budget returns null here too, so a
	 * sync request against a long history degrades to a full export
	 * instead of running unbounded.
	 *
	 * @return list<string>|null
	 */
	private function repoSince(PdsIdentity $identity, PdsCommit $current, string $since): ?array
	{
		$budgets = $this->syncDiffBudgets();
		$startedAt = $this->clock->now();
		$deadline = $startedAt->modify('+' . $budgets['deadlineMs'] . ' milliseconds');
		$expired = fn (): bool => $budgets['deadlineMs'] <= 0 || $this->clock->now() > $deadline;
		if ($expired()) {
			return null;
		}

		$old = $this->repository->commitByRev($identity->did, $since);
		if ($old === null) {
			return null;
		}

		if (!$this->isAncestor($identity->did, $old, $current, $budgets['ancestorSteps'], $expired)) {
			return null;
		}

		$load = fn (string $cid): ?string => $this->repository->block($identity->did, $cid);
		// In CID-only mode each load is exactly one yielded tree node, so
		// the load budget counts node entries as they stream past.
		$loads = 0;
		$oldBlocks = [];
		foreach ($this->walkTree($old->dataCid, $load, false) as $entry) {
			$loads += $entry['node'] ? 1 : 0;
			$oldBlocks[$entry['cid']] = true;
			if (count($oldBlocks) > $budgets['oldCids']
				|| $loads > $budgets['blockLoads']
				|| $budgets['deadlineMs'] <= 0
				|| $this->clock->now() > $deadline
			) {
				return null;
			}
		}
		$diff = [];
		foreach ($this->walkTree($current->dataCid, $load, false) as $entry) {
			$loads += $entry['node'] ? 1 : 0;
			if (!isset($oldBlocks[$entry['cid']])) {
				$diff[] = $entry['cid'];
			}
			if ($loads > $budgets['blockLoads']
				|| $budgets['deadlineMs'] <= 0
				|| $this->clock->now() > $deadline
			) {
				return null;
			}
		}
		$diff[] = $current->cid->toString();

		return $diff;
	}

	/**
	 * Budgets for diff selection (config keys under `atproto.sync.diff_*`
	 * in the `social` app). A diff is an optimization over the full
	 * export, never a correctness requirement, so exceeding any budget
	 * degrades to the full CAR instead of running unbounded against a
	 * long-history repository during a sync request — the fallback is
	 * the same null path an unknown or non-ancestor rev already takes.
	 *
	 * - `ancestor_steps`: commit-chain steps the ancestor walk may take
	 *   (one indexed commit lookup per step).
	 * - `old_cids`: reachable CIDs retained from the `since` tree.
	 * - `block_loads`: block loads across both tree walks.
	 * - `deadline_ms`: wall-clock budget for the whole selection;
	 *   0 falls back immediately.
	 *
	 * @return array{ancestorSteps: int, oldCids: int, blockLoads: int, deadlineMs: int}
	 */
	private function syncDiffBudgets(): array
	{
		return [
			'ancestorSteps' => max(0, $this->config->getInt('social', 'atproto.sync.diff_ancestor_steps', 8192)),
			'oldCids' => max(0, $this->config->getInt('social', 'atproto.sync.diff_old_cids', 250_000)),
			'blockLoads' => max(0, $this->config->getInt('social', 'atproto.sync.diff_block_loads', 100_000)),
			'deadlineMs' => max(0, $this->config->getInt('social', 'atproto.sync.diff_deadline_ms', 5000)),
		];
	}

	/**
	 * @param callable(): bool $expired deadline check for the selection in progress
	 */
	private function isAncestor(string $did, PdsCommit $old, PdsCommit $current, int $maxSteps, callable $expired): bool
	{
		$cursor = $current;
		$seen = [];
		$steps = 0;
		while (true) {
			if ($cursor->cid->equals($old->cid)) {
				return true;
			}

			$key = $cursor->cid->toString();
			if (isset($seen[$key]) || $cursor->previousCid === null) {
				return false;
			}
			$seen[$key] = true;
			if (++$steps > $maxSteps || $expired()) {
				return false;
			}
			$next = $this->repository->commitByCid($did, $cursor->previousCid->toString());
			if ($next === null) {
				return false;
			}
			$cursor = $next;
		}
	}

	/**
	 * @param list<string> $cids
	 */
	public function getBlocks(string $repo, array $cids): string
	{
		$identity = $this->identityForRepo($repo);
		if ($cids === []) {
			throw PdsError::invalid('cids is required.');
		}

		$root = $identity->head;
		$headBytes = $root === null ? null : $this->repository->block($identity->did, $root->toString());
		if ($root === null || $headBytes === null) {
			throw PdsError::repoNotFound('The repository has no commit.');
		}

		// Only the requested blocks load (plus the head the CAR roots
		// at): fetching the whole block table to pick a handful out
		// made the cost proportional to the repository, not the request.
		$selected = function () use ($identity, $root, $headBytes, $cids): iterable {
			yield $root->toString() => $headBytes;
			$seen = [$root->toString() => true];
			try {
				foreach ($cids as $value) {
					$cid = Cid::fromString(trim($value));
					$key = $cid->toString();
					if (isset($seen[$key])) {
						continue;
					}
					$seen[$key] = true;
					$bytes = $this->repository->block($identity->did, $key);
					if ($bytes === null) {
						throw PdsError::invalid('A requested block is not in this repository.');
					}
					yield $key => $bytes;
				}
			} catch (InvalidArgumentException $e) {
				throw PdsError::invalid($e->getMessage());
			}
		};

		return $this->collectCar(Car::chunks($root, $selected(), false));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getLatestCommit(string $repo): array
	{
		$identity = $this->identityForRepo($repo);
		if ($identity->head === null || $identity->headRev === null) {
			throw PdsError::repoNotFound('The repository has no commits.');
		}

		return [
			'cid' => $identity->head->toString(),
			'rev' => $identity->headRev,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function listRepos(int $limit = 50, ?string $cursor = null): array
	{
		$limit = max(1, min(100, $limit));
		$repos = [];
		foreach ($this->repository->identities() as $identity) {
			if ($cursor !== null && $cursor !== '' && strcmp($identity->did, $cursor) <= 0) {
				continue;
			}

			$repos[] = [
				'did' => $identity->did,
				'head' => $identity->head?->toString(),
				'rev' => $identity->headRev,
			];
		}

		$hasMore = count($repos) > $limit;
		$repos = array_slice($repos, 0, $limit);
		$result = ['repos' => $repos];
		if ($hasMore && $repos !== []) {
			$result['cursor'] = $repos[array_key_last($repos)]['did'];
		}

		return $result;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function describeServer(): array
	{
		$url = $this->pdsUrl();
		$host = parse_url($url, PHP_URL_HOST);

		return [
			'did' => is_string($host) && $host !== '' ? 'did:web:' . $host : 'did:web:localhost',
			'availableUserDomains' => array_values(array_filter([PdsConfig::handleDomain($this->config)])),
			'inviteCodeRequired' => false,
			'phoneVerificationRequired' => false,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function uploadBlob(string $localUserId, string $mimeType, string $bytes): array
	{
		$identity = $this->requireIdentityForUser($localUserId);
		$blobs = $this->blobs;
		if ($blobs === null) {
			throw PdsError::blobsNotConfigured();
		}

		$mimeType = strtolower(trim(explode(';', $mimeType, 2)[0]));
		if (preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]{0,126}/[a-z0-9][a-z0-9!#$&^_.+-]{0,126}$~i', $mimeType) !== 1) {
			throw PdsError::invalid('Content-Type must be a valid media type.');
		}

		$size = strlen($bytes);
		if ($size === 0) {
			throw PdsError::invalid('A blob may not be empty.');
		}
		if ($size > self::MAX_BLOB_BYTES) {
			throw PdsError::blobTooLarge(self::MAX_BLOB_BYTES);
		}

		$cid = Cid::forBlob($bytes)->toString();
		$existing = $this->repository->blob($identity->did, $cid);
		if ($existing !== null) {
			return ['blob' => $this->blobView($existing)];
		}

		if ($this->repository->totalBlobBytes($identity->did) + $size > self::MAX_BLOB_QUOTA) {
			throw PdsError::blobQuotaExceeded(self::MAX_BLOB_QUOTA);
		}

		$path = $this->blobPath($identity->did, $cid);
		$blobs->put($path, $bytes);
		$timestamp = Time::format($this->clock->now());
		$blob = new PdsBlob($identity->did, $cid, $mimeType, $size, $timestamp);
		try {
			$this->repository->putBlob($blob);
		} catch (\Throwable $e) {
			$blobs->delete($path);

			throw $e;
		}

		$commit = $this->commit(
			$identity,
			[],
			[],
			[],
			$this->clock->now(),
			[],
			[$cid],
		);

		return [
			'blob' => $this->blobView($blob),
			'commit' => $commit,
		];
	}

	/**
	 * @return array{mimeType: string, size: int, bytes: string}
	 */
	public function getBlob(string $repo, string $cid): array
	{
		$identity = $this->identityForRepo($repo);
		$blob = $this->repository->blob($identity->did, trim($cid));
		if ($blob === null) {
			throw PdsError::blobNotFound();
		}

		$blobs = $this->blobs;
		if ($blobs === null) {
			throw PdsError::blobsNotConfigured();
		}

		$path = $this->blobPath($identity->did, $blob->cid);
		if (!$blobs->exists($path)) {
			throw PdsError::blobNotFound();
		}

		return [
			'mimeType' => $blob->mimeType,
			'size' => $blob->size,
			'bytes' => $blobs->read($path),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function listBlobs(string $repo, int $limit = 50, ?string $cursor = null): array
	{
		$identity = $this->identityForRepo($repo);
		$limit = max(1, min(100, $limit));
		// One bounded page from the repository (limit+1 rows prove a
		// successor exists); loading every blob to answer one page made
		// the cost proportional to the whole blob table.
		$fetched = $this->repository->blobsPage($identity->did, $limit + 1, $cursor);
		$hasMore = count($fetched) > $limit;
		$blobs = [];
		foreach (array_slice($fetched, 0, $limit) as $blob) {
			$blobs[] = [
				'cid' => $blob->cid,
				'mimeType' => $blob->mimeType,
				'size' => $blob->size,
			];
		}
		$result = ['blobs' => $blobs];
		if ($hasMore && $blobs !== []) {
			$result['cursor'] = $blobs[array_key_last($blobs)]['cid'];
		}

		return $result;
	}

	/**
	 * List blob references in this account's repository whose bytes are not
	 * present at this PDS. This is used by an account-move client after it has
	 * imported the repository CAR and before it uploads the referenced blobs.
	 *
	 * References come from the maintained blob-reference index (one grouped
	 * page per batch, in CID order) instead of a full record rescan per
	 * call: the index is updated inside every commit, and repositories
	 * created before it existed are backfilled once on first use.
	 *
	 * @return array{blobs: list<array{cid: string, recordUri: string}>, cursor?: string}
	 */
	public function listMissingBlobs(
		string $localUserId,
		string $repo,
		int $limit = 500,
		?string $cursor = null,
	): array {
		$identity = $this->requireIdentityForUser($localUserId);
		$repo = trim($repo);
		if ($repo !== $identity->did && strtolower($repo) !== $identity->handle) {
			throw PdsError::forbidden();
		}

		$limit = max(1, min(1000, $limit));
		$this->ensureBlobReferenceIndex($identity);

		$missing = [];
		$scanCursor = $cursor;
		while (count($missing) <= $limit) {
			$page = $this->repository->blobReferencePage($identity->did, 500, $scanCursor);
			if ($page === []) {
				break;
			}
			foreach ($page as $reference) {
				$scanCursor = $reference->cid;
				$blob = $this->repository->blob($identity->did, $reference->cid);
				$store = $this->blobs;
				if ($blob !== null && $store !== null && $store->exists($this->blobPath($identity->did, $reference->cid))) {
					continue;
				}

				$missing[] = ['cid' => $reference->cid, 'recordUri' => $reference->recordUri];
				if (count($missing) > $limit) {
					break;
				}
			}
			if (count($page) < 500) {
				break;
			}
		}

		$hasMore = count($missing) > $limit;
		$missing = array_slice($missing, 0, $limit);
		$result = ['blobs' => $missing];
		if ($hasMore && $missing !== []) {
			$result['cursor'] = $missing[array_key_last($missing)]['cid'];
		}

		return $result;
	}

	/**
	 * Build the blob-reference index for repositories created before it
	 * existed (their records have no index rows). The scan is the old
	 * listMissingBlobs full walk, run once: references are inserted only
	 * while the stored record is still the scanned revision
	 * (putBlobReferencesIfCurrent), so a racing write or delete cannot
	 * resurrect stale references; live writes maintain the index
	 * transactionally in applyCommit from then on.
	 */
	private function ensureBlobReferenceIndex(PdsIdentity $identity): void
	{
		if ($this->repository->blobReferenceIndexReady($identity->did)) {
			return;
		}

		foreach ($this->repository->collections($identity->did) as $collection) {
			$recordCursor = null;
			while (true) {
				$page = $this->repository->recordsPage($identity->did, $collection, 500, $recordCursor, false);
				foreach ($page as $record) {
					try {
						$value = DagCbor::decode($record->cbor);
					} catch (InvalidArgumentException) {
						throw PdsError::internal('A repository record is not valid DAG-CBOR.');
					}

					if (!is_array($value)) {
						throw PdsError::internal('A repository record is not a DAG-CBOR object.');
					}

					$cids = $this->blobReferencesOf($value);
					if ($cids !== []) {
						$this->repository->putBlobReferencesIfCurrent(
							$identity->did,
							$record->collection,
							$record->rkey,
							$record->cid->toString(),
							$cids,
						);
					}
				}
				if (count($page) < 500) {
					break;
				}
				$recordCursor = $page[array_key_last($page)]->rkey;
			}
		}

		$this->repository->markBlobReferenceIndexReady($identity->did);
}

	/**
	 * Blob CIDs referenced anywhere in a decoded record value: a `blob`
	 * node contributes its ref and is not descended into (refs cannot
	 * nest). Duplicates collapse — one index row per (record, CID).
	 *
	 * @param array<mixed> $value
	 *
	 * @return list<string>
	 */
	private function blobReferencesOf(array $value): array
	{
		if (($value['$type'] ?? null) === 'blob' && ($value['ref'] ?? null) instanceof Cid) {
			return [$value['ref']->toString()];
		}

		$cids = [];
		foreach ($value as $child) {
			if (is_array($child)) {
				foreach ($this->blobReferencesOf($child) as $cid) {
					$cids[$cid] = true;
				}
			}
		}

		return array_keys($cids);
	}

	/**
	 * Import a CAR archive into the signed-in account's empty repository.
	 *
	 * The source commit is not trusted as a head: its MST and record blocks
	 * are parsed and revalidated, then a new commit is signed with this PDS's
	 * active signing key. Record CIDs are preserved because the record blocks
	 * themselves are not rewritten.
	 *
	 * @return array<string, mixed>
	 */
	public function importRepo(string $localUserId, string $carBytes): array
	{
		$identity = $this->requireIdentityForUser($localUserId);
		if ($this->repository->countRecords($identity->did) !== 0) {
			throw PdsError::invalid('importRepo requires an empty repository.');
		}

		try {
			$car = Car::decode($carBytes);
			$commitBlock = $car->blocks[$car->root->toString()] ?? null;
			if ($commitBlock === null) {
				throw new InvalidArgumentException('The CAR root block is missing.');
			}

			$imported = RepoCommit::decode($commitBlock);
			$leaves = (new Mst($imported->data, $car->blocks))->all();
		} catch (InvalidArgumentException|\UnexpectedValueException $e) {
			throw PdsError::invalid('The CAR archive is not a valid repository: ' . $e->getMessage());
		}

		if (count($leaves) > self::MAX_RECORDS) {
			throw PdsError::invalid('The repository has reached the local record limit.');
		}

		$now = $this->clock->now();
		$timestamp = Time::format($now);
		$records = [];
		$puts = [];
		$ops = [];
		foreach ($leaves as $path => $cid) {
			$separator = strpos($path, '/');
			if ($separator === false) {
				throw PdsError::invalid('An imported MST key is not collection/rkey.');
			}

			$collection = $this->validatedCollection(substr($path, 0, $separator));
			$rkey = $this->validatedRkey(substr($path, $separator + 1), true);
			$block = $car->blocks[$cid->toString()] ?? null;
			if ($block === null) {
				throw PdsError::invalid('A record block referenced by the imported MST is missing.');
			}

			$value = DagCbor::decode($block);
			if (!is_array($value)) {
				throw PdsError::invalid('An imported record block is not a DAG-CBOR map.');
			}
			$this->validatedRecord($value, $collection);

			$record = new PdsRecord($identity->did, $collection, $rkey, $cid, $block, $timestamp, $timestamp);
			$records[$collection . '/' . $rkey] = $record;
			$puts[] = $record;
			$ops[] = ['action' => 'create', 'path' => $collection . '/' . $rkey, 'cid' => $cid->toString()];
		}

		// An imported repository must satisfy the same reply invariants a
		// live write does; the whole record set is already in memory.
		foreach ($records as $stored) {
			if ($stored->collection !== AtprotoPostRecord::COLLECTION) {
				continue;
			}

			$value = DagCbor::decode($stored->cbor);
			if (is_array($value)) {
				$this->assertReplyInvariants(
					$identity->did,
					static fn (string $c, string $r): ?PdsRecord => $records[$c . '/' . $r] ?? null,
					$stored->collection,
					$stored->rkey,
					$value,
				);
			}
		}

		$changes = [];
		foreach ($puts as $put) {
			$changes[$put->collection . '/' . $put->rkey] = $put->cid;
		}
		$commit = $this->commit($identity, $changes, $puts, [], $now, $ops);

		return [
			'commit' => $commit,
			'records' => count($puts),
		];
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	private function writeRecord(string $localUserId, array $input, bool $replace): array
	{
		$identity = $this->requireIdentityForUser($localUserId);
		$this->assertRepo($identity, $input['repo'] ?? null);

		$collection = $this->validatedCollection($input['collection'] ?? null);
		$recordInput = $this->validatedRecord($input['record'] ?? null, $collection);
		$rkey = $this->validatedRkey($input['rkey'] ?? null, $replace);
		$now = $this->clock->now();
		$timestamp = Time::format($now);
		if ($rkey === null) {
			$rkey = $this->newRkey($identity->did, $collection, $now);
		}

		$existing = $this->repository->record($identity->did, $collection, $rkey);
		if (!$replace && $existing !== null) {
			throw PdsError::recordExists();
		}
		$swapRecord = $input['swapRecord'] ?? null;
		if ($swapRecord !== null && (!is_string($swapRecord) || $existing === null || $existing->cid->toString() !== $swapRecord)) {
			throw PdsError::invalidSwap();
		}

		if ($existing === null && $this->repository->countRecords($identity->did) >= self::MAX_RECORDS) {
			throw PdsError::invalid('The repository has reached the local record limit.');
		}

		// A reply reference is validated against the repository state before
		// the commit: retargeting or removing it must not create a cycle, a
		// dangling parent or a root that is not the chain's top.
		if ($collection === AtprotoPostRecord::COLLECTION) {
			$this->assertReplyInvariants(
				$identity->did,
				fn (string $c, string $r): ?PdsRecord => $this->repository->record($identity->did, $c, $r),
				$collection,
				$rkey,
				$recordInput,
			);
		}

		$cbor = DagCbor::encode($recordInput);
		$cid = Cid::forData($cbor);
		$record = new PdsRecord(
			$identity->did,
			$collection,
			$rkey,
			$cid,
			$cbor,
			$existing?->createdAt ?? $timestamp,
			$timestamp,
		);

		$commit = $this->commit(
			$identity,
			[$collection . '/' . $rkey => $cid],
			[$record],
			[],
			$now,
			[[
				'action' => $existing === null ? 'create' : 'update',
				'path' => $collection . '/' . $rkey,
				'cid' => $cid->toString(),
			]],
		);

		return [
			'uri' => $record->uri(),
			'cid' => $cid->toString(),
			'commit' => $commit,
			'validationStatus' => 'valid',
		];
	}

	/**
	 * @param array<string, ?Cid>              $changes MST key to new record CID, or null to delete
	 * @param list<PdsRecord>                  $puts
	 * @param list<array{0: string, 1: string}> $deletes
	 *
	 * @return array{cid: string, rev: string}
	 * @param list<string>                      $blobs
	 * @param list<array<string, mixed>>        $ops
	 */
	private function commit(
		PdsIdentity $identity,
		array $changes,
		array $puts,
		array $deletes,
		DateTimeImmutable $now,
		array $ops = [],
		array $blobs = [],
	): array {
		// The tree updates incrementally from the current head: only
		// nodes on the touched paths load and are re-created, instead of
		// rebuilding the whole MST (and loading every record) for every
		// commit. A headless identity only occurs before genesis, which
		// createIdentity builds itself; the builder fallback keeps this
		// method total for direct internal callers.
		if ($identity->head === null) {
			$values = [];
			foreach ($changes as $changeKey => $changeValue) {
				if ($changeValue !== null) {
					$values[$changeKey] = $changeValue;
				}
			}
			$mst = (new MstBuilder())->build($values);
		} else {
			$did = $identity->did;
			// The MST root is the previous commit's data CID, not the
			// commit CID the identity head points at.
			$previous = $this->repository->commitByCid($did, $identity->head->toString());
			if ($previous === null) {
				throw PdsError::internal('The repository head commit is missing.');
			}
			$mst = Mst::withBlockLoader(
				$previous->dataCid,
				fn (string $cid): ?string => $this->repository->block($did, $cid),
			)->updated($changes);
		}
		$signing = $this->key($identity, $identity->signingKeyId);
		$seq = $identity->seq + 1;
		$rev = $this->nextRev($identity->headRev, $now);
		$timestamp = Time::format($now);
		$commit = RepoCommit::sign(
			$identity->did,
			$rev,
			$identity->head,
			$mst['root'],
			$this->secrets->open($signing->sealedPrivateKey),
		);

		$blocks = $mst['blocks'];
		foreach ($puts as $record) {
			$blocks[$record->cid->toString()] = $record->cbor;
		}
		$blocks[$commit->cid()->toString()] = $commit->bytes();

		$updated = $identity->withHead($commit->cid(), $rev, $seq, $timestamp);
		$storedCommit = new PdsCommit(
			$identity->did,
			$commit->cid(),
			$seq,
			$rev,
			$mst['root'],
			$identity->head,
			$signing->id,
			$commit->bytes(),
			$timestamp,
		);

		$event = new PdsEvent(
			0,
			$identity->did,
			$commit->cid()->toString(),
			$rev,
			$identity->headRev ?? '',
			$ops,
			(new Car($commit->cid(), $blocks))->encode(),
			$blobs,
			$timestamp,
		);
		// Index the puts' blob references inside the same commit so
		// listMissingBlobs never has to rescan every record again.
		$blobReferences = [];
		foreach ($puts as $record) {
			$value = DagCbor::decode($record->cbor);
			if (is_array($value)) {
				$cids = $this->blobReferencesOf($value);
				if ($cids !== []) {
					$blobReferences[] = [
						'collection' => $record->collection,
						'rkey' => $record->rkey,
						'recordCid' => $record->cid->toString(),
						'cids' => $cids,
					];
				}
			}
		}
		$storedEvent = $this->repository->applyCommit($updated, $storedCommit, $blocks, $puts, $deletes, $event, $blobReferences);

		return [
			'cid' => $commit->cid()->toString(),
			'rev' => $rev,
			'seq' => $storedEvent?->seq,
		];
	}

	private function validatedCollection(mixed $collection): string
	{
		if (!is_string($collection) || preg_match('/^[a-z][a-zA-Z0-9]*(\.[a-z][a-zA-Z0-9]*)+$/', $collection) !== 1) {
			throw PdsError::invalid('collection must be a valid NSID.');
		}

		return $collection;
	}

	/**
	 * Verifies the root/parent invariants of one feed post record against the
	 * repository state it is about to join.
	 *
	 * The record's own URI may not appear in its references, every reference
	 * must point at a feed post, a local parent must exist and be a post, the
	 * ancestor walk is bounded and cycle-free, and a fully local chain must
	 * end at the declared root. A remote ancestor cannot be verified against
	 * this repository, so the walk stops there and the declared root stands —
	 * the same boundary the XRPC publish path draws.
	 *
	 * @param callable(string, string): ?PdsRecord $findRecord repository
	 *        state lookup (the batch overlay for applyWrites, so staged
	 *        writes count as present and staged deletes as absent)
	 * @param array<string, mixed>                  $value      the candidate record body
	 */
	private function assertReplyInvariants(
		string $did,
		callable $findRecord,
		string $collection,
		string $rkey,
		array $value,
	): void {
		if ($collection !== AtprotoPostRecord::COLLECTION) {
			return;
		}

		try {
			$refs = AtprotoReplyValidator::references($value);
		} catch (AtprotoReplyException $exception) {
			throw PdsError::invalid($exception->getMessage());
		}

		if ($refs === null) {
			return;
		}

		$ownUri = AtprotoIdentifiers::uri($did, $collection, $rkey);
		if ($refs['rootUri'] === $ownUri || $refs['parentUri'] === $ownUri) {
			throw PdsError::invalid('A record may not reply to itself.');
		}

		$seen = [$ownUri => true];
		$currentUri = $refs['parentUri'];
		$topUri = null;
		$remoteBoundary = false;

		for ($depth = 0; $depth <= AtprotoReplyValidator::MAX_ANCESTOR_DEPTH; ++$depth) {
			if (isset($seen[$currentUri])) {
				throw PdsError::invalid('The reply ancestors contain a cycle.');
			}
			$seen[$currentUri] = true;

			$parts = AtprotoReplyValidator::parseUri($currentUri);
			if ($parts === null) {
				throw PdsError::invalid('A reply reference is not a valid AT URI.');
			}

			if ($parts['did'] !== $did) {
				$remoteBoundary = true;
				break;
			}

			if ($parts['collection'] !== AtprotoPostRecord::COLLECTION) {
				throw PdsError::invalid('A reply ancestor must be a feed post record.');
			}

			$stored = $findRecord($parts['collection'], $parts['rkey']);
			if ($stored === null) {
				throw PdsError::invalid('The reply parent does not exist in this repository.');
			}

			$ancestor = DagCbor::decode($stored->cbor);
			if (!is_array($ancestor)) {
				throw PdsError::internal('A repository record is not a DAG-CBOR map.');
			}

			try {
				$ancestorRefs = AtprotoReplyValidator::references($ancestor);
			} catch (AtprotoReplyException $exception) {
				throw PdsError::invalid($exception->getMessage());
			}

			if ($ancestorRefs === null) {
				$topUri = $currentUri;
				break;
			}

			if ($depth >= AtprotoReplyValidator::MAX_ANCESTOR_DEPTH) {
				throw PdsError::invalid(
					'The reply chain is deeper than ' . AtprotoReplyValidator::MAX_ANCESTOR_DEPTH . ' posts.',
				);
			}

			$currentUri = $ancestorRefs['parentUri'];
		}

		if (!$remoteBoundary && $topUri !== null && $topUri !== $refs['rootUri']) {
			throw PdsError::invalid('The reply chain does not end at the declared root.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function validatedRecord(mixed $recordInput, string $collection): array
	{
		if (!is_array($recordInput) || array_is_list($recordInput)) {
			throw PdsError::invalid('record must be a JSON object.');
		}

		if (isset($recordInput['$type']) && (!is_string($recordInput['$type']) || $recordInput['$type'] === '')) {
			throw PdsError::invalid('record.$type must be a string when present.');
		}
		if (!isset($recordInput['$type'])) {
			$recordInput['$type'] = $collection;
		}
		if ($recordInput['$type'] !== $collection) {
			throw PdsError::invalid('record.$type must equal collection.');
		}

		return $this->normalizeRecordBlobs($recordInput);
	}

	/**
	 * Convert the JSON representation of a blob reference into the CID link
	 * value DAG-CBOR requires. Imported CAR records already contain Cid objects.
	 *
	 * @param array<string, mixed> $value
	 * @return array<string, mixed>
	 */
	private function normalizeRecordBlobs(array $value): array
	{
		if (($value['$type'] ?? null) === 'blob' && is_array($value['ref'] ?? null)) {
			$ref = $value['ref'];
			if (isset($ref['$link']) && is_string($ref['$link'])) {
				try {
					$value['ref'] = Cid::fromBlobString($ref['$link']);
				} catch (InvalidArgumentException) {
					throw PdsError::invalid('record blob reference must be a valid raw CID.');
				}
			}

			return $value;
		}

		foreach ($value as $key => $child) {
			if (is_array($child)) {
				$value[$key] = $this->normalizeRecordBlobs($child);
			}
		}

		return $value;
	}

	/**
	 * Restore the JSON `$link` form for XRPC record responses.
	 *
	 * @param array<string, mixed> $value
	 * @return array<string, mixed>
	 */
	private function presentRecordBlobs(array $value): array
	{
		if (($value['$type'] ?? null) === 'blob' && ($value['ref'] ?? null) instanceof Cid) {
			$value['ref'] = ['$link' => $value['ref']->toString()];

			return $value;
		}

		foreach ($value as $key => $child) {
			if (is_array($child)) {
				$value[$key] = $this->presentRecordBlobs($child);
			}
		}

		return $value;
	}

	private function validatedRkey(mixed $rkey, bool $required): ?string
	{
		if ($rkey === null || $rkey === '') {
			if ($required) {
				throw PdsError::invalid('rkey is required.');
			}

			return null;
		}

		if (!is_string($rkey) || preg_match('/^[a-zA-Z0-9._~:-]{1,512}$/', $rkey) !== 1) {
			throw PdsError::invalid('rkey contains characters outside the AT Protocol record key grammar.');
		}

		return $rkey;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function blobView(PdsBlob $blob): array
	{
		return [
			'$type' => 'blob',
			'ref' => ['$link' => $blob->cid],
			'mimeType' => $blob->mimeType,
			'size' => $blob->size,
		];
	}

	private function blobPath(string $did, string $cid): string
	{
		return 'pds/blobs/' . hash('sha256', $did) . '/' . $cid . '.bin';
	}

	/**
	 * @return array<string, mixed>
	 */
	private function identityView(PdsIdentity $identity): array
	{
		$signing = $this->key($identity, $identity->signingKeyId);
		$rotation = $this->key($identity, $identity->rotationKeyId);

		return [
			'did' => $identity->did,
			'handle' => $identity->handle,
			'signingKey' => $signing->publicKeyMultibase,
			'rotationKey' => $rotation->publicKeyMultibase,
			'head' => $identity->head?->toString(),
			'rev' => $identity->headRev,
			'didDocument' => $this->didDocument($identity),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function didDocument(PdsIdentity $identity): array
	{
		return PdsDid::document(
			$identity,
			$this->key($identity, $identity->signingKeyId),
			$this->key($identity, $identity->rotationKeyId),
			$this->pdsUrl(),
		);
	}

	private function requireIdentityForUser(string $localUserId): PdsIdentity
	{
		$identity = $this->repository->identityForUser(trim($localUserId));
		if ($identity === null) {
			throw PdsError::repoNotFound('Create a DID before writing to a repository.');
		}

		return $identity;
	}

	private function identityForRepo(string $repo): PdsIdentity
	{
		$repo = trim($repo);
		if ($repo === '') {
			throw PdsError::invalid('repo is required.');
		}

		$identity = str_starts_with($repo, 'did:')
			? $this->repository->identityByDid($repo)
			: $this->repository->identityByHandle(strtolower($repo));

		if ($identity === null) {
			throw PdsError::repoNotFound();
		}

		return $identity;
	}

	private function assertRepo(PdsIdentity $identity, mixed $repo): void
	{
		if ($repo === null || $repo === '') {
			return;
		}

		if (!is_string($repo) || ($repo !== $identity->did && strtolower($repo) !== $identity->handle)) {
			throw PdsError::forbidden();
		}
	}

	private function key(PdsIdentity $identity, string $keyId): PdsKey
	{
		$key = $this->repository->key($identity->did, $keyId);
		if ($key === null || !$key->active) {
			throw PdsError::internal('The active PDS key is missing.');
		}

		return $key;
	}

	/**
	 * @param array{private: string, public: string, multibase: string} $material
	 */
	private function makeKey(string $localUserId, string $did, string $role, array $material, string $createdAt): PdsKey
	{
		return new PdsKey(
			bin2hex(random_bytes(16)),
			$localUserId,
			$did,
			$role,
			$this->secrets->seal($material['private']),
			$material['public'],
			$material['multibase'],
			true,
			$createdAt,
		);
	}

	private function pdsUrl(): string
	{
		try {
			return PdsConfig::publicUrl($this->config);
		} catch (InvalidArgumentException $e) {
			throw PdsError::internal($e->getMessage());
		}
	}

	private function nextRev(?string $previous, DateTimeImmutable $now): string
	{
		$microseconds = ((int) $now->format('U')) * 1_000_000 + ((int) $now->format('u'));
		if ($previous !== null) {
			$previousMicroseconds = PdsRev::decode($previous);
			$microseconds = max($microseconds, $previousMicroseconds + 1);
		}

		return PdsRev::encode($microseconds);
	}

	/**
	 * @param array<string, PdsRecord>|null $records
	 */
	/**
	 * @param null|callable(string, string): bool $exists extra existence
	 *        check beyond the stored repository (batch-staged keys)
	 */
	private function newRkey(string $did, string $collection, DateTimeImmutable $now, ?callable $exists = null): string
	{
		for ($attempt = 0; $attempt < 8; ++$attempt) {
			$candidate = Tid::forRecord($now, $did . '|' . $collection . '|' . bin2hex(random_bytes(8)));
			$taken = $exists !== null
				? $exists($collection, $candidate)
				: $this->repository->record($did, $collection, $candidate) !== null;
			if (!$taken) {
				return $candidate;
			}
		}

		throw PdsError::internal('A unique record key could not be generated.');
	}
}
