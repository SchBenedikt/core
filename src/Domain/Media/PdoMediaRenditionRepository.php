<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Media;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PDOException;

use function array_map;

/**
 * Rendition metadata in SQL.
 *
 * Rows carry no foreign key to the attachment table for the same reason the
 * attachment table has none to posts: cleanup deletes the metadata first and
 * the blobs second, in whichever order a failure leaves them recoverable.
 */
final class PdoMediaRenditionRepository implements MediaRenditionRepository
{
	private const COLUMNS = 'id, attachment_id, ordinal, storage_key, playlist, mime_type,'
		. ' width, height, bandwidth, byte_size, created_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function insert(MediaRendition $rendition): void
	{
		try {
			$this->db->execute(
				'INSERT INTO ' . MediaRenditionSchema::TABLE
				. ' (' . self::COLUMNS . ')'
				. ' VALUES (:id, :attachment_id, :ordinal, :storage_key, :playlist,'
				. ' :mime_type, :width, :height, :bandwidth, :byte_size, :created_at)',
				[
					'id' => $rendition->id,
					'attachment_id' => $rendition->attachmentId,
					'ordinal' => $rendition->ordinal,
					'storage_key' => $rendition->storageKey,
					'playlist' => $rendition->playlist,
					'mime_type' => $rendition->mimeType,
					'width' => $rendition->width,
					'height' => $rendition->height,
					'bandwidth' => $rendition->bandwidth,
					'byte_size' => $rendition->byteSize,
					'created_at' => Time::format($rendition->createdAt),
				],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('The rendition row could not be stored.', 0, $exception);
		}
	}

	public function forAttachment(string $attachmentId): array
	{
		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . MediaRenditionSchema::TABLE
			. ' WHERE attachment_id = :attachment_id ORDER BY ordinal ASC',
			['attachment_id' => $attachmentId],
		);

		return array_map(fn (array $row): MediaRendition => $this->hydrate($row), $rows);
	}

	public function find(string $attachmentId, int $ordinal): ?MediaRendition
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . MediaRenditionSchema::TABLE
			. ' WHERE attachment_id = :attachment_id AND ordinal = :ordinal',
			['attachment_id' => $attachmentId, 'ordinal' => $ordinal],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function deleteForAttachment(string $attachmentId): array
	{
		$removed = $this->forAttachment($attachmentId);
		$this->db->execute(
			'DELETE FROM ' . MediaRenditionSchema::TABLE . ' WHERE attachment_id = :attachment_id',
			['attachment_id' => $attachmentId],
		);

		return $removed;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): MediaRendition
	{
		return new MediaRendition(
			id: (string) $row['id'],
			attachmentId: (string) $row['attachment_id'],
			ordinal: (int) $row['ordinal'],
			storageKey: (string) $row['storage_key'],
			playlist: (string) $row['playlist'],
			mimeType: (string) $row['mime_type'],
			width: (int) $row['width'],
			height: (int) $row['height'],
			bandwidth: (int) $row['bandwidth'],
			byteSize: (int) $row['byte_size'],
			createdAt: Time::parse((string) $row['created_at']),
		);
	}
}
