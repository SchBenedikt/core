<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Media;

use AlohaSocial\Core\Domain\Federation\RemotePostSchema;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PDOException;

use function array_map;

/**
 * Attachment metadata in SQL.
 *
 * The table has no foreign key to a post: an upload is independent of the
 * post it may later be attached to. That is what lets a user remove a draft
 * without deleting the file, and lets cleanup find rows that were never used.
 */
final class PdoAttachmentRepository implements AttachmentRepository
{
	private const COLUMNS = 'id, owner_id, storage_key, thumbnail_key, mime_type, width, height, byte_size, alt_text,'
		. ' created_at, source_url, media_kind, duration_seconds, animated, focus_x, focus_y,'
		. ' processing_state, processing_error, processing_attempts, captions_key, caption_language';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function insert(Attachment $attachment): void
	{
		try {
			$this->insertRow($attachment);
		} catch (PDOException $exception) {
			throw new DatabaseException('The attachment row could not be stored.', 0, $exception);
		}
	}

	private function insertRow(Attachment $attachment): void
	{
		$this->db->execute(
			'INSERT INTO ' . AttachmentSchema::TABLE
			. ' (' . self::COLUMNS . ')'
			. ' VALUES (:id, :owner_id, :storage_key, :thumbnail_key, :mime_type,'
			. ' :width, :height, :byte_size, :alt_text, :created_at, :source_url,'
			. ' :media_kind, :duration_seconds, :animated, :focus_x, :focus_y,'
			. ' :processing_state, :processing_error, :processing_attempts,'
			. ' :captions_key, :caption_language)',
			$this->parameters($attachment),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function parameters(Attachment $attachment): array
	{
		return [
			'id' => $attachment->id,
			'owner_id' => $attachment->ownerId,
			'storage_key' => $attachment->storageKey,
			'thumbnail_key' => $attachment->thumbnailKey,
			'mime_type' => $attachment->mimeType,
			'width' => $attachment->width,
			'height' => $attachment->height,
			'byte_size' => $attachment->byteSize,
			'alt_text' => $attachment->altText,
			'created_at' => Time::format($attachment->createdAt),
			'source_url' => $attachment->sourceUrl,
			'media_kind' => $attachment->kind->value,
			'duration_seconds' => $attachment->durationSeconds,
			'animated' => $attachment->animated ? 1 : 0,
			'focus_x' => $attachment->focusX,
			'focus_y' => $attachment->focusY,
			'processing_state' => $attachment->processingState->value,
			'processing_error' => $attachment->processingError,
			'processing_attempts' => $attachment->processingAttempts,
			'captions_key' => $attachment->captionsKey,
			'caption_language' => $attachment->captionLanguage,
		];
	}

	public function find(string $id): ?Attachment
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . AttachmentSchema::TABLE . ' WHERE id = :id',
			['id' => $id],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function updateAltText(string $id, ?string $altText): void
	{
		$this->db->execute(
			'UPDATE ' . AttachmentSchema::TABLE . ' SET alt_text = :alt_text WHERE id = :id',
			['id' => $id, 'alt_text' => $altText],
		);
	}

	public function updateFocus(string $id, ?float $focusX, ?float $focusY): void
	{
		$this->db->execute(
			'UPDATE ' . AttachmentSchema::TABLE . ' SET focus_x = :focus_x, focus_y = :focus_y WHERE id = :id',
			['id' => $id, 'focus_x' => $focusX, 'focus_y' => $focusY],
		);
	}

	public function updateProcessing(
		string $id,
		MediaProcessingState $state,
		?string $error,
		int $attempts,
	): void {
		$this->db->execute(
			'UPDATE ' . AttachmentSchema::TABLE
			. ' SET processing_state = :state, processing_error = :error,'
			. ' processing_attempts = :attempts WHERE id = :id',
			[
				'id' => $id,
				'state' => $state->value,
				'error' => $error,
				'attempts' => $attempts,
			],
		);
	}

	public function updateThumbnailKey(string $id, string $thumbnailKey): void
	{
		$this->db->execute(
			'UPDATE ' . AttachmentSchema::TABLE . ' SET thumbnail_key = :thumbnail_key WHERE id = :id',
			['id' => $id, 'thumbnail_key' => $thumbnailKey],
		);
	}

	public function updateCaptions(string $id, ?string $captionsKey, ?string $captionLanguage): void
	{
		$this->db->execute(
			'UPDATE ' . AttachmentSchema::TABLE
			. ' SET captions_key = :captions_key, caption_language = :caption_language WHERE id = :id',
			[
				'id' => $id,
				'captions_key' => $captionsKey,
				'caption_language' => $captionLanguage,
			],
		);
	}

	public function videoBytesForOwner(string $ownerId): int
	{
		return (int) $this->db->fetchValue(
			'SELECT COALESCE(SUM(byte_size), 0) FROM ' . AttachmentSchema::TABLE
			. " WHERE owner_id = :owner_id AND media_kind = 'video'",
			['owner_id' => $ownerId],
		);
	}

	public function findBySourceUrl(string $sourceUrl): ?Attachment
	{
		$row = $this->db->fetchOne(
			'SELECT ' . self::COLUMNS . ' FROM ' . AttachmentSchema::TABLE . ' WHERE source_url = :source_url',
			['source_url' => $sourceUrl],
		);

		return $row === null ? null : $this->hydrate($row);
	}

	public function update(Attachment $attachment): void
	{
		$this->db->execute(
			'UPDATE ' . AttachmentSchema::TABLE
			. ' SET owner_id = :owner_id, storage_key = :storage_key,'
			. ' thumbnail_key = :thumbnail_key, mime_type = :mime_type,'
			. ' width = :width, height = :height, byte_size = :byte_size,'
			. ' alt_text = :alt_text, created_at = :created_at,'
			. ' source_url = :source_url, media_kind = :media_kind,'
			. ' duration_seconds = :duration_seconds, animated = :animated,'
			. ' focus_x = :focus_x, focus_y = :focus_y,'
			. ' processing_state = :processing_state,'
			. ' processing_error = :processing_error,'
			. ' processing_attempts = :processing_attempts,'
			. ' captions_key = :captions_key, caption_language = :caption_language'
			. ' WHERE id = :id',
			$this->parameters($attachment),
		);
	}

	public function recordRemoteSource(
		string $sourceUrl,
		?string $etag,
		?string $lastModified,
		string $fingerprint,
	): void {
		$this->db->execute(
			'UPDATE ' . AttachmentSchema::TABLE
			. ' SET source_etag = :etag, source_last_modified = :last_modified,'
			. ' source_fingerprint = :fingerprint'
			. ' WHERE source_url = :source_url',
			[
				'source_url' => $sourceUrl,
				'etag' => $etag,
				'last_modified' => $lastModified,
				'fingerprint' => $fingerprint,
			],
		);
	}

	public function remoteSourceFor(string $sourceUrl): ?RemoteMediaSource
	{
		$row = $this->db->fetchOne(
			'SELECT source_etag, source_last_modified, source_fingerprint'
			. ' FROM ' . AttachmentSchema::TABLE . ' WHERE source_url = :source_url',
			['source_url' => $sourceUrl],
		);

		if ($row === null) {
			return null;
		}

		$source = new RemoteMediaSource(
			etag: ($row['source_etag'] ?? null) === null ? null : (string) $row['source_etag'],
			lastModified: ($row['source_last_modified'] ?? null) === null
				? null
				: (string) $row['source_last_modified'],
			fingerprint: ($row['source_fingerprint'] ?? null) === null
				? null
				: (string) $row['source_fingerprint'],
		);

		// A row that was never revalidated carries no validators; report that
		// the same way the in-memory adapter does instead of an empty record.
		if ($source->etag === null && $source->lastModified === null && $source->fingerprint === null) {
			return null;
		}

		return $source;
	}

	public function delete(string $id): void
	{
		$this->db->execute(
			'DELETE FROM ' . AttachmentSchema::TABLE . ' WHERE id = :id',
			['id' => $id],
		);
	}

	public function count(): int
	{
		return (int) $this->db->fetchValue('SELECT COUNT(*) FROM ' . AttachmentSchema::TABLE);
	}

	public function unattachedBefore(DateTimeImmutable $before, int $limit): array
	{
		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . AttachmentSchema::TABLE . ' a'
			. ' WHERE a.created_at < :before'
			. ' AND NOT EXISTS (SELECT 1 FROM ' . PostSchema::ATTACHMENT_TABLE . ' pa'
			. ' WHERE pa.attachment_id = a.id)'
			. ' AND NOT EXISTS (SELECT 1 FROM ' . RemotePostSchema::ATTACHMENT_TABLE . ' rpa'
			. ' WHERE rpa.attachment_id = a.id)'
			. ' ORDER BY a.created_at ASC, a.id ASC LIMIT ' . max(1, min(1000, $limit)),
			['before' => Time::format($before)],
		);

		return array_map(fn (array $row): Attachment => $this->hydrate($row), $rows);
	}

	public function countUnattachedBefore(DateTimeImmutable $before): int
	{
		return (int) $this->db->fetchValue(
			'SELECT COUNT(*) FROM ' . AttachmentSchema::TABLE . ' a'
			. ' WHERE a.created_at < :before'
			. ' AND NOT EXISTS (SELECT 1 FROM ' . PostSchema::ATTACHMENT_TABLE . ' pa'
			. ' WHERE pa.attachment_id = a.id)'
			. ' AND NOT EXISTS (SELECT 1 FROM ' . RemotePostSchema::ATTACHMENT_TABLE . ' rpa'
			. ' WHERE rpa.attachment_id = a.id)',
			['before' => Time::format($before)],
		);
	}

	public function deleteIfUnattached(string $id): bool
	{
		return $this->db->execute(
			'DELETE FROM ' . AttachmentSchema::TABLE . ' WHERE id = :id'
			. ' AND NOT EXISTS (SELECT 1 FROM ' . PostSchema::ATTACHMENT_TABLE . ' pa'
			. ' WHERE pa.attachment_id = :id)'
			. ' AND NOT EXISTS (SELECT 1 FROM ' . RemotePostSchema::ATTACHMENT_TABLE . ' rpa'
			. ' WHERE rpa.attachment_id = :id)',
			['id' => $id],
		) > 0;
	}

	public function findMany(array $ids): array
	{
		if ($ids === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach (array_values($ids) as $index => $id) {
			$name = 'id_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $id;
		}

		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . AttachmentSchema::TABLE
			. ' WHERE id IN (' . implode(', ', $placeholders) . ')',
			$parameters,
		);

		$found = [];
		foreach ($rows as $row) {
			$attachment = $this->hydrate($row);
			$found[$attachment->id] = $attachment;
		}

		return $found;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): Attachment
	{
		return new Attachment(
			id: (string) $row['id'],
			ownerId: (string) $row['owner_id'],
			storageKey: (string) $row['storage_key'],
			thumbnailKey: (string) $row['thumbnail_key'],
			mimeType: (string) $row['mime_type'],
			width: (int) $row['width'],
			height: (int) $row['height'],
			byteSize: (int) $row['byte_size'],
			altText: $row['alt_text'] === null ? null : (string) $row['alt_text'],
			createdAt: Time::parse((string) $row['created_at']),
			sourceUrl: $row['source_url'] === null ? null : (string) $row['source_url'],
			kind: MediaKind::tryFrom((string) ($row['media_kind'] ?? 'image')) ?? MediaKind::Image,
			durationSeconds: (int) ($row['duration_seconds'] ?? 0),
			animated: (int) ($row['animated'] ?? 0) === 1,
			focusX: ($row['focus_x'] ?? null) === null ? null : (float) $row['focus_x'],
			focusY: ($row['focus_y'] ?? null) === null ? null : (float) $row['focus_y'],
			processingState: MediaProcessingState::fromStored(
				isset($row['processing_state']) ? (string) $row['processing_state'] : null,
			),
			processingError: ($row['processing_error'] ?? null) === null
				? null
				: (string) $row['processing_error'],
			processingAttempts: (int) ($row['processing_attempts'] ?? 0),
			captionsKey: ($row['captions_key'] ?? null) === null
				? null
				: (string) $row['captions_key'],
			captionLanguage: ($row['caption_language'] ?? null) === null
				? null
				: (string) $row['caption_language'],
		);
	}
}
