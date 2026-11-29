<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Media;

use AlohaSocial\Core\Platform\Db\DatabaseException;

use function usort;

/**
 * Rendition metadata in memory, for tests and the reference assembly.
 */
final class InMemoryMediaRenditionRepository implements MediaRenditionRepository
{
	/**
	 * @var array<string, MediaRendition>
	 */
	private array $renditions = [];

	public function insert(MediaRendition $rendition): void
	{
		$key = $rendition->attachmentId . '/' . $rendition->ordinal;
		if (isset($this->renditions[$key])) {
			throw new DatabaseException('The rendition ordinal is already taken.');
		}

		$this->renditions[$key] = $rendition;
	}

	public function forAttachment(string $attachmentId): array
	{
		$found = [];
		foreach ($this->renditions as $rendition) {
			if ($rendition->attachmentId === $attachmentId) {
				$found[] = $rendition;
			}
		}

		usort($found, static fn (MediaRendition $a, MediaRendition $b): int => $a->ordinal <=> $b->ordinal);

		return $found;
	}

	public function find(string $attachmentId, int $ordinal): ?MediaRendition
	{
		return $this->renditions[$attachmentId . '/' . $ordinal] ?? null;
	}

	public function deleteForAttachment(string $attachmentId): array
	{
		$removed = $this->forAttachment($attachmentId);
		foreach ($removed as $rendition) {
			unset($this->renditions[$rendition->attachmentId . '/' . $rendition->ordinal]);
		}

		return $removed;
	}
}
