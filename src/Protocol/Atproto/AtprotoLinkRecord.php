<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

/**
 * The `app.bsky.actor.link` record: one link shown on a profile.
 *
 * The profile record's `links` field decides which link records are shown and
 * in which order; this record only carries the link's content. The record key
 * is derived from the DID and the link's identity instead of the clock, so a
 * bio edit that keeps a link writes the same key again — `putRecord` then
 * replaces the record in place instead of accumulating orphaned copies.
 */
final class AtprotoLinkRecord
{
	public const COLLECTION = 'app.bsky.actor.link';

	private const RKEY_PREFIX = 'link-';

	private const RKEY_DIGEST_LENGTH = 32;

	/**
	 * A stable record key for one link of one account.
	 *
	 * Two links that differ only in their icon share the key on purpose: the
	 * newer icon replaces the record and the profile's strong ref is updated
	 * with it. Links that differ in URL or title get different keys.
	 */
	public static function rkey(string $did, AtprotoProfileLink $link): string
	{
		$seed = $did . '|' . $link->url . '|' . ($link->title ?? '');

		return self::RKEY_PREFIX . substr(hash('sha256', $seed), 0, self::RKEY_DIGEST_LENGTH);
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function fromLink(
		AtprotoProfileLink $link,
		?AtprotoBlob $icon,
		DateTimeImmutable $createdAt,
	): array {
		$record = [
			'$type' => self::COLLECTION,
			'url' => $link->url,
			'createdAt' => Time::format($createdAt),
		];

		if ($link->title !== null) {
			$record['title'] = $link->title;
		}

		if ($icon !== null) {
			$record['icon'] = $icon->toArray();
		}

		return $record;
	}
}
