<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use Throwable;

use function array_map;
use function array_values;
use function count;
use function implode;
use function is_string;

/**
 * SQL-backed remote emoji tag store.
 */
final class PdoRemoteEmojiRepository implements RemoteEmojiRepository
{
	private const COLUMNS = 'activity_id, name, host, icon_url, attachment_id, position';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function replaceForActivity(string $activityId, array $tags): void
	{
		if (count($tags) > self::MAX_TAGS_PER_ACTIVITY) {
			throw new DatabaseException('Too many emoji tags for one remote post.');
		}

		try {
			$this->db->transaction(function (Connection $db) use ($activityId, $tags): void {
				$db->execute(
					'DELETE FROM ' . RemoteEmojiSchema::TABLE . ' WHERE activity_id = :activity_id',
					['activity_id' => $activityId],
				);

				foreach ($tags as $tag) {
					$db->execute(
						'INSERT INTO ' . RemoteEmojiSchema::TABLE
						. ' (activity_id, name, host, icon_url, attachment_id, position)'
						. ' VALUES (:activity_id, :name, :host, :icon_url, :attachment_id, :position)',
						[
							'activity_id' => $activityId,
							'name' => $tag->name,
							'host' => $tag->host,
							'icon_url' => $tag->iconUrl,
							'attachment_id' => $tag->attachmentId,
							'position' => $tag->position,
						],
					);
				}
			});
		} catch (Throwable $exception) {
			if ($exception instanceof DatabaseException) {
				throw $exception;
			}

			throw new DatabaseException('The remote emoji tags could not be stored.', 0, $exception);
		}
	}

	public function forActivity(string $activityId): array
	{
		return $this->forActivities([$activityId])[$activityId] ?? [];
	}

	public function forActivities(array $activityIds): array
	{
		$activityIds = array_values(array_unique($activityIds));
		if ($activityIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($activityIds as $index => $activityId) {
			$name = 'activity_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $activityId;
		}

		try {
			$rows = $this->db->fetchAll(
				'SELECT ' . self::COLUMNS . ' FROM ' . RemoteEmojiSchema::TABLE
				. ' WHERE activity_id IN (' . implode(', ', $placeholders) . ')'
				. ' ORDER BY activity_id, position',
				$parameters,
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('The remote emoji tags could not be read.', 0, $exception);
		}

		$result = [];
		foreach ($rows as $row) {
			$result[(string) $row['activity_id']][] = $this->hydrate($row);
		}

		return $result;
	}

	public function referencedAttachmentIds(array $attachmentIds): array
	{
		$attachmentIds = array_values(array_unique($attachmentIds));
		if ($attachmentIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($attachmentIds as $index => $attachmentId) {
			$name = 'attachment_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $attachmentId;
		}

		try {
			$rows = $this->db->fetchAll(
				'SELECT DISTINCT attachment_id FROM ' . RemoteEmojiSchema::TABLE
				. ' WHERE attachment_id IN (' . implode(', ', $placeholders) . ')',
				$parameters,
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('The remote emoji references could not be read.', 0, $exception);
		}

		return array_values(array_map(
			static fn (array $row): string => (string) $row['attachment_id'],
			$rows,
		));
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): RemoteEmojiTag
	{
		$attachmentId = $row['attachment_id'] ?? null;

		return new RemoteEmojiTag(
			name: (string) $row['name'],
			host: (string) $row['host'],
			iconUrl: (string) $row['icon_url'],
			attachmentId: is_string($attachmentId) && $attachmentId !== '' ? $attachmentId : null,
			position: (int) $row['position'],
		);
	}
}
