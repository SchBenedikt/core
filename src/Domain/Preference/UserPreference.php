<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Preference;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function in_array;
use function preg_match;
use function strlen;

/**
 * One reader's persisted account preferences.
 *
 * Two families live here, both per-account and both display-or-composer
 * choices rather than authorization:
 *
 * - posting defaults: the visibility, language and sensitive-media marking a
 *   composer starts from. `null` means "no explicit choice", so the account
 *   or instance default applies instead — an explicit value always wins.
 * - reading controls: how sensitive media expands (`mediaChoice`, `null`
 *   meaning "follow the instance"), and the hide-AI/hide-counts switches.
 *
 * The values only steer what the owner sees or starts with; visibility,
 * blocks, filters and warnings are applied downstream exactly as without
 * preferences.
 */
final readonly class UserPreference
{
	/**
	 * The media display policies a reader may choose, named after the
	 * Mastodon vocabulary the compatibility clients already speak:
	 * `show_all` displays, `default` blurs and `hide_all` does not draw.
	 *
	 * @var list<string>
	 */
	public const MEDIA_CHOICES = ['show_all', 'default', 'hide_all'];

	public function __construct(
		public string $userId,
		public ?Visibility $postingVisibility,
		public ?string $postingLanguage,
		public bool $postingSensitive,
		public ?string $mediaChoice,
		public bool $hideAi,
		public bool $hideCounts,
		public DateTimeImmutable $updatedAt,
	) {
		if ($userId === '') {
			throw new InvalidArgumentException('A user preference needs a user.');
		}

		if ($mediaChoice !== null && !in_array($mediaChoice, self::MEDIA_CHOICES, true)) {
			throw new InvalidArgumentException('A media choice must be a known policy or null.');
		}

		if ($postingLanguage !== null && (strlen($postingLanguage) > 35
			|| preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/D', $postingLanguage) !== 1)
		) {
			throw new InvalidArgumentException('A posting language must be a valid BCP 47 language tag.');
		}
	}

	public static function defaults(string $userId, DateTimeImmutable $now): self
	{
		return new self(
			$userId,
			null,
			null,
			false,
			null,
			false,
			// Counts stay hidden until the reader explicitly turns them on.
			true,
			$now,
		);
	}

	public function with(
		?Visibility $postingVisibility,
		?string $postingLanguage,
		bool $postingSensitive,
		?string $mediaChoice,
		bool $hideAi,
		bool $hideCounts,
		DateTimeImmutable $updatedAt,
	): self {
		return new self(
			$this->userId,
			$postingVisibility,
			$postingLanguage,
			$postingSensitive,
			$mediaChoice,
			$hideAi,
			$hideCounts,
			$updatedAt,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'posting_default_visibility' => $this->postingVisibility?->value,
			'posting_default_language' => $this->postingLanguage,
			'posting_default_sensitive' => $this->postingSensitive,
			'media_choice' => $this->mediaChoice,
			'hide_ai' => $this->hideAi,
			'hide_counts' => $this->hideCounts,
			'updated_at' => Time::format($this->updatedAt),
		];
	}
}
