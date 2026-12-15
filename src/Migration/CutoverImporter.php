<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

use AlohaSocial\Core\Domain\Atproto\Pds\PdsBlob;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcOperation;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use JsonException;
use Throwable;

use function array_diff;
use function array_keys;
use function array_map;
use function array_values;
use function base64_decode;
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
 * This first slice imports the two sections whose writes are
 * single-record and idempotent today: PLC operations and blobs.
 * Identities, keys, records, commits, events and sequences need
 * the genesis blocks / host-owned accounts around them and are
 * reported as deferred sections rather than silently skipped —
 * every section present in the export is either imported or named
 * in the report. Accounts are host-owned (ADR 0006) and never
 * written by the core importer.
 */
final class CutoverImporter
{
	/** Sections written by this slice. */
	private const IMPORTED_SECTIONS = ['atproto_pds_plc_operations', 'atproto_pds_blobs'];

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
		$imported = ['atproto_pds_plc_operations' => 0, 'atproto_pds_blobs' => 0];
		$skipped = ['atproto_pds_plc_operations' => 0, 'atproto_pds_blobs' => 0];
		$conflicts = [];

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

		$report = new CutoverImportReport(
			$validation,
			$imported,
			$skipped,
			$conflicts,
			$this->deferredSections($dataset),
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
	 * Export sections this slice does not write, named explicitly so a
	 * cutover report can never silently drop a domain.
	 *
	 * @param array<string, mixed> $dataset
	 * @return list<string>
	 */
	private function deferredSections(array $dataset): array
	{
		$handled = array_merge(
			['format', 'version', 'instance_url', 'counts'],
			self::IMPORTED_SECTIONS,
		);
		$deferred = array_values(array_diff(array_keys($dataset), $handled));
		sort($deferred, SORT_STRING);

		return $deferred;
	}
}
