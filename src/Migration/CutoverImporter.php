<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

use AlohaSocial\Core\Domain\Atproto\Pds\PdsBlob;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsCommit;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsIdentity;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsKey;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcOperation;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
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
use function in_array;
use function is_array;
use function is_string;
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
 * export carries the complete genesis: both keys, a genesis commit
 * the identity head points at, and the repository blocks. Exports
 * whose identities cannot be recreated whole are left deferred —
 * never partially created — and named in the report. Records,
 * commits after genesis, events and sequences still need their
 * replay composition and are reported as deferred rather than
 * silently skipped: every section present in the export is either
 * imported or named in the report. Accounts are host-owned
 * (ADR 0006) and never written by the core importer.
 */
final class CutoverImporter
{
	/** Sections this slice can write when their prerequisites are present. */
	private const IMPORTED_SECTIONS = [
		'atproto_pds_identities',
		'atproto_pds_keys',
		'atproto_pds_commits',
		'atproto_pds_blocks',
		'atproto_pds_plc_operations',
		'atproto_pds_blobs',
	];

	public function __construct(
		private readonly CutoverValidator $validator,
		private readonly PdsRepository $pds,
		private readonly ?TransactionRunner $transactions = null,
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
			'atproto_pds_plc_operations',
			'atproto_pds_blobs',
		];
		$imported = array_fill_keys($sections, 0);
		$skipped = array_fill_keys($sections, 0);
		$conflicts = [];

		// Identities first: `createIdentity` initializes the repository
		// (in-memory implementations reset per-DID state), so PLC
		// operations imported afterwards must not be wiped by it.
		$identityDeferred = $this->importIdentities($dataset, $imported, $skipped, $conflicts);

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

		$extraDeferred = [];
		if ($identityDeferred) {
			foreach (['atproto_pds_identities', 'atproto_pds_keys', 'atproto_pds_commits', 'atproto_pds_blocks'] as $section) {
				if (array_key_exists($section, $dataset)) {
					$extraDeferred[] = $section;
				}
			}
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
				|| $headCid === null
				|| $headCid !== (string) ($genesis['cid'] ?? '')
			) {
				$deferred = true;

				continue;
			}

			$this->pds->createIdentity(
				new PdsIdentity(
					(string) $row['local_user_id'],
					$did,
					(string) $row['handle'],
					(string) $row['signing_key_id'],
					(string) $row['rotation_key_id'],
					Cid::fromString($headCid),
					isset($row['head_rev']) && is_string($row['head_rev']) ? $row['head_rev'] : null,
					(int) $row['seq'],
					(string) $row['created_at'],
					(string) $row['updated_at'],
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
