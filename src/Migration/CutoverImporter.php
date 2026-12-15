<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

use AlohaSocial\Core\Domain\Atproto\Pds\PdsBlob;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsCommit;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsEvent;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsIdentity;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsKey;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcOperation;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRecord;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Federation\ActivityLog;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\Follower;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\ImportableJobQueue;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Protocol\Atproto\Repository\DagCbor;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use JsonException;
use Throwable;

use function array_diff;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function base64_decode;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function array_filter;
use function json_decode;
use function sort;
use function usort;

use const JSON_THROW_ON_ERROR;

/**
 * Imports a validated neutral cutover export into core repositories.
 *
 * The importer is deliberately a thin, restartable funnel around the
 * validator: validation runs first and a failing export writes
 * nothing. Writes themselves are per-record repository operations
 * over the PdsRepository port, guarded by existence checks so a
 * re-run after a crash skips what is already identical instead of
 * duplicating it. When the host provides a transaction runner the
 * whole import runs inside it, so a destination conflict rolls
 * every write of the run back; without one, records imported before
 * the conflict stay and a re-run converges once the export is fixed.
 *
 * PLC operations and blobs are single-record writes. Identities
 * import through the repository's atomic `createIdentity` when the
 * export carries the complete genesis (both keys, the genesis
 * commit, the repository blocks) and post-genesis commits replay
 * in sequence order through `applyCommit` — puts/deletes derived
 * from each commit's exported firehose event, record bytes from
 * the exported blocks, blob references re-derived from the
 * replayed records — advancing the head to the exported one.
 * Anything the export does not carry whole (a genesis, a commit
 * event, a record block) stops that DID's import at a consistent
 * boundary and is reported deferred, never silently skipped:
 * every section present in the export is either imported or named
 * in the report. Account-deletion events replay last, tearing
 * the identity down through the repository port after its
 * commits, blobs and references landed. The social v1 sections
 * (posts, followers, following, activity log, queue) import
 * through their own ports when the host provides them; without a
 * port (or, for the queue, without an importable queue or a full
 * job payload on the row) they are reported deferred. Accounts
 * are host-owned (ADR 0006) and never written by the core
 * importer.
 */
final class CutoverImporter
{
	/** Sections this slice can write when their prerequisites are present. */
	private const IMPORTED_SECTIONS = [
		'atproto_pds_identities',
		'atproto_pds_keys',
		'atproto_pds_commits',
		'atproto_pds_blocks',
		'atproto_pds_records',
		'atproto_pds_events',
		'atproto_pds_blob_refs',
		'atproto_pds_sequences',
		'atproto_pds_plc_operations',
		'atproto_pds_blobs',
		'posts',
		'followers',
		'following',
		'queue',
		'activity_log',
	];

	public function __construct(
		private readonly CutoverValidator $validator,
		private readonly PdsRepository $pds,
		private readonly ?TransactionRunner $transactions = null,
		private readonly ?PostRepository $posts = null,
		private readonly ?FollowerRepository $followers = null,
		private readonly ?FollowingRepository $following = null,
		private readonly ?ActivityLog $activityLog = null,
		private readonly ?JobQueue $queue = null,
	) {
	}

	/**
	 * @throws InvalidMigrationDatasetException when the export is not even
	 *                                          structurally readable (validator schema errors)
	 * @throws JsonException on malformed JSON (via the validator)
	 */
	public function importJson(string $json, string $source = '<memory>'): CutoverImportReport
	{
		$validation = $this->validator->validateJson($json, $source);
		if (!$validation->passed()) {
			return CutoverImportReport::rejected($validation);
		}

		$dataset = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($dataset)) {
			return CutoverImportReport::rejected($validation);
		}

		$work = fn (): CutoverImportReport => $this->importDataset($dataset, $validation);
		if ($this->transactions === null) {
			return $work();
		}

		try {
			return $this->transactions->transaction($work);
		} catch (CutoverImportConflictException $exception) {
			return new CutoverImportReport(
				$validation,
				[],
				[],
				$exception->conflicts,
				$this->deferredSections($dataset),
				true,
			);
		}
	}

	/**
	 * @param array<string, mixed> $dataset a decoded export the validator has passed
	 */
	private function importDataset(array $dataset, MigrationReport $validation): CutoverImportReport
	{
		$sections = [
			'atproto_pds_identities',
			'atproto_pds_keys',
			'atproto_pds_commits',
			'atproto_pds_blocks',
			'atproto_pds_records',
			'atproto_pds_events',
			'atproto_pds_blob_refs',
			'atproto_pds_sequences',
			'atproto_pds_plc_operations',
			'atproto_pds_blobs',
			'posts',
			'followers',
			'following',
			'queue',
			'activity_log',
		];
		$imported = array_fill_keys($sections, 0);
		$skipped = array_fill_keys($sections, 0);
		$conflicts = [];

		// Identities first: `createIdentity` initializes the repository
		// (in-memory implementations reset per-DID state), so PLC
		// operations imported afterwards must not be wiped by it.
		$identityDeferred = $this->importIdentities($dataset, $imported, $skipped, $conflicts);
		$replay = $this->replayCommits($dataset, $imported, $skipped, $conflicts);
		$replayDeferred = $replay['deferred'];
		$blobReferencesDeferred = $this->reconcileBlobReferences($dataset, $imported, $skipped, $conflicts, $replay['byDid']);

		$operations = [];
		foreach ($this->rows($dataset, 'atproto_pds_plc_operations') as $row) {
			$operations[] = $row;
		}
		usort(
			$operations,
			static fn (array $a, array $b): int => [$a['did'], $a['seq']] <=> [$b['did'], $b['seq']],
		);
		foreach ($operations as $row) {
			$did = (string) $row['did'];
			$cid = (string) $row['cid'];
			$seq = (int) $row['seq'];
			$existing = $this->pds->plcOperationByCid($did, $cid);
			if ($existing !== null) {
				if ($existing->seq === $seq) {
					$skipped['atproto_pds_plc_operations']++;

					continue;
				}
				$conflicts[] = 'PLC operation ' . $did . ' ' . $cid
					. ' already exists with seq ' . $existing->seq . ' (export seq ' . $seq . ').';

				continue;
			}
			$bytes = base64_decode((string) $row['operation_cbor'], true);
			if ($bytes === false || $bytes === '') {
				$conflicts[] = 'PLC operation ' . $did . ' ' . $cid . ' has no decodable bytes.';

				continue;
			}
			$this->pds->putPlcOperation(new PdsPlcOperation(
				$did,
				Cid::fromString($cid),
				$seq,
				$bytes,
				(string) $row['created_at'],
			));
			$imported['atproto_pds_plc_operations']++;
		}

		foreach ($this->rows($dataset, 'atproto_pds_blobs') as $row) {
			$did = (string) $row['did'];
			$cid = (string) $row['cid'];
			$existing = $this->pds->blob($did, $cid);
			if ($existing !== null) {
				if ($existing->mimeType === (string) $row['mime_type'] && $existing->size === (int) $row['size']) {
					$skipped['atproto_pds_blobs']++;

					continue;
				}
				$conflicts[] = 'Blob ' . $did . ' ' . $cid . ' already exists with different metadata.';

				continue;
			}
			$this->pds->putBlob(new PdsBlob(
				$did,
				$cid,
				(string) $row['mime_type'],
				(int) $row['size'],
				(string) $row['created_at'],
			));
			$imported['atproto_pds_blobs']++;
		}

		// Deletions replay after every other write for the DID (commits,
		// references, PLC operations, blobs), so the teardown removes
		// the final state; sequences restore last of all.
		$deletionDeferred = $this->replayDeletions($dataset, $imported, $skipped, $replay['byDid']);
		$this->importSequences($dataset, $imported, $skipped);

		$postsDeferred = $this->importPosts($dataset, $imported, $skipped, $conflicts);
		$followersDeferred = $this->importFollowers($dataset, $imported, $skipped, $conflicts);
		$followingDeferred = $this->importFollowing($dataset, $imported, $skipped, $conflicts);
		$activityLogDeferred = $this->importActivityLog($dataset, $imported, $skipped);
		$queueDeferred = $this->importQueue($dataset, $imported, $skipped);

		$extraDeferred = [];
		if ($identityDeferred) {
			foreach (['atproto_pds_identities', 'atproto_pds_keys', 'atproto_pds_commits', 'atproto_pds_blocks'] as $section) {
				if (array_key_exists($section, $dataset)) {
					$extraDeferred[] = $section;
				}
			}
		}
		if ($replayDeferred) {
			foreach (['atproto_pds_commits', 'atproto_pds_records', 'atproto_pds_events', 'atproto_pds_blocks'] as $section) {
				if (array_key_exists($section, $dataset) && !in_array($section, $extraDeferred, true)) {
					$extraDeferred[] = $section;
				}
			}
		}
		if ($blobReferencesDeferred && array_key_exists('atproto_pds_blob_refs', $dataset)) {
			$extraDeferred[] = 'atproto_pds_blob_refs';
		}
		if ($deletionDeferred && array_key_exists('atproto_pds_events', $dataset) && !in_array('atproto_pds_events', $extraDeferred, true)) {
			$extraDeferred[] = 'atproto_pds_events';
		}
		if ($postsDeferred && array_key_exists('posts', $dataset)) {
			$extraDeferred[] = 'posts';
		}
		if ($followersDeferred && array_key_exists('followers', $dataset)) {
			$extraDeferred[] = 'followers';
		}
		if ($followingDeferred && array_key_exists('following', $dataset)) {
			$extraDeferred[] = 'following';
		}
		if ($activityLogDeferred && array_key_exists('activity_log', $dataset)) {
			$extraDeferred[] = 'activity_log';
		}
		if ($queueDeferred && array_key_exists('queue', $dataset)) {
			$extraDeferred[] = 'queue';
		}

		$report = new CutoverImportReport(
			$validation,
			$imported,
			$skipped,
			$conflicts,
			$this->deferredSections($dataset, $extraDeferred),
		);

		if ($conflicts !== [] && $this->transactions !== null) {
			throw new CutoverImportConflictException($conflicts);
		}

		return $report;
	}

	/**
	 * @param array<string, mixed> $dataset
	 * @return list<array<string, mixed>>
	 */
	private function rows(array $dataset, string $field): array
	{
		$rows = $dataset[$field] ?? [];

		return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
	}

	/**
	 * Recreate identities whose complete genesis the export carries:
	 * both keys, the genesis commit the identity head points at, and
	 * the repository blocks. Anything less stays deferred (reported
	 * by the caller) instead of creating a half-usable identity.
	 * Identical existing identities are skipped; a DID that already
	 * exists with different state is a conflict.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 * @return bool true when identity-related sections remain deferred
	 */
	private function importIdentities(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$identityRows = $this->rows($dataset, 'atproto_pds_identities');
		$keyRows = $this->rows($dataset, 'atproto_pds_keys');
		$commitRows = $this->rows($dataset, 'atproto_pds_commits');
		$blockRows = $this->rows($dataset, 'atproto_pds_blocks');

		if ($identityRows === []) {
			return $keyRows !== [] || $commitRows !== [] || $blockRows !== [];
		}

		$keysById = [];
		foreach ($keyRows as $keyRow) {
			$keysById[(string) ($keyRow['id'] ?? '')] = $keyRow;
		}

		$commitsByDid = [];
		foreach ($commitRows as $commitRow) {
			$commitsByDid[(string) ($commitRow['did'] ?? '')][] = $commitRow;
		}
		foreach ($commitsByDid as &$commitsForDid) {
			usort(
				$commitsForDid,
				static fn (array $a, array $b): int => ((int) ($a['seq'] ?? 0)) <=> ((int) ($b['seq'] ?? 0)),
			);
		}
		unset($commitsForDid);

		$blocksByDid = [];
		foreach ($blockRows as $blockRow) {
			$bytes = base64_decode((string) ($blockRow['block_cbor'] ?? ''), true);
			if ($bytes !== false && $bytes !== '') {
				$blocksByDid[(string) ($blockRow['did'] ?? '')][(string) ($blockRow['cid'] ?? '')] = $bytes;
			}
		}

		$deferred = false;
		foreach ($identityRows as $row) {
			$did = (string) $row['did'];
			$signingRow = $keysById[(string) $row['signing_key_id']] ?? null;
			$rotationRow = $keysById[(string) $row['rotation_key_id']] ?? null;
			$genesis = null;
			foreach ($commitsByDid[$did] ?? [] as $commitRow) {
				$prevCid = $commitRow['prev_cid'];
				if ($prevCid === null || $prevCid === '') {
					$genesis = $commitRow;

					break;
				}
			}
			$blocks = $blocksByDid[$did] ?? [];
			$headCid = isset($row['head_cid']) && is_string($row['head_cid']) && $row['head_cid'] !== ''
				? $row['head_cid']
				: null;

			$existing = $this->pds->identityByDid($did);
			if ($existing !== null) {
				$matches = $existing->localUserId === (string) $row['local_user_id']
					&& $existing->handle === (string) $row['handle']
					&& $existing->signingKeyId === (string) $row['signing_key_id']
					&& $existing->rotationKeyId === (string) $row['rotation_key_id']
					&& $existing->head?->toString() === $headCid
					&& $existing->headRev === (($row['head_rev'] ?? null) === null ? null : (string) $row['head_rev'])
					&& $existing->seq === (int) $row['seq'];
				if ($matches) {
					$skipped['atproto_pds_identities']++;
					$skipped['atproto_pds_keys'] += ($signingRow !== null ? 1 : 0) + ($rotationRow !== null ? 1 : 0);
					$skipped['atproto_pds_commits'] += $genesis !== null ? 1 : 0;
					$skipped['atproto_pds_blocks'] += count($blocks);

					continue;
				}
				$conflicts[] = 'Identity ' . $did . ' already exists with different state.';

				continue;
			}

			$commitBytes = $genesis !== null
				? base64_decode((string) ($genesis['commit_cbor'] ?? ''), true)
				: false;
			if (
				$signingRow === null || $rotationRow === null
				|| (string) ($signingRow['did'] ?? '') !== $did
				|| (string) ($rotationRow['did'] ?? '') !== $did
				|| ($signingRow['role'] ?? null) !== PdsKey::ROLE_SIGNING
				|| ($rotationRow['role'] ?? null) !== PdsKey::ROLE_ROTATION
				|| $genesis === null
				|| $blocks === []
				|| $commitBytes === false || $commitBytes === ''
			) {
				$deferred = true;

				continue;
			}

			// The identity is created at its genesis head; the commit
			// replay below advances it to the exported head.
			$this->pds->createIdentity(
				new PdsIdentity(
					(string) $row['local_user_id'],
					$did,
					(string) $row['handle'],
					(string) $row['signing_key_id'],
					(string) $row['rotation_key_id'],
					Cid::fromString((string) $genesis['cid']),
					(string) $genesis['rev'],
					(int) $genesis['seq'],
					(string) $row['created_at'],
					(string) $genesis['created_at'],
				),
				$this->keyFromRow($signingRow),
				$this->keyFromRow($rotationRow),
				null,
				new PdsCommit(
					$did,
					Cid::fromString((string) $genesis['cid']),
					(int) $genesis['seq'],
					(string) $genesis['rev'],
					Cid::fromString((string) $genesis['data_cid']),
					null,
					(string) $genesis['signing_key_id'],
					$commitBytes,
					(string) $genesis['created_at'],
				),
				$blocks,
			);
			$imported['atproto_pds_identities']++;
			$imported['atproto_pds_keys'] += 2;
			$imported['atproto_pds_commits']++;

			$imported['atproto_pds_blocks'] += count($blocks);
		}

		return $deferred;
	}

	/**
	 * Replay post-genesis commits in sequence order through the
	 * repository's atomic `applyCommit`, deriving puts/deletes from
	 * the exported firehose event for each commit and record bytes
	 * from the exported blocks (falling back to the final record
	 * snapshot when its CID still matches). Blob references are
	 * re-derived from the replayed record bytes exactly as the
	 * native service derives them. A commit whose event or record
	 * bytes are not in the export stops the replay for that DID:
	 * the remainder stays deferred instead of skipping ahead in a
	 * chain that must link. Already-applied commits are skipped, so
	 * re-runs converge. Account-deletion events are not replayed.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 * @return array{deferred: bool, byDid: array<string, bool>} overall deferred flag and per-DID deferred flags (the blob-reference reconciliation only runs for DIDs whose replay completed)
	 */
	private function replayCommits(array $dataset, array &$imported, array &$skipped, array &$conflicts): array
	{
		$commitRows = $this->rows($dataset, 'atproto_pds_commits');
		$eventRows = $this->rows($dataset, 'atproto_pds_events');
		$recordRows = $this->rows($dataset, 'atproto_pds_records');
		if ($commitRows === []) {
			return ['deferred' => $eventRows !== [] || $recordRows !== [], 'byDid' => []];
		}

		$deferred = false;

		$blocksByDid = [];
		foreach ($this->rows($dataset, 'atproto_pds_blocks') as $blockRow) {
			$bytes = base64_decode((string) ($blockRow['block_cbor'] ?? ''), true);
			if ($bytes !== false && $bytes !== '') {
				$blocksByDid[(string) ($blockRow['did'] ?? '')][(string) ($blockRow['cid'] ?? '')] = $bytes;
			}
		}

		$eventsByCommit = [];
		foreach ($eventRows as $eventRow) {
			$commitCid = (string) ($eventRow['commit_cid'] ?? '');
			if ($commitCid !== '') {
				$eventsByCommit[$commitCid] = $eventRow;
			}
		}

		$finalRecords = [];
		foreach ($recordRows as $recordRow) {
			$key = (string) ($recordRow['did'] ?? '') . "\0" . (string) ($recordRow['collection'] ?? '') . "\0" . (string) ($recordRow['rkey'] ?? '');
			$finalRecords[$key] = $recordRow;
		}

		$identityHeadsByDid = [];
		foreach ($this->rows($dataset, 'atproto_pds_identities') as $identityRow) {
			if (isset($identityRow['head_cid']) && is_string($identityRow['head_cid'])) {
				$identityHeadsByDid[(string) ($identityRow['did'] ?? '')] = $identityRow['head_cid'];
			}
		}

		$commitsByDid = [];
		foreach ($commitRows as $commitRow) {
			$commitsByDid[(string) ($commitRow['did'] ?? '')][] = $commitRow;
		}
		foreach ($commitsByDid as &$commitsForDid) {
			usort(
				$commitsForDid,
				static fn (array $a, array $b): int => ((int) ($a['seq'] ?? 0)) <=> ((int) ($b['seq'] ?? 0)),
			);
		}
		unset($commitsForDid);

		$deferredByDid = [];
		foreach ($commitsByDid as $did => $commitsForDid) {
			$deferredByDid[$did] = false;
			$identity = $this->pds->identityByDid($did);
			if ($identity === null) {
				$deferred = true;
				$deferredByDid[$did] = true;

				continue;
			}
			$existingCids = [];
			foreach ($this->pds->commits($did) as $storedCommit) {
				$existingCids[$storedCommit->cid->toString()] = true;
			}
			$expectedPrev = $identity->head?->toString();

			foreach ($commitsForDid as $commitRow) {
				$cid = (string) $commitRow['cid'];
				$prevCid = $commitRow['prev_cid'];
				if ($prevCid === null || $prevCid === '') {
					// Genesis: counted by the identity step.
					continue;
				}
				$prevCidString = (string) $prevCid;
				$eventRow = $eventsByCommit[$cid] ?? null;
				if (isset($existingCids[$cid])) {
					$skipped['atproto_pds_commits']++;
					if ($eventRow !== null) {
						$skipped['atproto_pds_events']++;
					}
					if ($eventRow !== null && is_array($eventRow['ops'] ?? null)) {
						foreach ($eventRow['ops'] as $op) {
							if (is_array($op) && (($op['action'] ?? null) === 'create' || ($op['action'] ?? null) === 'update')) {
								$skipped['atproto_pds_records']++;
							}
					}
					}
					$expectedPrev = $cid;

					continue;
				}
				if ($prevCidString !== $expectedPrev) {
					$conflicts[] = 'Commit chain for ' . $did . ' diverges at commit ' . $cid
						.' (export prev ' . $prevCidString . ', repository head ' . ($expectedPrev ?? '(none)') . ').';
					$deferred = true;
				$deferredByDid[$did] = true;

					break;
			}
			if ($eventRow === null) {
				$deferred = true;
				$deferredByDid[$did] = true;

				break;
			}
			$replay = $this->replayableCommit($did, $commitRow, $eventRow, $blocksByDid[$did] ?? [], $finalRecords);
			if ($replay === null) {
				$deferred = true;
				$deferredByDid[$did] = true;

				break;
			}
			[$puts, $deletes, $event, $commitObject, $blocks] = $replay;
			$updated = $identity->withHead(Cid::fromString($cid), (string) $commitRow['rev'], (int) $commitRow['seq'], (string) $commitRow['created_at']);
			$this->pds->applyCommit($updated, $commitObject, $blocks, $puts, $deletes, $event, $this->blobReferencesOfPuts($puts));
			$imported['atproto_pds_commits']++;
			$imported['atproto_pds_events']++;
			$imported['atproto_pds_records'] += count($puts);
			$identity = $this->pds->identityByDid($did) ?? $updated;
			$expectedPrev = $cid;
			$existingCids[$cid] = true;
		}
			$exportedHead = $identityHeadsByDid[$did] ?? null;
			if ($exportedHead !== null && $exportedHead !== '' && $exportedHead !== $expectedPrev) {
				// The exported head is a later commit the replay did not
				// reach (missing from the export, or stopped early).
				$deferred = true;
				$deferredByDid[$did] = true;
			}
		}

		return ['deferred' => $deferred, 'byDid' => $deferredByDid];
	}

	/**
	 * Build the applyCommit arguments for one commit from its exported
	 * event, or null when the export does not carry everything the
	 * replay needs (record bytes, decodable commit bytes).
	 *
	 * @param array<string, mixed> $commitRow
	 * @param array<string, mixed> $eventRow
	 * @param array<string, string> $blocksByDid CID => block bytes for this DID
	 * @param array<string, array<string, mixed>> $finalRecords
	 * @return ?array{list<PdsRecord>, list<array{0: string, 1: string}>, PdsEvent, PdsCommit, array<string, string>}
	 */
	private function replayableCommit(string $did, array $commitRow, array $eventRow, array $blocksByDid, array $finalRecords): ?array
	{
		$commitBytes = base64_decode((string) ($commitRow['commit_cbor'] ?? ''), true);
		if ($commitBytes === false || $commitBytes === '') {
			return null;
		}
		$ops = $eventRow['ops'] ?? null;
		if (!is_array($ops)) {
			return null;
		}

		$puts = [];
		$deletes = [];
		$eventOps = [];
		foreach ($ops as $op) {
			if (!is_array($op)) {
				return null;
			}
			$action = (string) ($op['action'] ?? '');
			$path = (string) ($op['path'] ?? '');
			$parts = explode('/', $path);
			if (count($parts) !== 2) {
				return null;
			}
			[$collection, $rkey] = $parts;
			$eventOp = ['action' => $action, 'path' => $path];
			if (isset($op['cid']) && is_string($op['cid'])) {
				$eventOp['cid'] = $op['cid'];
			}
			$eventOps[] = $eventOp;
			if ($action === 'delete') {
				$deletes[] = [$collection, $rkey];

				continue;
			}
			if ($action !== 'create' && $action !== 'update') {
				return null;
			}
			$recordCid = isset($op['cid']) && is_string($op['cid']) ? $op['cid'] : '';
			$createdAt = (string) ($commitRow['created_at'] ?? '');
			$updatedAt = $createdAt;
			$bytes = $blocksByDid[$recordCid] ?? null;
			$finalRow = $finalRecords[$did . "\0" . $collection . "\0" . $rkey] ?? null;
			if ($finalRow !== null && (string) ($finalRow['cid'] ?? '') === $recordCid) {
				$bytes ??= base64_decode((string) ($finalRow['record_cbor'] ?? ''), true) ?: null;
				$createdAt = (string) ($finalRow['created_at'] ?? $createdAt);
				$updatedAt = (string) ($finalRow['updated_at'] ?? $updatedAt);
			}
			if ($bytes === null || $bytes === '' || $recordCid === '') {
				return null;
			}
			$puts[] = new PdsRecord($did, $collection, $rkey, Cid::fromString($recordCid), $bytes, $createdAt, $updatedAt);
		}

		$blocks = [];
		foreach ($puts as $put) {
			$blocks[$put->cid->toString()] = $put->cbor;
		}
		$dataCid = (string) ($commitRow['data_cid'] ?? '');
		if (isset($blocksByDid[$dataCid])) {
			$blocks[$dataCid] = $blocksByDid[$dataCid];
		}
		$blocks[(string) ($commitRow['cid'] ?? '')] = $commitBytes;

		$eventBlocks = base64_decode((string) ($eventRow['blocks'] ?? ''), true);
		$blobs = [];
		if (is_array($eventRow['blobs'] ?? null)) {
			foreach ($eventRow['blobs'] as $blobCid) {
				if (is_string($blobCid)) {
					$blobs[] = $blobCid;
				}
			}
		}
		$event = new PdsEvent(
			0,
			$did,
			(string) ($commitRow['cid'] ?? ''),
			(string) ($commitRow['rev'] ?? ''),
			(string) ($eventRow['since_rev'] ?? ''),
			$eventOps,
			$eventBlocks === false ? '' : $eventBlocks,
			$blobs,
			(string) ($eventRow['created_at'] ?? ''),
		);

		$commit = new PdsCommit(
			$did,
			Cid::fromString((string) ($commitRow['cid'] ?? '')),
			(int) ($commitRow['seq'] ?? 0),
			(string) ($commitRow['rev'] ?? ''),
			Cid::fromString($dataCid),
			isset($commitRow['prev_cid']) && is_string($commitRow['prev_cid']) && $commitRow['prev_cid'] !== '' ? Cid::fromString($commitRow['prev_cid']) : null,
			(string) ($commitRow['signing_key_id'] ?? ''),
			$commitBytes,
			(string) ($commitRow['created_at'] ?? ''),
		);

		return [$puts, $deletes, $event, $commit, $blocks];
	}

	/**
	 * @param list<PdsRecord> $puts
	 * @return list<array{collection: string, rkey: string, recordCid: string, cids: list<string>}>
	 */
	private function blobReferencesOfPuts(array $puts): array
	{
		$references = [];
		foreach ($puts as $put) {
			try {
				$value = DagCbor::decode($put->cbor);
			} catch (Throwable) {
				continue;
			}
			if (!is_array($value)) {
				continue;
			}
			$cids = $this->blobCidsOf($value);
			if ($cids !== []) {
				$references[] = [
					'collection' => $put->collection,
					'rkey' => $put->rkey,
					'recordCid' => $put->cid->toString(),
					'cids' => $cids,
				];
			}
		}

		return $references;
	}

	/**
	 * @param array<mixed> $value
	 * @return list<string>
	 */
	private function blobCidsOf(array $value): array
	{
		if (($value['$type'] ?? null) === 'blob' && ($value['ref'] ?? null) instanceof Cid) {
			return [$value['ref']->toString()];
		}
		$cids = [];
		foreach ($value as $child) {
			if (is_array($child)) {
				foreach ($this->blobCidsOf($child) as $cid) {
					$cids[$cid] = true;
				}
			}
		}

		return array_keys($cids);
	}

	/**
	 * Final blob-reference reconciliation against the exported
	 * `atproto_pds_blob_refs`: for every DID whose replay completed
	 * and whose head reached the exported head, each exported
	 * reference is indexed through the repository's guarded
	 * backfill write (a no-op when the record is not at the exported
	 * CID — reported as a conflict here, since the replay claims to
	 * be complete). DIDs are marked backfill-ready only when their
	 * references reconciled without conflicts, so the service-side
	 * lazy backfill never rescans a fully imported repository.
	 * Incomplete DIDs stay deferred.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 * @param array<string, bool> $replayDeferredByDid
	 * @return bool true when any reference remains deferred
	 */
	private function reconcileBlobReferences(array $dataset, array &$imported, array &$skipped, array &$conflicts, array $replayDeferredByDid): bool
	{
		$refRows = $this->rows($dataset, 'atproto_pds_blob_refs');
		if ($refRows === []) {
			return false;
		}

		$headsByDid = [];
		foreach ($this->rows($dataset, 'atproto_pds_identities') as $identityRow) {
			if (isset($identityRow['head_cid']) && is_string($identityRow['head_cid'])) {
				$headsByDid[(string) ($identityRow['did'] ?? '')] = $identityRow['head_cid'];
			}
		}

		$refsByDid = [];
		foreach ($refRows as $refRow) {
			$refsByDid[(string) ($refRow['did'] ?? '')][] = $refRow;
		}

		$deferred = false;
		foreach ($refsByDid as $did => $refsForDid) {
			if ($replayDeferredByDid[$did] ?? false) {
				$deferred = true;

				continue;
			}
			$identity = $this->pds->identityByDid($did);
			if ($identity === null) {
				$deferred = true;

				continue;
			}
			$exportedHead = $headsByDid[$did] ?? null;
			if ($exportedHead !== null && $exportedHead !== '' && $identity->head?->toString() !== $exportedHead) {
				$deferred = true;

				continue;
			}

			// Representative reference per CID before this run, for the
			// imported/skipped accounting (the write itself is idempotent).
			$present = [];
			$cursor = null;
			while (true) {
				$page = $this->pds->blobReferencePage($did, 500, $cursor);
				if ($page === []) {
					break;
				}
				foreach ($page as $reference) {
					$present[$reference->cid] = $reference->recordUri;
					$cursor = $reference->cid;
				}
				if (count($page) < 500) {
					break;
				}
			}

			$conflictsBefore = count($conflicts);
			foreach ($refsForDid as $refRow) {
				$cid = (string) $refRow['cid'];
				$collection = (string) $refRow['collection'];
				$rkey = (string) $refRow['rkey'];
				$recordCid = (string) $refRow['record_cid'];
				$record = $this->pds->record($did, $collection, $rkey);
				if ($record === null || $record->cid->toString() !== $recordCid) {
					$conflicts[] = 'Blob reference ' . $did . ' ' . $cid . ' for ' . $collection . '/' . $rkey
						.' points at a record that is not at the exported CID in the destination.';

					continue;
				}
				$already = ($present[$cid] ?? null) === ('at://' . $did . '/' . $collection . '/' . $rkey);
				$this->pds->putBlobReferencesIfCurrent($did, $collection, $rkey, $recordCid, [$cid]);
				if ($already) {
					$skipped['atproto_pds_blob_refs']++;
				} else {
					$imported['atproto_pds_blob_refs']++;
					$present[$cid] = 'at://' . $did . '/' . $collection . '/' . $rkey;
				}
			}
			if (count($conflicts) === $conflictsBefore) {
				$this->pds->markBlobReferenceIndexReady($did);
			}
		}

		return $deferred;
	}

	/**
	 * Restore the exported named sequence values monotonically: a
	 * destination counter already past the exported value keeps its
	 * own (it has moved on since the export), a lower one is raised.
	 * Runs after the commit replay, whose renumbered events must not
	 * be overtaken by the exported firehose counter.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 */
	private function importSequences(array $dataset, array &$imported, array &$skipped): void
	{
		foreach ($this->rows($dataset, 'atproto_pds_sequences') as $row) {
			$name = (string) ($row['name'] ?? '');
			$value = (int) ($row['value'] ?? 0);
			if ($name === '') {
				continue;
			}
			if ($value > $this->pds->sequenceValue($name)) {
				$this->pds->raiseSequenceTo($name, $value);
				$imported['atproto_pds_sequences']++;
			} else {
				$skipped['atproto_pds_sequences']++;
			}
		}
	}

	/**
	 * Replay account-deletion events (rev '') last, after the DID's
	 * commits, references, PLC operations and blobs have landed:
	 * the teardown removes that final state and appends the
	 * deletion event to the firehose. A DID whose replay is
	 * incomplete, or that the export carries as an identity but
	 * the repository does not hold, stays deferred — deleting a
	 * never-imported identity would silently drop the difference.
	 * A DID the repository already no longer holds (re-import)
	 * counts as skipped.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param array<string, bool> $replayDeferredByDid
	 * @return bool true when any deletion remains deferred
	 */
	private function replayDeletions(array $dataset, array &$imported, array &$skipped, array $replayDeferredByDid): bool
	{
		$deletionsByDid = [];
		foreach ($this->rows($dataset, 'atproto_pds_events') as $eventRow) {
			if ((string) ($eventRow['rev'] ?? '') === '' && (string) ($eventRow['did'] ?? '') !== '') {
				$deletionsByDid[(string) $eventRow['did']][] = $eventRow;
			}
		}
		if ($deletionsByDid === []) {
			return false;
		}

		$exportedIdentityDids = [];
		foreach ($this->rows($dataset, 'atproto_pds_identities') as $identityRow) {
			$exportedIdentityDids[(string) ($identityRow['did'] ?? '')] = true;
		}

		$deferred = false;
		foreach ($deletionsByDid as $did => $deletionRows) {
			usort(
				$deletionRows,
				static fn (array $a, array $b): int => ((int) ($a['seq'] ?? 0)) <=> ((int) ($b['seq'] ?? 0)),
			);
			foreach ($deletionRows as $eventRow) {
				if ($replayDeferredByDid[$did] ?? false) {
					$deferred = true;

					continue;
				}
				if ($this->pds->identityByDid($did) !== null) {
					$this->pds->deleteIdentity($did, PdsEvent::accountDeleted(0, $did, (string) ($eventRow['created_at'] ?? '')));
					$imported['atproto_pds_events']++;
				} elseif (array_key_exists($did, $exportedIdentityDids)) {
					$deferred = true;
				} else {
					$skipped['atproto_pds_events']++;
				}
			}
		}

		return $deferred;
	}

	/**
	 * Import the v1 posts section through the post port. The export
	 * carries the post fields the domain stores; ActivityPub ids
	 * (note_url/create_id/delete_id) are derived by the protocol
	 * layer from the instance URL and are not stored. Attachment
	 * ids, revision and edited_at ride along when present (v2+).
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 * @return bool true when the section remains deferred (no port)
	 */
	private function importPosts(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'posts');
		if ($this->posts === null) {
			return $rows !== [];
		}

		$deferred = false;
		foreach ($rows as $row) {
			$visibility = Visibility::tryFrom((string) ($row['visibility'] ?? ''));
			if ($visibility === null) {
				$deferred = true;

				continue;
			}
			$attachmentIds = [];
			if (is_array($row['attachment_ids'] ?? null)) {
				foreach ($row['attachment_ids'] as $attachmentId) {
					if (is_string($attachmentId)) {
						$attachmentIds[] = $attachmentId;
					}
				}
			}
			$post = new Post(
				(string) $row['id'],
				(string) $row['author_id'],
				(string) $row['content'],
				$visibility,
				Time::parse((string) $row['published_at']),
				contentWarning: isset($row['content_warning']) && is_string($row['content_warning']) ? $row['content_warning'] : null,
				deletedAt: isset($row['deleted_at']) && is_string($row['deleted_at']) ? Time::parse($row['deleted_at']) : null,
				attachmentIds: $attachmentIds,
				editedAt: isset($row['edited_at']) && is_string($row['edited_at']) ? Time::parse($row['edited_at']) : null,
				revision: (int) ($row['revision'] ?? 1),
			);
			$existing = $this->posts->find($post->id);
			if ($existing === null) {
				$this->posts->insert($post);
				$imported['posts']++;
			} elseif ($this->samePost($existing, $post)) {
				$skipped['posts']++;
			} else {
				$conflicts[] = 'Post ' . $post->id . ' already exists with different content.';
			}
		}

		return $deferred;
	}

	private function samePost(Post $a, Post $b): bool
	{
		return $a->authorId === $b->authorId
			&& $a->content === $b->content
			&& $a->contentWarning === $b->contentWarning
			&& $a->visibility === $b->visibility
			&& Time::format($a->publishedAt) === Time::format($b->publishedAt)
			&& $this->sameNullableTime($a->deletedAt, $b->deletedAt)
			&& $this->sameNullableTime($a->editedAt, $b->editedAt)
			&& $a->revision === $b->revision
			&& $a->attachmentIds === $b->attachmentIds;
	}

	private function sameNullableTime(?DateTimeImmutable $a, ?DateTimeImmutable $b): bool
	{
		if ($a === null || $b === null) {
			return $a === $b;
		}

		return Time::format($a) === Time::format($b);
	}

	/**
	 * Import inbound followers (remote actors following local users).
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importFollowers(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'followers');
		if ($this->followers === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$follower = new Follower(
				(string) $row['id'],
				(string) $row['local_user_id'],
				(string) $row['actor_id'],
				(string) $row['inbox_url'],
				Time::parse((string) $row['followed_at']),
			);
			$existing = $this->followers->findByActor($follower->localUserId, $follower->actorId)
				?? $this->followers->find($follower->id);
			if ($existing === null) {
				$this->followers->insert($follower);
				$imported['followers']++;
			} elseif (
				$existing->id === $follower->id
				&& $existing->inboxUrl === $follower->inboxUrl
				&& Time::format($existing->followedAt) === Time::format($follower->followedAt)
			) {
				$skipped['followers']++;
			} else {
				$conflicts[] = 'Follower ' . $follower->localUserId . ' <- ' . $follower->actorId . ' already exists with different state.';
			}
		}

		return false;
	}

	/**
	 * Import outbound following edges (local users following actors).
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 * @param list<string> $conflicts
	 */
	private function importFollowing(array $dataset, array &$imported, array &$skipped, array &$conflicts): bool
	{
		$rows = $this->rows($dataset, 'following');
		if ($this->following === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			$actor = new FollowedActor(
				(string) $row['id'],
				(string) $row['local_user_id'],
				(string) $row['actor_id'],
				(string) $row['inbox_url'],
				Time::parse((string) $row['followed_at']),
				followActivityId: isset($row['follow_id']) && is_string($row['follow_id']) ? $row['follow_id'] : null,
			);
			$existing = $this->following->find($actor->localUserId, $actor->actorId)
				?? $this->following->findById($actor->id);
			if ($existing === null) {
				$this->following->insert($actor);
				$imported['following']++;
			} elseif (
				$existing->id === $actor->id
				&& $existing->inboxUrl === $actor->inboxUrl
				&& $existing->followActivityId === $actor->followActivityId
				&& Time::format($existing->followedAt) === Time::format($actor->followedAt)
			) {
				$skipped['following']++;
			} else {
				$conflicts[] = 'Following ' . $actor->localUserId . ' -> ' . $actor->actorId . ' already exists with different state.';
			}
		}

		return false;
	}

	/**
	 * Import the inbound activity replay log by claiming each exported
	 * activity id. The export carries no payload digest, so a claim
	 * that is already taken counts as skipped: identical and
	 * conflicting reuse cannot be told apart from the export alone.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 */
	private function importActivityLog(array $dataset, array &$imported, array &$skipped): bool
	{
		$rows = $this->rows($dataset, 'activity_log');
		if ($this->activityLog === null) {
			return $rows !== [];
		}

		foreach ($rows as $row) {
			if ($this->activityLog->claim((string) $row['activity_id'], Time::parse((string) $row['seen_at']))) {
				$imported['activity_log']++;
			} else {
				$skipped['activity_log']++;
			}
		}

		return false;
	}

	/**
	 * Restore queued jobs exactly as exported, through the importable
	 * queue capability. Rows without a full payload (the flattened
	 * v1 fields cannot reconstruct a runnable job) stay deferred, as
	 * does the whole section on queues without the capability.
	 *
	 * @param array<string, mixed> $dataset
	 * @param array<string, int> $imported
	 * @param array<string, int> $skipped
	 */
	private function importQueue(array $dataset, array &$imported, array &$skipped): bool
	{
		$rows = $this->rows($dataset, 'queue');
		if ($rows === []) {
			return false;
		}
		if (!$this->queue instanceof ImportableJobQueue) {
			return true;
		}

		$deferred = false;
		foreach ($rows as $row) {
			$rawPayload = $row['payload'] ?? null;
			if (!is_array($rawPayload)) {
				$deferred = true;

				continue;
			}
			$payload = [];
			foreach ($rawPayload as $key => $value) {
				if (is_string($key)) {
					$payload[$key] = $value;
				}
			}
			$job = new Job(
				(string) $row['id'],
				(string) $row['type'],
				$payload,
				Time::parse((string) $row['available_at']),
				(int) ($row['attempts'] ?? 0),
			);
			$deadAt = isset($row['dead_at']) && is_string($row['dead_at']) ? Time::parse($row['dead_at']) : null;
			if ($this->queue->pushImported($job, $deadAt)) {
				$imported['queue']++;
			} else {
				$skipped['queue']++;
			}
		}

		return $deferred;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function keyFromRow(array $row): PdsKey
	{
		return new PdsKey(
			(string) $row['id'],
			(string) $row['local_user_id'],
			(string) $row['did'],
			(string) $row['role'],
			(string) $row['sealed_private_key'],
			(string) $row['public_key'],
			(string) $row['public_key_multibase'],
			(bool) ($row['active'] ?? false),
			(string) $row['created_at'],
			isset($row['retired_at']) && is_string($row['retired_at']) ? $row['retired_at'] : null,
		);
	}

	/**
	 * Export sections this slice does not write, named explicitly so a
	 * cutover report can never silently drop a domain.
	 *
	 * @param array<string, mixed> $dataset
	 * @param list<string> $extraDeferred sections this slice could not write for this export
	 * @return list<string>
	 */
	private function deferredSections(array $dataset, array $extraDeferred = []): array
	{
		$handled = array_merge(
			['format', 'version', 'instance_url', 'counts'],
			self::IMPORTED_SECTIONS,
		);
		$deferred = array_values(array_diff(array_keys($dataset), $handled));
		foreach ($extraDeferred as $section) {
			if (!in_array($section, $deferred, true)) {
				$deferred[] = $section;
			}
		}
		sort($deferred, SORT_STRING);

		return $deferred;
	}
}
