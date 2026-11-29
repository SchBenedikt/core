<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Gif;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PDOException;
use Throwable;

use function array_map;
use function is_string;

/**
 * SQL-backed catalog for hosts that keep the GIF library in the core schema.
 *
 * `put`/`remove` are the write side a host admin adapter (or migration
 * tooling) uses; the core itself only reads through {@see GifCatalog}.
 */
final class PdoGifCatalog implements GifCatalog
{
	private const COLUMNS = 'slug, title, attachment_id, attribution, license, created_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function put(Gif $gif): void
	{
		$parameters = [
			'slug' => $gif->slug,
			'title' => $gif->title,
			'attachment_id' => $gif->attachmentId,
			'attribution' => $gif->attribution,
			'license' => $gif->license,
			'created_at' => Time::format($gif->createdAt),
		];

		// Find-then-write keeps the upsert portable across drivers.
		if ($this->exists($gif->slug)) {
			try {
				$this->db->execute(
					'UPDATE ' . GifSchema::TABLE
					. ' SET title = :title,'
					. ' attachment_id = :attachment_id,'
					. ' attribution = :attribution,'
					. ' license = :license,'
					. ' created_at = :created_at'
					. ' WHERE slug = :slug',
					$parameters,
				);
			} catch (Throwable $exception) {
				throw new DatabaseException('The GIF catalog entry could not be stored.', 0, $exception);
			}

			return;
		}

		try {
			$this->db->execute(
				'INSERT INTO ' . GifSchema::TABLE
				. ' (slug, title, attachment_id, attribution, license, created_at)'
				. ' VALUES (:slug, :title, :attachment_id, :attribution, :license, :created_at)',
				$parameters,
			);
		} catch (PDOException $exception) {
			if (!$this->exists($gif->slug)) {
				throw new DatabaseException('The GIF catalog entry could not be stored.', 0, $exception);
			}

			$this->put($gif);
		} catch (Throwable $exception) {
			throw new DatabaseException('The GIF catalog entry could not be stored.', 0, $exception);
		}
	}

	public function remove(string $slug): void
	{
		try {
			$this->db->execute(
				'DELETE FROM ' . GifSchema::TABLE . ' WHERE slug = :slug',
				['slug' => trim($slug)],
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('The GIF catalog entry could not be removed.', 0, $exception);
		}
	}

	public function all(): array
	{
		try {
			$rows = $this->db->fetchAll(
				'SELECT ' . self::COLUMNS . ' FROM ' . GifSchema::TABLE
				. ' ORDER BY created_at DESC, slug',
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('The GIF catalog could not be read.', 0, $exception);
		}

		return array_map(fn (array $row): Gif => $this->hydrate($row), $rows);
	}

	public function find(string $slug): ?Gif
	{
		$slug = trim($slug);
		if (!Gif::isValidSlug($slug)) {
			return null;
		}

		try {
			$row = $this->db->fetchOne(
				'SELECT ' . self::COLUMNS . ' FROM ' . GifSchema::TABLE
				. ' WHERE slug = :slug',
				['slug' => $slug],
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('The GIF catalog could not be read.', 0, $exception);
		}

		return $row === null ? null : $this->hydrate($row);
	}

	private function exists(string $slug): bool
	{
		return $this->db->fetchValue(
			'SELECT 1 FROM ' . GifSchema::TABLE . ' WHERE slug = :slug',
			['slug' => $slug],
		) !== null;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): Gif
	{
		return new Gif(
			slug: (string) $row['slug'],
			title: (string) $row['title'],
			attachmentId: (string) $row['attachment_id'],
			attribution: is_string($row['attribution'] ?? null) ? $row['attribution'] : null,
			license: is_string($row['license'] ?? null) ? $row['license'] : null,
			createdAt: Time::parse((string) $row['created_at']),
		);
	}
}
