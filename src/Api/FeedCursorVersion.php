<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use function hash;
use function implode;
use function strlen;
use function str_starts_with;
use function substr;

/**
 * Versions timeline cursors with the filter set that produced them.
 *
 * A cursor is (published_at, id) and knows nothing about the reader's
 * display filters. When a stored preference changes mid-pagination, a
 * client resuming with the old cursor would silently mix two filter
 * generations on one page. Emitting the filter fingerprint inside
 * `next_before_id` lets the server detect the mismatch: a cursor minted
 * under different filters resets the reader to the first page instead of
 * continuing a page that no longer matches what they asked for.
 *
 * The wrapper is backward compatible: a `before_id` without the `fv1.`
 * prefix is a legacy cursor and is passed through unchecked, exactly as
 * before. Only cursors this server minted carry the tag.
 */
final class FeedCursorVersion
{
	private const PREFIX = 'fv1.';

	private const TAG_LENGTH = 12;

	/**
	 * The fingerprint of one request's effective display filters. Every
	 * input that can change which rows a page contains belongs here, so a
	 * change to any of them produces a different tag.
	 *
	 * @param list<string> $parts
	 */
	public static function tag(array $parts): string
	{
		return substr(hash('sha256', implode("\0", $parts)), 0, self::TAG_LENGTH);
	}

	/**
	 * The cursor id to hand the client: the raw timeline key wrapped with
	 * the filter tag.
	 */
	public static function wrap(string $key, string $tag): string
	{
		return self::PREFIX . $tag . '.' . $key;
	}

	/**
	 * Applies an incoming `before`/`before_id` pair to the current request.
	 *
	 * Returns the pair to actually use: a versioned cursor whose tag does
	 * not match the current filters resets pagination (both parts null —
	 * the timeline starts over rather than mixing generations); a matching
	 * tag is stripped back to the raw key; an unversioned legacy cursor
	 * passes through untouched.
	 *
	 * @return array{0: ?string, 1: ?string}
	 */
	public static function apply(?string $before, ?string $beforeId, string $tag): array
	{
		if ($beforeId === null || !str_starts_with($beforeId, self::PREFIX)) {
			return [$before, $beforeId];
		}

		$rest = substr($beforeId, strlen(self::PREFIX));
		$cursorTag = substr($rest, 0, self::TAG_LENGTH);
		$key = substr($rest, self::TAG_LENGTH + 1);

		if ($cursorTag !== $tag || $key === '') {
			return [null, null];
		}

		return [$before, $key];
	}
}
