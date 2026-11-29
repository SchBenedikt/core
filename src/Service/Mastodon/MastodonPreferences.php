<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Preference\UserPreference;
use AlohaSocial\Core\Service\UserPreferenceService;

use function array_key_exists;
use function is_bool;
use function is_int;
use function is_string;
use function mb_strtolower;
use function trim;

/**
 * Maps the core's stored account preferences onto the Mastodon
 * `GET`/`PUT /api/v1/preferences` shape.
 *
 * Only fields the core can honour are emitted or accepted: posting defaults
 * and the two reading controls the read path enforces. Mastodon fields this
 * instance does not implement — expanded spoilers, notification preferences,
 * trend retention — stay absent rather than being faked, and reads always
 * report the policy actually in force, including the instance fallback.
 */
final class MastodonPreferences
{
	public function __construct(
		private readonly UserPreferenceService $preferences,
	) {
	}

	/**
	 * The preference object a Mastodon client reads.
	 *
	 * @return array<string, mixed>
	 */
	public function view(string $userId): array
	{
		$preference = $this->preferences->preference($userId);
		$media = $this->preferences->mediaPolicy($preference);

		return [
			'publishing:default:privacy' => $this->privacy($preference->postingVisibility),
			'publishing:default:sensitive' => $preference->postingSensitive ?? false,
			'publishing:default:language' => $preference->postingLanguage,
			'reading:expand:media' => $this->media($media['policy']),
			// Core extensions Mastodon has no vocabulary for; they are real
			// switches the compatibility read paths honour, not placeholders.
			'reading:hide:ai' => $preference->hideAi,
			'reading:hide:counts' => $preference->hideCounts,
		];
	}

	/**
	 * Applies a Mastodon-shaped preference body and returns the new view.
	 *
	 * Unknown keys are ignored, matching Mastodon's own leniency; a present
	 * key with an invalid value is a 422 naming the Mastodon field.
	 *
	 * @param array<string, mixed> $body
	 *
	 * @return array<string, mixed>
	 */
	public function update(string $userId, array $body): array
	{
		$changes = [];

		if (array_key_exists('publishing:default:privacy', $body)) {
			$changes['default_visibility'] = $this->privacyIn($body['publishing:default:privacy']);
		}

		if (array_key_exists('publishing:default:sensitive', $body)) {
			$changes['default_sensitive'] = $this->boolean(
				$body['publishing:default:sensitive'],
				'publishing:default:sensitive',
			);
		}

		if (array_key_exists('publishing:default:language', $body)) {
			$changes['default_language'] = $this->language($body['publishing:default:language']);
		}

		if (array_key_exists('reading:expand:media', $body)) {
			$changes['expand_media'] = $this->mediaIn($body['reading:expand:media']);
		}

		if (array_key_exists('reading:hide:ai', $body)) {
			$changes['hide_ai'] = $this->boolean($body['reading:hide:ai'], 'reading:hide:ai');
		}

		if (array_key_exists('reading:hide:counts', $body)) {
			$changes['hide_counts'] = $this->boolean($body['reading:hide:counts'], 'reading:hide:counts');
		}

		if ($changes !== []) {
			$this->preferences->update($userId, $changes);
		}

		return $this->view($userId);
	}

	/**
	 * The stored visibility in Mastodon's vocabulary. An unset composer
	 * default is the historical public start, so it reports `public`.
	 */
	private function privacy(?Visibility $visibility): string
	{
		return match ($visibility) {
			Visibility::Unlisted => 'unlisted',
			Visibility::Followers => 'private',
			Visibility::Direct => 'direct',
			default => 'public',
		};
	}

	/**
	 * @throws MastodonRequestException
	 */
	private function privacyIn(mixed $value): string
	{
		if (!is_string($value)) {
			throw $this->invalid('publishing:default:privacy', 'must be one of public, unlisted, private or direct.');
		}

		return match (trim($value)) {
			'public' => 'public',
			'unlisted' => 'unlisted',
			'private' => 'followers',
			'direct' => 'direct',
			default => throw $this->invalid(
				'publishing:default:privacy',
				'must be one of public, unlisted, private or direct.',
			),
		};
	}

	/**
	 * The effective media policy in Mastodon's vocabulary: `hide_all` is
	 * reported as `hide`, the only difference between the two vocabularies.
	 */
	private function media(string $policy): string
	{
		return $policy === 'hide_all' ? 'hide' : $policy;
	}

	/**
	 * @throws MastodonRequestException
	 */
	private function mediaIn(mixed $value): ?string
	{
		if (!is_string($value)) {
			throw $this->invalid(
				'reading:expand:media',
				'must be one of default, show_all, hide or an empty string.',
			);
		}

		return match (trim($value)) {
			'' => null,
			'default' => 'default',
			'show_all' => 'show_all',
			'hide', 'hide_all' => 'hide_all',
			default => throw $this->invalid(
				'reading:expand:media',
				'must be one of default, show_all, hide or an empty string.',
			),
		};
	}

	/**
	 * @throws MastodonRequestException
	 */
	private function language(mixed $value): ?string
	{
		if ($value === null) {
			return null;
		}

		if (!is_string($value)) {
			throw $this->invalid('publishing:default:language', 'must be a language tag or null.');
		}

		$language = trim($value);

		return $language === '' ? null : $language;
	}

	/**
	 * Accepts the spellings Mastodon clients send — booleans, `1`/`0`,
	 * `on`/`off`, `yes`/`no` — and refuses anything unclear.
	 *
	 * @throws MastodonRequestException
	 */
	private function boolean(mixed $value, string $field): bool
	{
		if (is_bool($value)) {
			return $value;
		}

		if (is_int($value) && ($value === 0 || $value === 1)) {
			return $value === 1;
		}

		if (is_string($value)) {
			return match (mb_strtolower(trim($value))) {
				'true', '1', 'on', 'yes' => true,
				'false', '0', 'off', 'no' => false,
				default => throw $this->invalid($field, 'must be a boolean.'),
			};
		}

		throw $this->invalid($field, 'must be a boolean.');
	}

	private function invalid(string $field, string $reason): MastodonRequestException
	{
		return new MastodonRequestException(
			422,
			'validation_failed',
			$field . ' ' . $reason,
		);
	}
}
