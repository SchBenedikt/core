<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Emoji;

/**
 * The instance-owned custom emoji catalog.
 *
 * This is the host port behind "host admin adapter": a host persists and
 * moderates its emoji through its own administration surface and answers the
 * reads below. The core never writes through this port; it only projects the
 * catalog into API shapes, content scans, ActivityPub `tag` entries and the
 * stable `/api/v1/emoji/{shortcode}` image route.
 *
 * Reads must return every catalog emoji, including ones hidden from pickers:
 * `visibleInPicker` is a discovery flag, not a rendering gate.
 */
interface EmojiCatalog
{
	/**
	 * The whole catalog in stable picker order.
	 *
	 * @return list<CustomEmoji>
	 */
	public function all(): array;

	/**
	 * One emoji by bare shortcode, or null when the catalog does not know it.
	 */
	public function find(string $shortcode): ?CustomEmoji;
}
