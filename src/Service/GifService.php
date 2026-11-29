<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Gif\Gif;
use AlohaSocial\Core\Domain\Gif\GifCatalog;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Storage\StorageException;
use AlohaSocial\Core\Support\Time;

use function array_keys;
use function array_slice;
use function count;
use function is_string;
use function max;
use function mb_strlen;
use function mb_stripos;
use function rawurlencode;
use function rtrim;
use function sort;
use function trim;

/**
 * The curated GIF library behind the composer picker.
 *
 * Three rules run through everything here:
 *
 * - The catalog is local and curated. Entries point at media-pipeline
 *   attachments, so bytes are sniffed, size-guarded and served from this
 *   instance; nothing in the picker ever makes a viewer's client contact a
 *   third-party GIF provider.
 * - Attaching is a copy, not a reference. `attach()` re-uploads the catalog
 *   bytes through {@see MediaService::upload()}, so the same sniffing, size
 *   guard and thumbnail rules apply and a post keeps its picture when an
 *   administrator later removes the catalog entry.
 * - Catalog media must move: an animated image or a video. A still image in
 *   a GIF picker is a mistake the admin surface should not be able to make.
 */
final class GifService
{
	public const CONFIG_APP = 'social';

	public const CONFIG_URL = 'instance.url';

	public const DEFAULT_LIMIT = 24;

	public const MAX_LIMIT = 200;

	public function __construct(
		private readonly Config $config,
		private readonly GifCatalog $catalog,
		private readonly MediaService $media,
		private readonly Clock $clock,
	) {
	}

	/**
	 * The public image URL of a catalog entry. Stable per slug, which is what
	 * the picker caches grid thumbnails against.
	 */
	public function imageUrl(string $slug): string
	{
		return $this->baseUrl() . '/api/v1/gif/' . rawurlencode($slug);
	}

	/**
	 * One page of picker entries matching `q` against slug and title.
	 *
	 * Filtering happens in PHP over the catalog: the curated set is small
	 * enough that a `LIKE '%…%'` scan would cost more than it saves, and the
	 * same code path serves every database driver. Entries whose attachment
	 * was deleted are skipped — the picker must never offer a dead image.
	 *
	 * @return array{gifs: list<array<string, mixed>>, total: int, attribution: list<string>}
	 */
	public function search(?string $query, int $limit, int $offset): array
	{
		$query = $query === null ? null : trim($query);
		if ($query === '') {
			$query = null;
		}

		$matches = [];
		foreach ($this->catalog->all() as $gif) {
			if ($query !== null
				&& mb_stripos($gif->slug, $query) === false
				&& mb_stripos($gif->title, $query) === false
			) {
				continue;
			}

			$attachment = $this->media->find($gif->attachmentId);
			if ($attachment === null) {
				continue;
			}

			$matches[] = [$gif, $attachment];
		}

		$total = count($matches);
		$page = array_slice($matches, max(0, $offset), max(1, $limit));

		$gifs = [];
		$attributions = [];
		foreach ($page as [$gif, $attachment]) {
			$gifs[] = $this->entry($gif, $attachment);
			if ($gif->attribution !== null) {
				$attributions[$gif->attribution] = true;
			}
		}

		$attribution = array_keys($attributions);
		sort($attribution);

		return [
			'gifs' => $gifs,
			'total' => $total,
			'attribution' => $attribution,
		];
	}

	/**
	 * Copies a catalog picture into a user's media library for the composer.
	 *
	 * The returned attachment is an independent upload owned by the caller:
	 * the post that references it keeps the bytes even after the catalog
	 * entry is removed.
	 *
	 * @throws GifNotFoundException when the slug or its attachment is gone
	 * @throws ValidationException when the copy fails media validation
	 * @throws StorageException when the bytes cannot be read or written
	 */
	public function attach(string $userId, string $slug, ?string $description): Attachment
	{
		$gif = $this->catalog->find($slug);
		if ($gif === null) {
			throw new GifNotFoundException('GIF not found.');
		}

		$attachment = $this->media->find($gif->attachmentId);
		if ($attachment === null) {
			throw new GifNotFoundException('GIF not found.');
		}

		$bytes = $this->media->read($attachment);

		// With no description the catalog title becomes the alt text: a
		// library picture arriving with no description at all is exactly
		// what the accessibility checks exist to complain about.
		$altText = $description ?? $gif->title;

		return $this->media->upload($userId, $bytes, $altText, $attachment->mimeType);
	}

	/**
	 * Adds one entry to the catalog, replacing whatever the slug named.
	 *
	 * This is the write side a host admin adapter calls after its own
	 * authorization; the bytes still go through the media pipeline, so an
	 * admin upload gets the same sniffing, size guard and thumbnail as a
	 * post upload. Only moving pictures — animated images and videos — are
	 * accepted; anything else is discarded before it can become a picker
	 * entry.
	 *
	 * @throws ValidationException when metadata or bytes are not acceptable
	 * @throws StorageException when the bytes cannot be stored
	 */
	public function add(
		string $ownerId,
		string $slug,
		string $title,
		string $bytes,
		?string $attribution = null,
		?string $license = null,
		?string $declaredMimeType = null,
	): Gif {
		$slug = trim($slug);
		if (!Gif::isValidSlug($slug)) {
			throw new ValidationException([
				'slug' => 'A GIF slug must be 2-64 lowercase letters, digits, dashes or underscores.',
			]);
		}

		$title = trim($title);
		if ($title === '' || mb_strlen($title) > Gif::MAX_TITLE_LENGTH) {
			throw new ValidationException([
				'title' => 'A GIF needs a title of at most ' . Gif::MAX_TITLE_LENGTH . ' characters.',
			]);
		}

		$attachment = $this->media->upload($ownerId, $bytes, null, $declaredMimeType);

		try {
			if (!self::isCatalogMedia($attachment)) {
				throw new ValidationException([
					'file' => 'Only animated images and videos can join the GIF catalog.',
				]);
			}

			$gif = new Gif(
				slug: $slug,
				title: $title,
				attachmentId: $attachment->id,
				attribution: $attribution,
				license: $license,
				createdAt: Time::toSecondPrecision($this->clock->now()),
			);

			$this->catalog->put($gif);

			return $gif;
		} catch (ValidationException $exception) {
			// A rejected entry must not leave orphan bytes behind; the copy is
			// unattached by design, so discard removes it outright.
			$this->media->discard($attachment);

			throw $exception;
		} catch (\InvalidArgumentException $exception) {
			// Gif's own invariants (slug, title, credit fields) surface as
			// field errors rather than a 500.
			$this->media->discard($attachment);

			throw new ValidationException(['file' => $exception->getMessage()]);
		} catch (\Throwable $exception) {
			$this->media->discard($attachment);

			throw $exception;
		}
	}

	/**
	 * Removes one entry, picture and all. Posts that attached it keep their
	 * copies; the catalog attachment itself is unattached, so its blobs go
	 * too.
	 *
	 * @throws GifNotFoundException when the slug is unknown
	 */
	public function remove(string $slug): void
	{
		$gif = $this->catalog->find($slug);
		if ($gif === null) {
			throw new GifNotFoundException('GIF not found.');
		}

		$this->catalog->remove($gif->slug);

		$attachment = $this->media->find($gif->attachmentId);
		if ($attachment !== null) {
			$this->media->discard($attachment);
		}
	}

	/**
	 * Whether an attachment can be a picker picture: it has to move. Still
	 * images and audio do not belong in a GIF library.
	 */
	private static function isCatalogMedia(Attachment $attachment): bool
	{
		return $attachment->kind === MediaKind::Video
			|| ($attachment->kind === MediaKind::Image && $attachment->animated);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function entry(Gif $gif, Attachment $attachment): array
	{
		$entry = [
			'slug' => $gif->slug,
			'title' => $gif->title,
			'url' => $this->imageUrl($gif->slug),
			'media_type' => $attachment->kind === MediaKind::Image && $attachment->animated
				? 'gifv'
				: $attachment->kind->value,
			'mime_type' => $attachment->mimeType,
			'width' => $attachment->width,
			'height' => $attachment->height,
			'animated' => $attachment->animated,
		];

		if ($gif->attribution !== null) {
			$entry['attribution'] = $gif->attribution;
		}
		if ($gif->license !== null) {
			$entry['license'] = $gif->license;
		}

		return $entry;
	}

	private function baseUrl(): string
	{
		$url = $this->config->get(self::CONFIG_APP, self::CONFIG_URL, '');

		return is_string($url) ? rtrim(trim($url), '/') : '';
	}
}
