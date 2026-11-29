<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\LinkCard;

/**
 * The text a remote page advertises about itself, before it is stored.
 *
 * Every field is already plain text: markup is stripped and entities are
 * decoded at parse time, so nothing here can become markup in a client.
 */
final readonly class LinkPreviewMetadata
{
	public function __construct(
		public ?string $title = null,
		public ?string $description = null,
		public ?string $imageUrl = null,
	) {
	}

	public function isEmpty(): bool
	{
		return $this->title === null && $this->description === null && $this->imageUrl === null;
	}
}
