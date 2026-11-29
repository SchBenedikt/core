<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Gif;

/**
 * The instance-owned curated GIF catalog.
 *
 * This is the host port behind the "admin management adapter": a host
 * persists and moderates its GIF library through its own administration
 * surface and answers the reads below. The core never writes through this
 * port; it only projects the catalog into picker shapes and serves the
 * bytes behind each slug.
 *
 * Reads must return every catalog entry: there is no hidden state, because
 * an entry either is in the library or was removed, and removal is the only
 * moderation the picker needs.
 */
interface GifCatalog
{
	/**
	 * The whole catalog, newest first.
	 *
	 * @return list<Gif>
	 */
	public function all(): array;

	/**
	 * One entry by slug, or null when the catalog does not know it.
	 */
	public function find(string $slug): ?Gif;
}
