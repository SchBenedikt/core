<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

/**
 * Keeps a timeline page from showing the same object as a post and a boost,
 * or through several boosts. Non-boost entries are never collapsed.
 */
final class TimelineEntryDeduplicator
{
	/**
	 * The canonical representative of one object inside a complete, already
	 * sorted eligible timeline.
	 *
	 * The rule is deliberately position independent so pagination cannot
	 * change the answer: a non-boost entry always outranks every boost of the
	 * same object (the original keeps its own timestamp and attribution), and
	 * among entries of the same kind the first one in timeline order wins.
	 * Repositories apply the same rule before their LIMIT, which is what makes
	 * the dedup stable across cursor pages instead of only inside one page.
	 *
	 * @param list<TimelineEntry> $entries complete eligible timeline, newest first
	 *
	 * @return list<TimelineEntry> only the canonical representatives, order kept
	 */
	public static function canonicalize(array $entries): array
	{
		$firstNonBoost = [];
		$firstAny = [];
		foreach ($entries as $index => $entry) {
			$objectId = $entry->objectId;
			$firstAny[$objectId] ??= $index;
			if (!$entry->isBoost()) {
				$firstNonBoost[$objectId] ??= $index;
			}
		}

		$kept = [];
		foreach ($entries as $index => $entry) {
			$representative = $firstNonBoost[$entry->objectId] ?? $firstAny[$entry->objectId];
			if ($index === $representative) {
				$kept[] = $entry;
			}
		}

		return $kept;
	}

	/**
	 * @param list<TimelineEntry> $entries
	 *
	 * @return list<TimelineEntry>
	 */
	public static function deduplicateBoosts(array $entries): array
	{
		$originals = [];
		foreach ($entries as $entry) {
			if (!$entry->isBoost()) {
				$originals[$entry->objectId] = true;
			}
		}

		$page = [];
		$boostedObjects = [];
		foreach ($entries as $entry) {
			if (!$entry->isBoost()) {
				$page[] = $entry;
				continue;
			}

			if (isset($originals[$entry->objectId]) || isset($boostedObjects[$entry->objectId])) {
				continue;
			}
			$boostedObjects[$entry->objectId] = true;
			$page[] = $entry;
		}

		return $page;
	}
}
