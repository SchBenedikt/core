<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Gif;

use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;
use function preg_match;
use function trim;

/**
 * One entry of the instance's curated GIF library.
 *
 * The slug is the stable public identifier behind `/api/v1/gif/{slug}` and
 * the composer's picker: lowercase catalog-safe characters only, so it can
 * travel through URLs, ActivityPub-shaped metadata and host admin tooling
 * without escaping. `attachmentId` points at the media-pipeline copy of the
 * picture, which keeps the bytes validated, sniffed and free of the tracking
 * a third-party GIF provider would inject; `attribution` and `license` keep
 * the credit a curator must show for reusing somebody else's artwork.
 */
final readonly class Gif
{
	public const MAX_TITLE_LENGTH = 200;

	public const MAX_ATTRIBUTION_LENGTH = 255;

	public const MAX_LICENSE_LENGTH = 64;

	/** Catalog slugs: 2-64 of `a-z0-9_-`, matching the host admin contract. */
	private const SLUG = '/^[a-z0-9_-]{2,64}$/';

	public string $slug;

	public string $title;

	public string $attachmentId;

	public ?string $attribution;

	public ?string $license;

	public DateTimeImmutable $createdAt;

	public function __construct(
		string $slug,
		string $title,
		string $attachmentId,
		?string $attribution,
		?string $license,
		DateTimeImmutable $createdAt,
	) {
		$slug = trim($slug);
		if (!self::isValidSlug($slug)) {
			throw new InvalidArgumentException(
				'A GIF slug must be 2-64 lowercase letters, digits, dashes or underscores.',
			);
		}

		$title = trim($title);
		if ($title === '' || mb_strlen($title) > self::MAX_TITLE_LENGTH) {
			throw new InvalidArgumentException('A GIF needs a title of at most ' . self::MAX_TITLE_LENGTH . ' characters.');
		}

		$attachmentId = trim($attachmentId);
		if ($attachmentId === '') {
			throw new InvalidArgumentException('A GIF needs a media attachment.');
		}

		$attribution = self::bounded($attribution, self::MAX_ATTRIBUTION_LENGTH, 'attribution');
		$license = self::bounded($license, self::MAX_LICENSE_LENGTH, 'license');

		$this->slug = $slug;
		$this->title = $title;
		$this->attachmentId = $attachmentId;
		$this->attribution = $attribution;
		$this->license = $license;
		$this->createdAt = $createdAt;
	}

	public static function isValidSlug(string $slug): bool
	{
		return preg_match(self::SLUG, trim($slug)) === 1;
	}

	private static function bounded(?string $value, int $max, string $field): ?string
	{
		if ($value === null) {
			return null;
		}

		$value = trim($value);
		if ($value === '') {
			return null;
		}

		if (mb_strlen($value) > $max) {
			throw new InvalidArgumentException('A GIF ' . $field . ' is too long.');
		}

		return $value;
	}
}
