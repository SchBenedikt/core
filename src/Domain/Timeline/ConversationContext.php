<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The canonical parent a grouped conversation resolves to.
 *
 * The context is only ever built for a node the viewer may read; a missing,
 * deleted or restricted ancestor produces no context at all, so a group
 * payload can carry a neutral placeholder without leaking the parent's
 * author or text.
 */
final readonly class ConversationContext
{
	public function __construct(
		public string $ref,
		public string $authorId,
		public string $content,
		public ?string $contentWarning,
		public ?Visibility $visibility,
		public DateTimeImmutable $publishedAt,
		/** `local` for a post stored here, `remote` for a federated object. */
		public string $kind = 'local',
	) {
		if ($ref === '' || $authorId === '') {
			throw new InvalidArgumentException('A conversation context needs a ref and an author.');
		}

		if (!in_array($kind, ['local', 'remote'], true)) {
			throw new InvalidArgumentException('A conversation context kind is local or remote.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'ref' => $this->ref,
			'author_id' => $this->authorId,
			'content' => $this->content,
			'content_warning' => $this->contentWarning,
			'visibility' => $this->visibility?->value,
			'published_at' => Time::format($this->publishedAt),
			'kind' => $this->kind,
		];
	}
}
