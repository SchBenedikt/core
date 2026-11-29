<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\FeedPreferenceRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Support\Time;
use InvalidArgumentException;

use function array_is_list;
use function array_key_exists;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;
use function trim;

/**
 * Persisted per-reader feed display preferences.
 *
 * The values only steer what a timeline shows its owner; authorization and
 * content warnings are applied downstream exactly as without preferences.
 */
final class FeedPreferenceService
{
	public function __construct(
		private readonly FeedPreferenceRepository $preferences,
		private readonly Clock $clock,
	) {
	}

	public function preference(string $userId): FeedPreference
	{
		return $this->preferences->preference($userId)
			?? FeedPreference::defaults($userId, Time::toSecondPrecision($this->clock->now()));
	}

	/**
	 * @param array<string, mixed> $changes
	 *
	 * @throws ValidationException
	 */
	public function update(string $userId, array $changes): FeedPreference
	{
		$current = $this->preference($userId);
		$errors = [];
		$hideReplies = $this->boolean($changes, 'hide_replies', $current->hideReplies, $errors);
		$hideBoosts = $this->boolean($changes, 'hide_boosts', $current->hideBoosts, $errors);
		$threadSort = $this->threadSort($changes, $current->threadSort, $errors);
		$replyMode = $this->replyMode($changes, $current, $hideReplies, $errors);
		$sources = $this->sources($changes, $current->sources, $errors);
		$languages = $this->languages($changes, $current->languages, $errors);

		if ($errors !== []) {
			throw new ValidationException($errors);
		}

		$preference = $current->with(
			$hideReplies,
			$hideBoosts,
			$threadSort,
			Time::toSecondPrecision($this->clock->now()),
			$replyMode,
			$sources,
			$languages,
		);
		$this->preferences->savePreference($preference);

		return $preference;
	}

	/**
	 * @param array<string, mixed> $changes
	 * @param array<string, string> $errors
	 */
	private function boolean(array $changes, string $field, bool $default, array &$errors): bool
	{
		if (!array_key_exists($field, $changes)) {
			return $default;
		}

		if (!is_bool($changes[$field])) {
			$errors[$field] = 'Expected a boolean.';

			return $default;
		}

		return $changes[$field];
	}

	/**
	 * The reply mode a patch leaves behind.
	 *
	 * `reply_mode` is the explicit control; a legacy `hide_replies` write maps
	 * onto `none`/`all` because the boolean cannot express `followed`. When
	 * neither key is present the stored mode survives untouched.
	 *
	 * @param array<string, mixed> $changes
	 * @param array<string, string> $errors
	 */
	private function replyMode(array $changes, FeedPreference $current, bool $hideReplies, array &$errors): string
	{
		if (array_key_exists('reply_mode', $changes)) {
			$value = $changes['reply_mode'];
			if (!is_string($value) || !in_array($value, FeedPreference::REPLY_MODES, true)) {
				$errors['reply_mode'] = 'reply_mode must be one of ' . implode(', ', FeedPreference::REPLY_MODES) . '.';

				return $current->replyMode;
			}

			return $value;
		}

		if (array_key_exists('hide_replies', $changes)) {
			return $hideReplies ? FeedPreference::REPLY_MODE_NONE : FeedPreference::REPLY_MODE_ALL;
		}

		return $current->replyMode;
	}

	/**
	 * The content sources a patch leaves visible. Accepts a list or a
	 * comma-separated string; an absent key keeps the stored selection.
	 *
	 * @param array<string, mixed> $changes
	 * @param list<string>         $current
	 * @param array<string, string> $errors
	 *
	 * @return list<string>
	 */
	private function sources(array $changes, array $current, array &$errors): array
	{
		if (!array_key_exists('sources', $changes)) {
			return $current;
		}

		try {
			return FeedPreference::normalizeSources($this->stringList($changes['sources']));
		} catch (InvalidArgumentException) {
			$errors['sources'] = 'sources must be a non-empty list drawn from '
				. implode(', ', FeedPreference::SOURCES) . '.';

			return $current;
		}
	}

	/**
	 * The language tags a patch leaves applied. An empty list clears the
	 * filter; an absent key keeps the stored one.
	 *
	 * @param array<string, mixed> $changes
	 * @param list<string>         $current
	 * @param array<string, string> $errors
	 *
	 * @return list<string>
	 */
	private function languages(array $changes, array $current, array &$errors): array
	{
		if (!array_key_exists('languages', $changes)) {
			return $current;
		}

		try {
			return FeedPreference::normalizeLanguages($this->stringList($changes['languages']));
		} catch (InvalidArgumentException) {
			$errors['languages'] = 'languages must be a list of valid language tags.';

			return $current;
		}
	}

	/**
	 * A JSON list or a comma-separated string as a plain list of strings.
	 * Anything else yields an empty list, which the field validators then
	 * judge — a wrong type is a validation error, never a silent default.
	 *
	 * @return list<string>
	 */
	private function stringList(mixed $value): array
	{
		if (is_string($value)) {
			$parts = explode(',', $value);
		} elseif (is_array($value) && array_is_list($value)) {
			$parts = $value;
		} else {
			return [];
		}

		$list = [];
		foreach ($parts as $part) {
			if (is_string($part) && trim($part) !== '') {
				$list[] = $part;
			}
		}

		return $list;
	}

	/**
	 * @param array<string, mixed> $changes
	 * @param array<string, string> $errors
	 */
	private function threadSort(array $changes, string $default, array &$errors): string
	{
		if (!array_key_exists('thread_sort', $changes)) {
			return $default;
		}

		$value = $changes['thread_sort'];
		if (!is_string($value) || !in_array($value, FeedPreference::THREAD_SORTS, true)) {
			$errors['thread_sort'] = 'thread_sort must be one of ' . implode(', ', FeedPreference::THREAD_SORTS) . '.';

			return $default;
		}

		return $value;
	}
}
