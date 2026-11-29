<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use InvalidArgumentException;

use function mb_strlen;
use function preg_match;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

/**
 * One custom emoji tag advertised by a remote ActivityPub object.
 *
 * The name keeps its wire form — `:wave:` or `:wave@origin.example:` — so a
 * content token and its tag compare byte-for-byte and a shortcode from one
 * origin can never resolve to another origin's image. `host` records where
 * the emoji came from (the `@host` suffix when present, else the icon's
 * host); it is provenance for moderation and debugging, not a lookup key.
 *
 * `iconUrl` is the remote identity used for idempotent re-import.
 * `attachmentId` is the local media-pipeline copy when the icon imported
 * successfully; without it the emoji has metadata but nothing safe to serve,
 * and projections omit it rather than hotlinking the origin.
 */
final readonly class RemoteEmojiTag
{
	public const MAX_NAME_LENGTH = 128;

	public const MAX_HOST_LENGTH = 255;

	/** `:name:` or `:name@host:` with a bounded, URL-safe name. */
	private const NAME = '/^:[A-Za-z0-9_]{1,50}(?:@[A-Za-z0-9._-]+)?:$/';

	public string $name;

	public string $host;

	public string $iconUrl;

	public ?string $attachmentId;

	public int $position;

	public function __construct(
		string $name,
		string $host,
		string $iconUrl,
		?string $attachmentId = null,
		int $position = 0,
	) {
		$name = trim($name);
		if (preg_match(self::NAME, $name) !== 1 || mb_strlen($name) > self::MAX_NAME_LENGTH) {
			throw new InvalidArgumentException('A remote emoji tag needs a `:shortcode:` or `:shortcode@host:` name.');
		}

		$host = strtolower(trim($host));
		if ($host === '' || mb_strlen($host) > self::MAX_HOST_LENGTH) {
			throw new InvalidArgumentException('A remote emoji tag needs a bounded origin host.');
		}

		$iconUrl = trim($iconUrl);
		if ($iconUrl === '' || mb_strlen($iconUrl) > 512) {
			throw new InvalidArgumentException('A remote emoji tag needs a bounded icon URL.');
		}

		if ($attachmentId !== null && trim($attachmentId) === '') {
			throw new InvalidArgumentException('A remote emoji attachment id cannot be empty.');
		}

		$this->name = $name;
		$this->host = $host;
		$this->iconUrl = $iconUrl;
		$this->attachmentId = $attachmentId;
		$this->position = $position;
	}

	/**
	 * The `@host` suffix of a namespaced name, or null for a bare `:name:`.
	 */
	public static function hostSuffix(string $name): ?string
	{
		if (!str_starts_with($name, ':') || !str_ends_with($name, ':')) {
			return null;
		}

		$inner = substr($name, 1, -1);
		$at = strrpos($inner, '@');

		return $at === false ? null : substr($inner, $at + 1);
	}
}
