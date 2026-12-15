<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Atproto;

use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsConfig;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsDid;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsError;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsHandle;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigration;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationDirection;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationState;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcReader;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Http\ResponseLimitExceededException;
use AlohaSocial\Core\Platform\Storage\BlobStore;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Support\ErrorRedactor;
use AlohaSocial\Core\Support\Time;
use InvalidArgumentException;

use function bin2hex;
use function explode;
use function hash;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function parse_url;
use function random_bytes;
use function rawurlencode;
use function rtrim;
use function strlen;
use function strtolower;
use function trim;

/**
 * Checkpointed orchestration for AT Protocol account moves.
 *
 * Move-in provisions the DID here, imports the source repository CAR,
 * transfers every blob the records reference through `listMissingBlobs`,
 * publishes the rotation-signed PLC operation and verifies the DID document
 * before completing. Move-out produces a verified CAR export package and
 * never deletes anything.
 *
 * Every step is idempotent and its progress is written to the migration row
 * before the next step starts, so an interrupted run resumes from the
 * database. The service fails closed: a step that cannot complete marks the
 * migration `failed` with the reason, and nothing destructive — the PLC
 * publication is the point of no return — happens before import, blob
 * transfer and explicit confirmation have all succeeded.
 */
final class PdsMigrationService
{
	private const STEP_START = 'start';

	private const STEP_PROVISION = 'provision';

	private const STEP_AWAITING_PLC = 'awaiting_plc_operation';

	private const STEP_IMPORT = 'import';

	private const STEP_BLOBS = 'blobs';

	private const STEP_PLC = 'plc';

	private const STEP_VERIFY = 'verify';

	private const STEP_DONE = 'done';

	private const STEP_EXPORT = 'export';

	private const STEP_EXPORTED = 'exported';

	private const MAX_CAR_BYTES = 67_108_864;

	private const MAX_BLOB_BYTES = 5_242_880;

	private const MAX_PEER_URL = 512;

	private const BLOB_BATCH = 50;

	public function __construct(
		private readonly Config $config,
		private readonly Clock $clock,
		private readonly NativePdsService $pds,
		private readonly PdsMigrationRepository $migrations,
		private readonly ?HttpClient $http = null,
		private readonly ?PdsPlcReader $plc = null,
		private readonly ?BlobStore $blobs = null,
		private readonly ?FederationTargetGuard $targetGuard = null,
	) {
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function list(string $localUserId): array
	{
		return array_map(
			static fn (PdsMigration $migration): array => $migration->toArray(),
			$this->migrations->listForUser(trim($localUserId)),
		);
	}

	public function show(string $localUserId, string $id): PdsMigration
	{
		return $this->owned($localUserId, $id);
	}

	/**
	 * Open a move-in checkpoint. Nothing is provisioned until `confirm`.
	 *
	 * @param array<string, mixed> $input did, handle?, peer (the source PDS)
	 */
	public function beginMoveIn(string $localUserId, array $input): PdsMigration
	{
		$localUserId = $this->userId($localUserId);
		$did = $this->did($input['did'] ?? null);
		$handle = $this->handle($input['handle'] ?? null);
		$peer = $this->peerUrl($input['peer'] ?? $input['source_pds'] ?? null);

		$this->assertDidNotHosted($did);

		$active = $this->migrations->findActiveForDid($did, PdsMigrationDirection::MoveIn);
		if ($active !== null) {
			throw PdsMigrationException::conflict('A move-in for this DID is already in progress.');
		}

		$now = Time::format($this->clock->now());
		$migration = new PdsMigration(
			id: bin2hex(random_bytes(12)),
			direction: PdsMigrationDirection::MoveIn,
			localUserId: $localUserId,
			did: $did,
			handle: $handle,
			peer: $peer,
			state: PdsMigrationState::AwaitingConfirmation,
			step: self::STEP_START,
			checkpoint: ['peer' => $peer],
			confirmedAt: null,
			lastError: null,
			createdAt: $now,
			updatedAt: $now,
		);

		$this->migrations->insert($migration);

		return $migration;
	}

	/**
	 * Open a move-out checkpoint. The CAR export runs on `confirm`.
	 *
	 * @param array<string, mixed> $input peer? (the destination PDS, informational)
	 */
	public function beginMoveOut(string $localUserId, array $input): PdsMigration
	{
		$localUserId = $this->userId($localUserId);
		$peer = $this->optionalPeer($input['peer'] ?? $input['destination_pds'] ?? null);

		try {
			$snapshot = $this->pds->moveOutSnapshot($localUserId);
		} catch (PdsError $e) {
			if ($e->error === 'RepoNotFound') {
				throw PdsMigrationException::invalid('The account has no AT Protocol repository to move.');
			}

			throw $e;
		}

		$active = $this->migrations->findActiveForDid($snapshot['did'], PdsMigrationDirection::MoveOut);
		if ($active !== null) {
			throw PdsMigrationException::conflict('A move-out for this repository is already in progress.');
		}

		$now = Time::format($this->clock->now());
		$migration = new PdsMigration(
			id: bin2hex(random_bytes(12)),
			direction: PdsMigrationDirection::MoveOut,
			localUserId: $localUserId,
			did: $snapshot['did'],
			handle: $snapshot['handle'],
			peer: $peer,
			state: PdsMigrationState::AwaitingConfirmation,
			step: self::STEP_START,
			checkpoint: [],
			confirmedAt: null,
			lastError: null,
			createdAt: $now,
			updatedAt: $now,
		);

		$this->migrations->insert($migration);

		return $migration;
	}

	/**
	 * The explicit user confirmation every migration requires.
	 *
	 * For move-in this provisions the repository and returns the recommended
	 * public credentials the account owner signs the PLC operation with. For
	 * move-out this produces the CAR export package.
	 */
	public function confirm(string $localUserId, string $id): PdsMigration
	{
		$migration = $this->owned($localUserId, $id);
		if ($migration->state !== PdsMigrationState::AwaitingConfirmation) {
			throw PdsMigrationException::conflict('The migration was already confirmed.');
		}

		$now = $this->clock->now();
		$migration = $migration->with(
			$now,
			state: PdsMigrationState::InProgress,
			step: $migration->direction === PdsMigrationDirection::MoveIn ? self::STEP_PROVISION : self::STEP_EXPORT,
			confirmedAt: Time::format($now),
		);
		$this->migrations->save($migration);

		return $this->advance($localUserId, $id);
	}

	/**
	 * Stage the rotation-signed PLC operation for a move-in, then continue.
	 *
	 * The operation bytes are DAG-CBOR; the service validates that they name
	 * this DID, this PDS endpoint and this repository's keys before storing
	 * them. Publication happens only after the repository import and blob
	 * transfer have completed.
	 */
	public function submitPlcOperation(string $localUserId, string $id, string $operationBase64): PdsMigration
	{
		$migration = $this->owned($localUserId, $id);
		if ($migration->direction !== PdsMigrationDirection::MoveIn) {
			throw PdsMigrationException::invalid('Only a move-in accepts a PLC operation.');
		}
		if ($migration->step !== self::STEP_AWAITING_PLC) {
			throw PdsMigrationException::conflict('The migration is not waiting for a PLC operation.');
		}

		$bytes = base64_decode($operationBase64, true);
		if ($bytes === false || $bytes === '') {
			throw PdsMigrationException::invalid('operation must be base64-encoded DAG-CBOR bytes.');
		}

		$staged = $this->pds->stagePlcOperation($migration->localUserId, $bytes);

		$checkpoint = $migration->checkpoint;
		$checkpoint['plc_operation_cid'] = $staged['cid'];
		$checkpoint['plc_operation_seq'] = $staged['seq'];
		$migration = $migration->with(
			$this->clock->now(),
			step: self::STEP_IMPORT,
			checkpoint: $checkpoint,
		);
		$this->migrations->save($migration);

		return $this->advance($localUserId, $id);
	}

	/**
	 * Drive the checkpoint forward until it completes, blocks on external
	 * input (the signed PLC operation, or move-out completion), or fails.
	 */
	public function advance(string $localUserId, string $id): PdsMigration
	{
		$migration = $this->owned($localUserId, $id);
		if ($migration->isTerminal()) {
			return $migration;
		}

		if ($migration->state === PdsMigrationState::AwaitingConfirmation) {
			throw PdsMigrationException::conflict('The migration still awaits explicit confirmation.');
		}

		if ($migration->state === PdsMigrationState::Failed) {
			$migration = $migration->with(
				$this->clock->now(),
				state: PdsMigrationState::InProgress,
				lastError: null,
			);
			$this->migrations->save($migration);
		}

		try {
			return $migration->direction === PdsMigrationDirection::MoveIn
				? $this->advanceMoveIn($migration)
				: $this->advanceMoveOut($migration);
		} catch (PdsMigrationException $e) {
			$this->markFailed($id, $e->getMessage());

			throw $e;
		} catch (PdsError $e) {
			$this->markFailed($id, $e->getMessage());

			throw $e;
		} catch (\Throwable $e) {
			$this->markFailed($id, $e->getMessage());

			throw PdsMigrationException::upstream('The migration step failed: ' . $e->getMessage());
		}
	}

	/**
	 * Abort a migration that has not passed the point of no return.
	 *
	 * A move-in may be cancelled until its PLC operation is published; after
	 * that the DID document may already name this PDS and cancelling would
	 * strand the account. A move-out may be cancelled any time before it
	 * completes; the export itself is non-destructive.
	 */
	public function cancel(string $localUserId, string $id): PdsMigration
	{
		$migration = $this->owned($localUserId, $id);
		if ($migration->isTerminal()) {
			throw PdsMigrationException::conflict('The migration already finished.');
		}

		if ($migration->direction === PdsMigrationDirection::MoveIn
			&& in_array($migration->step, [self::STEP_PLC, self::STEP_VERIFY, self::STEP_DONE], true)
		) {
			throw PdsMigrationException::conflict(
				'The PLC operation may already be published; the move-in cannot be cancelled safely.',
			);
		}

		$migration = $migration->with($this->clock->now(), state: PdsMigrationState::Cancelled);
		$this->migrations->save($migration);

		return $migration;
	}

	/**
	 * Acknowledge a finished move-out export. Requires explicit `confirm`;
	 * performs no deletion — the source repository stays intact.
	 *
	 * @param array<string, mixed> $input confirm must be true
	 */
	public function complete(string $localUserId, string $id, array $input): PdsMigration
	{
		$migration = $this->owned($localUserId, $id);
		if ($migration->direction !== PdsMigrationDirection::MoveOut) {
			throw PdsMigrationException::invalid('Only a move-out completes this way.');
		}
		if (($input['confirm'] ?? null) !== true) {
			throw PdsMigrationException::invalid('confirm must be true to complete a move-out.');
		}
		if ($migration->step !== self::STEP_EXPORTED) {
			throw PdsMigrationException::conflict('The move-out export is not ready.');
		}

		$this->verifyCar($migration);

		$checkpoint = $migration->checkpoint;
		$checkpoint['completed_at'] = Time::format($this->clock->now());
		$migration = $migration->with(
			$this->clock->now(),
			state: PdsMigrationState::Completed,
			step: self::STEP_DONE,
			checkpoint: $checkpoint,
		);
		$this->migrations->save($migration);

		return $migration;
	}

	private function advanceMoveIn(PdsMigration $migration): PdsMigration
	{
		while (true) {
			$step = $migration->step;
			$migration = match ($migration->step) {
				self::STEP_START, self::STEP_PROVISION => $this->stepProvision($migration),
				self::STEP_AWAITING_PLC => $migration,
				self::STEP_IMPORT => $this->stepImport($migration),
				self::STEP_BLOBS => $this->stepBlobs($migration),
				self::STEP_PLC => $this->stepPlc($migration),
				self::STEP_VERIFY => $this->stepVerify($migration),
				self::STEP_DONE => $this->finish($migration),
				default => throw PdsMigrationException::invalid('Unknown migration step.'),
			};

			// The signed PLC operation waits on the account owner. The blob
			// step only pauses when its batch budget is spent mid-transfer —
			// entering it from the import step must keep driving forward.
			if ($migration->step === self::STEP_AWAITING_PLC
				|| ($migration->step === self::STEP_BLOBS && $step === self::STEP_BLOBS)
			) {
				return $migration;
			}

			if ($migration->step === self::STEP_DONE) {
				return $migration;
			}
		}
	}

	private function advanceMoveOut(PdsMigration $migration): PdsMigration
	{
		return match ($migration->step) {
			self::STEP_START, self::STEP_EXPORT => $this->stepExport($migration),
			self::STEP_EXPORTED => $this->stepVerifyExport($migration),
			self::STEP_DONE => $migration,
			default => throw PdsMigrationException::invalid('Unknown migration step.'),
		};
	}

	private function stepProvision(PdsMigration $migration): PdsMigration
	{
		$checkpoint = $migration->checkpoint;
		if (($checkpoint['provisioned'] ?? false) !== true) {
			$view = $this->pds->provisionMovedIdentity(
				$migration->localUserId,
				$migration->did,
				$migration->handle !== '' ? $migration->handle : null,
			);

			$checkpoint['provisioned'] = true;
			$checkpoint['signing_key'] = $view['signingKey'];
			$checkpoint['rotation_key'] = $view['rotationKey'];
			$checkpoint['pds_endpoint'] = $this->pdsUrl();
			$checkpoint['provisioned_handle'] = $view['handle'];
		}

		return $this->save($migration, self::STEP_AWAITING_PLC, $checkpoint);
	}

	private function stepImport(PdsMigration $migration): PdsMigration
	{
		$checkpoint = $migration->checkpoint;
		if (($checkpoint['imported'] ?? false) !== true) {
			$car = $this->fetch(
				$this->peerBase($migration) . '/xrpc/com.atproto.sync.getRepo?did=' . rawurlencode($migration->did),
				self::MAX_CAR_BYTES,
			);

			// A crash between the import and the checkpoint write leaves records
			// behind; describeRepo tells us the repository is no longer empty,
			// so the step is safely skipped instead of failing the resume.
			$repo = $this->pds->describeRepo($migration->did);
			if ($repo['collections'] === []) {
				$result = $this->pds->importRepo($migration->localUserId, $car->body);
				$checkpoint['records_imported'] = $result['records'];
			}

			$checkpoint['imported'] = true;
			$checkpoint['imported_at'] = Time::format($this->clock->now());
		}

		return $this->save($migration, self::STEP_BLOBS, $checkpoint);
	}

	private function stepBlobs(PdsMigration $migration): PdsMigration
	{
		$checkpoint = $migration->checkpoint;
		$peer = $this->peerBase($migration);
		$cursor = $checkpoint['blob_cursor'] ?? null;
		$cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
		$transferred = is_int($checkpoint['blobs_transferred'] ?? null)
			? $checkpoint['blobs_transferred']
			: 0;
		$budget = self::BLOB_BATCH;

		while ($budget > 0) {
			$page = $this->pds->listMissingBlobs($migration->localUserId, $migration->did, 100, $cursor);
			$missing = $page['blobs'];
			if ($missing === []) {
				break;
			}

			foreach ($missing as $reference) {
				$cid = $reference['cid'] ?? null;
				if (!is_string($cid) || $cid === '') {
					throw PdsMigrationException::upstream('The source reported a malformed blob reference.');
				}

				$response = $this->fetch(
					$peer . '/xrpc/com.atproto.sync.getBlob?did=' . rawurlencode($migration->did)
						. '&cid=' . rawurlencode($cid),
					self::MAX_BLOB_BYTES,
				);
				$mimeType = $response->header('content-type') ?? 'application/octet-stream';
				$mimeType = strtolower(trim(explode(';', $mimeType, 2)[0]));

				// The bytes must hash to the CID the repository references;
				// anything else would silently corrupt the moved account.
				if (Cid::forBlob($response->body)->toString() !== $cid) {
					throw PdsMigrationException::upstream(
						'The peer served blob bytes that do not match the requested CID.',
					);
				}

				$this->pds->uploadBlob($migration->localUserId, $mimeType, $response->body);

				++$transferred;
				$cursor = $cid;
				$checkpoint['blob_cursor'] = $cid;
				$checkpoint['blobs_transferred'] = $transferred;

				// Persist after every blob: an interrupted transfer resumes at
				// the last stored cursor instead of restarting the batch.
				$migration = $this->save($migration, self::STEP_BLOBS, $checkpoint);

				if (--$budget === 0) {
					return $migration;
				}
			}

			$next = $page['cursor'] ?? null;
			$cursor = is_string($next) && $next !== '' ? $next : null;
		}

		$checkpoint['blobs_complete'] = true;
		$checkpoint['blob_cursor'] = null;
		$checkpoint['blobs_transferred_total'] = $transferred;

		return $this->save($migration, self::STEP_PLC, $checkpoint);
	}

	private function stepPlc(PdsMigration $migration): PdsMigration
	{
		$result = $this->pds->submitPlcOperation($migration->localUserId);

		$checkpoint = $migration->checkpoint;
		$checkpoint['plc_submitted_cid'] = $result['cid'];
		$checkpoint['plc_submitted_seq'] = $result['seq'];
		$checkpoint['plc_submitted_at'] = Time::format($this->clock->now());

		return $this->save($migration, self::STEP_VERIFY, $checkpoint);
	}

	private function stepVerify(PdsMigration $migration): PdsMigration
	{
		$reader = $this->plc;
		if ($reader === null) {
			throw PdsMigrationException::unavailable(
				'No PLC directory read transport is configured; the move-in cannot be verified.',
			);
		}

		$document = $reader->document($migration->did);
		if ($document === null) {
			throw PdsMigrationException::upstream('The PLC directory does not resolve the moved DID yet.');
		}

		$endpoint = $this->pdsUrl();
		if (!self::documentHasPdsEndpoint($document, $endpoint)) {
			throw PdsMigrationException::conflict(
				'The PLC DID document does not name this PDS as its endpoint yet.',
			);
		}

		$signingKey = $migration->checkpoint['signing_key'] ?? null;
		if (!is_string($signingKey) || $signingKey === ''
			|| !self::documentHasVerificationKey($document, $signingKey)
		) {
			throw PdsMigrationException::conflict(
				'The PLC DID document does not carry this repository\'s signing key yet.',
			);
		}

		$checkpoint = $migration->checkpoint;
		$checkpoint['verified_at'] = Time::format($this->clock->now());

		return $this->save(
			$migration,
			self::STEP_DONE,
			$checkpoint,
			PdsMigrationState::Completed,
		);
	}

	private function stepExport(PdsMigration $migration): PdsMigration
	{
		$store = $this->blobs;
		if ($store === null) {
			throw PdsMigrationException::unavailable('No blob store is configured for the export package.');
		}

		$snapshot = $this->pds->moveOutSnapshot($migration->localUserId);
		// Bounded temp stream: the size limit is enforced while the
		// archive is written (spilling to disk), so an oversized export
		// fails without ever materializing beyond the limit. Only the
		// accepted archive is read back for the blob store put below.
		try {
			$stream = $this->pds->getRepoTempStream($snapshot['did'], null, self::MAX_CAR_BYTES);
		} catch (InvalidArgumentException) {
			throw PdsMigrationException::upstream('The repository export exceeds the migration size limit.');
		}
		$car = stream_get_contents($stream);
		fclose($stream);
		if (!is_string($car) || $car === '') {
			throw PdsMigrationException::upstream('The repository export came back empty.');
		}

		$path = 'pds/migrations/' . $migration->id . '/repository.car';
		$store->put($path, $car);

		$checkpoint = $migration->checkpoint;
		$checkpoint['head'] = $snapshot['head'];
		$checkpoint['rev'] = $snapshot['rev'];
		$checkpoint['record_count'] = $snapshot['recordCount'];
		$checkpoint['blob_count'] = $snapshot['blobCount'];
		$checkpoint['blob_bytes'] = $snapshot['blobBytes'];
		$checkpoint['car_path'] = $path;
		$checkpoint['car_size'] = strlen($car);
		$checkpoint['car_sha256'] = hash('sha256', $car);
		$checkpoint['exported_at'] = Time::format($this->clock->now());

		return $this->save($migration, self::STEP_EXPORTED, $checkpoint);
	}

	private function stepVerifyExport(PdsMigration $migration): PdsMigration
	{
		$this->verifyCar($migration);

		return $migration;
	}

	private function verifyCar(PdsMigration $migration): void
	{
		$store = $this->blobs;
		if ($store === null) {
			throw PdsMigrationException::unavailable('No blob store is configured for the export package.');
		}

		$path = $migration->checkpoint['car_path'] ?? null;
		$size = $migration->checkpoint['car_size'] ?? null;
		$sha256 = $migration->checkpoint['car_sha256'] ?? null;
		if (!is_string($path) || !is_int($size) || !is_string($sha256)) {
			throw PdsMigrationException::conflict('The move-out export manifest is incomplete.');
		}

		$bytes = $store->read($path);
		if (strlen($bytes) !== $size || hash('sha256', $bytes) !== $sha256) {
			throw PdsMigrationException::conflict('The move-out export failed its integrity check.');
		}
	}

	private function finish(PdsMigration $migration): PdsMigration
	{
		return $migration->with(
			$this->clock->now(),
			state: PdsMigrationState::Completed,
			step: self::STEP_DONE,
		);
	}

	/**
	 * @param array<string, mixed> $checkpoint
	 */
	private function save(
		PdsMigration $migration,
		string $step,
		array $checkpoint,
		?PdsMigrationState $state = null,
	): PdsMigration {
		$migration = $migration->with(
			$this->clock->now(),
			state: $state ?? $migration->state,
			step: $step,
			checkpoint: $checkpoint,
		);
		$this->migrations->save($migration);

		return $migration;
	}

	private function markFailed(string $id, string $error): void
	{
		// Stored last_error is shown back to the account owner and admins;
		// upstream messages can carry credentialed URLs or tokens.
		$error = ErrorRedactor::text($error, 500);
		$migration = $this->migrations->find($id);
		if ($migration === null || $migration->isTerminal()) {
			return;
		}

		$this->migrations->save($migration->with(
			$this->clock->now(),
			state: PdsMigrationState::Failed,
			lastError: $error,
		));
	}

	private function owned(string $localUserId, string $id): PdsMigration
	{
		$migration = $this->migrations->find(trim($id));
		if ($migration === null || $migration->localUserId !== $this->userId($localUserId)) {
			throw PdsMigrationException::notFound();
		}

		return $migration;
	}

	private function userId(string $localUserId): string
	{
		$localUserId = trim($localUserId);
		if ($localUserId === '') {
			throw PdsMigrationException::invalid('An authenticated local user is required.');
		}

		return $localUserId;
	}

	private function did(mixed $did): string
	{
		if (!is_string($did) || trim($did) === '') {
			throw PdsMigrationException::invalid('did is required.');
		}

		try {
			PdsDid::assertValid(trim($did));
		} catch (InvalidArgumentException $e) {
			throw PdsMigrationException::invalid($e->getMessage());
		}

		return trim($did);
	}

	private function handle(mixed $handle): string
	{
		if ($handle === null) {
			return '';
		}
		if (!is_string($handle)) {
			throw PdsMigrationException::invalid('handle must be a string.');
		}

		$handle = strtolower(trim($handle));
		if ($handle === '') {
			return '';
		}

		try {
			PdsHandle::assertValid($handle);
		} catch (InvalidArgumentException $e) {
			throw PdsMigrationException::invalid($e->getMessage());
		}

		return $handle;
	}

	private function peerUrl(mixed $peer): string
	{
		if (!is_string($peer)) {
			throw PdsMigrationException::invalid('peer is required.');
		}

		$peer = rtrim(trim($peer), '/');
		$parts = parse_url($peer);
		if ($peer === ''
			|| strlen($peer) > self::MAX_PEER_URL
			|| $parts === false
			|| !isset($parts['scheme'], $parts['host'])
			|| !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
			|| isset($parts['user'])
			|| isset($parts['pass'])
			|| isset($parts['query'])
			|| isset($parts['fragment'])
		) {
			throw PdsMigrationException::invalid('peer must be an absolute http(s) URL without credentials.');
		}

		return $peer;
	}

	private function optionalPeer(mixed $peer): string
	{
		if ($peer === null || (is_string($peer) && trim($peer) === '')) {
			return '';
		}

		return $this->peerUrl($peer);
	}

	private function assertDidNotHosted(string $did): void
	{
		try {
			$this->pds->resolveDid($did);
		} catch (PdsError $e) {
			if ($e->error === 'RepoNotFound' || $e->error === 'DidNotFound') {
				return;
			}

			throw $e;
		}

		throw PdsMigrationException::conflict('That DID is already hosted by this PDS.');
	}

	private function peerBase(PdsMigration $migration): string
	{
		$peer = $migration->checkpoint['peer'] ?? $migration->peer;
		if (!is_string($peer) || $peer === '') {
			throw PdsMigrationException::invalid('The migration has no peer PDS.');
		}

		return rtrim($peer, '/');
	}

	private function pdsUrl(): string
	{
		try {
			return PdsConfig::publicUrl($this->config);
		} catch (InvalidArgumentException) {
			throw PdsMigrationException::unavailable('atproto.pds.public_url is not configured.');
		}
	}

	private function fetch(string $url, int $maxBytes): HttpResponse
	{
		$http = $this->http;
		if ($http === null) {
			throw PdsMigrationException::unavailable('No outbound HTTP transport is configured.');
		}

		// The peer URL is checkpoint-/user-supplied and the body can be tens
		// of megabytes: pin to guard-validated addresses and enforce the cap
		// while streaming (requestBounded), never after buffering it whole.
		// Without a bounded client or a guard the transfer refuses to run.
		if (!$http instanceof BoundedHttpClient || $this->targetGuard === null) {
			throw PdsMigrationException::unavailable('No guarded outbound HTTP transport is configured.');
		}

		try {
			$addresses = $this->targetGuard->addressesFor($url);
		} catch (RemoteFetchException) {
			throw PdsMigrationException::upstream('The peer PDS destination is not allowed.');
		}

		if ($addresses === []) {
			throw PdsMigrationException::upstream('The peer PDS destination could not be pinned safely.');
		}

		try {
			$response = $http->requestBounded('GET', $url, ['Accept' => '*/*'], '', 30, $maxBytes, $addresses);
		} catch (ResponseLimitExceededException) {
			throw PdsMigrationException::upstream('The peer PDS response exceeds the migration size limit.');
		} catch (HttpClientException) {
			throw PdsMigrationException::upstream('The peer PDS could not be fetched.');
		}

		if (!$response->isSuccessful()) {
			throw PdsMigrationException::upstream('The peer PDS answered HTTP ' . $response->status . '.');
		}

		return $response;
	}

	/**
	 * @param array<string, mixed> $document
	 */
	private static function documentHasPdsEndpoint(array $document, string $endpoint): bool
	{
		$services = $document['service'] ?? null;
		if (!is_array($services)) {
			return false;
		}

		foreach ($services as $service) {
			if (!is_array($service)) {
				continue;
			}
			if (($service['type'] ?? null) === 'AtprotoPersonalDataServer'
				&& ($service['serviceEndpoint'] ?? null) === $endpoint
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $document
	 */
	private static function documentHasVerificationKey(array $document, string $multibase): bool
	{
		$methods = $document['verificationMethod'] ?? null;
		if (!is_array($methods)) {
			return false;
		}

		foreach ($methods as $method) {
			if (is_array($method) && ($method['publicKeyMultibase'] ?? null) === $multibase) {
				return true;
			}
		}

		return false;
	}
}
