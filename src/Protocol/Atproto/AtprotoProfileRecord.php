<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function is_string;
use function strlen;
use function str_starts_with;
use function trim;

/**
 * The `app.bsky.actor.profile` record.
 *
 * The record key is always `self`: a repository holds at most one profile per
 * account, and writing it again replaces the current one.
 */
final class AtprotoProfileRecord
{
	public const COLLECTION = 'app.bsky.actor.profile';

	public const RKEY = 'self';

	/**
	 * @param list<array{uri: string, cid: string}> $links strong references to
	 *        `app.bsky.actor.link` records, in display order; the profile
	 *        record only pins which links are shown — the links themselves are
	 *        separate records the caller has already written
	 *
	 * @return array<string, mixed>
	 */
	public static function fromProfile(
		AtprotoProfile $profile,
		?AtprotoBlob $avatar,
		?AtprotoBlob $banner,
		DateTimeImmutable $createdAt,
		array $links = [],
	): array {
		$record = [
			'$type' => self::COLLECTION,
			'createdAt' => Time::format($createdAt),
		];

		if ($profile->displayName !== null) {
			$record['displayName'] = $profile->displayName;
		}

		if ($profile->description !== null) {
			$record['description'] = $profile->description;
		}

		if ($avatar !== null) {
			$record['avatar'] = $avatar->toArray();
		}

		if ($banner !== null) {
			$record['banner'] = $banner->toArray();
		}

		if ($links !== []) {
			$record['links'] = self::linkRefs($links);
		}

		return $record;
	}

	/**
	 * @param list<array{uri: string, cid: string}> $links
	 *
	 * @return list<array{uri: string, cid: string}>
	 */
	private static function linkRefs(array $links): array
	{
		$refs = [];
		foreach ($links as $link) {
			$uri = $link['uri'] ?? null;
			$cid = $link['cid'] ?? null;
			if (!is_string($uri) || !str_starts_with($uri, 'at://') || strlen($uri) > 512
				|| !is_string($cid) || $cid === '' || trim($cid) !== $cid || strlen($cid) > 256
			) {
				throw new InvalidArgumentException('A profile link reference needs a valid AT URI and CID.');
			}

			$refs[] = ['uri' => $uri, 'cid' => $cid];
		}

		return $refs;
	}
}
