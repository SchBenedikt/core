<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Preference;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PDOException;
use Throwable;

use function is_string;

final class PdoUserPreferenceRepository implements UserPreferenceRepository
{
	private const COLUMNS = 'user_id, posting_visibility, posting_language, posting_sensitive,'
		. ' media_choice, hide_ai, hide_counts, updated_at';

	public function __construct(private readonly Connection $db)
	{
	}

	public function preference(string $userId): ?UserPreference
	{
		try {
			$row = $this->db->fetchOne(
				'SELECT ' . self::COLUMNS . ' FROM ' . UserPreferenceSchema::TABLE . ' WHERE user_id = :user',
				['user' => $userId],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('User preference could not be read.', 0, $exception);
		}

		if ($row === null) {
			return null;
		}

		$visibility = $row['posting_visibility'];

		return new UserPreference(
			userId: (string) $row['user_id'],
			postingVisibility: is_string($visibility) ? Visibility::tryFrom($visibility) : null,
			postingLanguage: is_string($row['posting_language']) ? $row['posting_language'] : null,
			postingSensitive: (int) $row['posting_sensitive'] === 1,
			mediaChoice: is_string($row['media_choice']) ? $row['media_choice'] : null,
			hideAi: (int) $row['hide_ai'] === 1,
			hideCounts: (int) $row['hide_counts'] === 1,
			updatedAt: Time::parse((string) $row['updated_at']),
		);
	}

	public function savePreference(UserPreference $preference): void
	{
		$parameters = [
			'user_id' => $preference->userId,
			'posting_visibility' => $preference->postingVisibility?->value,
			'posting_language' => $preference->postingLanguage,
			'posting_sensitive' => $preference->postingSensitive ? 1 : 0,
			'media_choice' => $preference->mediaChoice,
			'hide_ai' => $preference->hideAi ? 1 : 0,
			'hide_counts' => $preference->hideCounts ? 1 : 0,
			'updated_at' => Time::format($preference->updatedAt),
		];

		if ($this->preference($preference->userId) !== null) {
			try {
				$this->db->execute(
					'UPDATE ' . UserPreferenceSchema::TABLE . ' SET'
					. ' posting_visibility = :posting_visibility,'
					. ' posting_language = :posting_language,'
					. ' posting_sensitive = :posting_sensitive,'
					. ' media_choice = :media_choice,'
					. ' hide_ai = :hide_ai,'
					. ' hide_counts = :hide_counts,'
					. ' updated_at = :updated_at WHERE user_id = :user_id',
					$parameters,
				);
			} catch (PDOException $exception) {
				throw new DatabaseException('User preference could not be saved.', 0, $exception);
			}

			return;
		}

		try {
			$this->db->execute(
				'INSERT INTO ' . UserPreferenceSchema::TABLE . ' (' . self::COLUMNS . ')'
				. ' VALUES (:user_id, :posting_visibility, :posting_language, :posting_sensitive,'
				. ' :media_choice, :hide_ai, :hide_counts, :updated_at)',
				$parameters,
			);
		} catch (Throwable $exception) {
			throw new DatabaseException('User preference could not be stored.', 0, $exception);
		}
	}

	public function deletePreference(string $userId): void
	{
		try {
			$this->db->execute(
				'DELETE FROM ' . UserPreferenceSchema::TABLE . ' WHERE user_id = :user_id',
				['user_id' => $userId],
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('User preference could not be deleted.', 0, $exception);
		}
	}
}
