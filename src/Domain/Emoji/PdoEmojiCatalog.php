<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Emoji;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use PDOException;
use Throwable;

use function array_map;
use function array_values;
use function is_string;

/**
 * SQL-backed catalog for hosts that keep emoji in the core schema.
 *
 * `put`/`remove` are the write side a host admin adapter (or migration
 * tooling) uses; the core itself only reads through {@see EmojiCatalog}.
 */
final class PdoEmojiCatalog implements EmojiCatalog
{
	private const COLUMNS = 'shortcode, category, visible_in_picker, attachment_id, position';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function put(CustomEmoji $emoji, int $position = 0): void
	{
		$parameters = [
			'shortcode' => $emoji->shortcode,
			'category' => $emoji->category,
			'visible_in_picker' => $emoji->visibleInPicker ? 1 : 0,
			'attachment_id' => $emoji->attachmentId,
			'position' => $position,
		];

		// Find-then-write keeps the upsert portable across drivers.
		if ($this->exists($emoji->shortcode)) {
			try {
				$this->db->execute(
					'UPDATE ' . EmojiSchema::TABLE
					. ' SET category = :category,'
					. ' visible_in_picker = :visible_in_picker,'
					. ' attachment_id = :attachment_id,'
					. ' position = :position'
					. ' WHERE shortcode = :shortcode',
					$parameters,
				);
			} catch (Throwable $exception) {
				throw new DatabaseException('The custom emoji could not be stored.', 0, $exception);
			}

			return;
		}

		try {
			$this->db->execute(
				'INSERT INTO ' . EmojiSchema::TABLE
				. ' (shortcode, category, visible_in_picker, attachment_id, position)'
				. ' VALUES (:shortcode, :category, :visible_in_picker, :attachment_id, :position)',
				$parameters,
			);
		} catch (PDOException $exception) {
			if (!$this->exists($emoji->shortcode)) {
				throw new DatabaseException('The custom emoji could not be stored.', 0, $exception);
			}

			$this->put($emoji, $position);
		} catch (Throwable $exception) {
			throw new DatabaseException('The custom emoji could not be stored.', 0, $exception);
		}
	}

	public function remove(string $shortcode): void
	{
		try {
			$this->db->execute(
				'DELETE FROM ' . EmojiSchema::TABLE . ' WHERE shortcode = :shortcode',
				['shortcode' => $shortcode],
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('The custom emoji could not be removed.', 0, $exception);
		}
	}

	public function all(): array
	{
		try {
			$rows = $this->db->fetchAll(
				'SELECT ' . self::COLUMNS . ' FROM ' . EmojiSchema::TABLE
				. ' ORDER BY position, shortcode',
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('The custom emoji catalog could not be read.', 0, $exception);
		}

		return array_map(fn (array $row): CustomEmoji => $this->hydrate($row), $rows);
	}

	public function find(string $shortcode): ?CustomEmoji
	{
		$shortcode = trim($shortcode);
		if (!CustomEmoji::matchesContentToken($shortcode)) {
			return null;
		}

		try {
			$row = $this->db->fetchOne(
				'SELECT ' . self::COLUMNS . ' FROM ' . EmojiSchema::TABLE
				. ' WHERE shortcode = :shortcode',
				['shortcode' => $shortcode],
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('The custom emoji catalog could not be read.', 0, $exception);
		}

		return $row === null ? null : $this->hydrate($row);
	}

	private function exists(string $shortcode): bool
	{
		return $this->db->fetchValue(
			'SELECT 1 FROM ' . EmojiSchema::TABLE . ' WHERE shortcode = :shortcode',
			['shortcode' => $shortcode],
		) !== null;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): CustomEmoji
	{
		return new CustomEmoji(
			shortcode: (string) $row['shortcode'],
			category: is_string($row['category'] ?? null) ? $row['category'] : null,
			visibleInPicker: (int) ($row['visible_in_picker'] ?? 0) === 1,
			attachmentId: (string) $row['attachment_id'],
		);
	}
}
