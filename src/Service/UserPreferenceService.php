<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Preference\UserPreference;
use AlohaSocial\Core\Domain\Preference\UserPreferenceRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Support\Time;
use InvalidArgumentException;

use function array_key_exists;
use function in_array;
use function is_bool;
use function is_int;
use function is_string;
use function mb_strtolower;
use function trim;

/**
 * Persisted per-reader account preferences.
 *
 * The posting defaults only pre-fill what a composer sends; an explicit
 * value in the request always wins, and `null` means "no choice stored" so
 * the account or instance default applies. The media choice works the same
 * way against the instance's `reading.media_policy` configuration: `''`
 * (stored as null) follows the instance, a stored policy wins over it.
 *
 * None of these values are authorization — they steer display and composer
 * defaults only.
 */
final class UserPreferenceService
{
	/**
	 * The instance-wide media display policy readers without an explicit
	 * choice follow. One of {@see UserPreference::MEDIA_CHOICES}.
	 */
	public const CONFIG_APP = 'social';

	public const CONFIG_MEDIA_POLICY = 'reading.media_policy';

	private const DEFAULT_MEDIA_POLICY = 'default';

	public function __construct(
		private readonly UserPreferenceRepository $preferences,
		private readonly Config $config,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Resolved preferences by user id for this service instance. A read path
	 * consults the same reader's preference once per presented row, so the
	 * lookup is memoised; {@see update()} rewrites the entry it just saved.
	 *
	 * @var array<string, UserPreference>
	 */
	private array $resolved = [];

	public function preference(string $userId): UserPreference
	{
		return $this->resolved[$userId] ??= $this->preferences->preference($userId)
			?? UserPreference::defaults($userId, Time::toSecondPrecision($this->clock->now()));
	}

	/**
	 * The API view: stored choices next to the effective media policy.
	 *
	 * @return array<string, mixed>
	 */
	public function view(string $userId): array
	{
		$preference = $this->preference($userId);
		$media = $this->mediaPolicy($preference);

		return [
			'posting' => [
				'default_visibility' => $preference->postingVisibility?->value,
				'default_language' => $preference->postingLanguage,
				'default_sensitive' => $preference->postingSensitive,
			],
			'reading' => [
				'expand_media' => $media['policy'],
				'media_choice' => $preference->mediaChoice ?? '',
				'media_instance' => $media['instance'],
				'hide_ai' => $preference->hideAi,
				'hide_counts' => $preference->hideCounts,
			],
		];
	}

	/**
	 * The media policy in force for one stored preference: the explicit
	 * choice when there is one, the instance default otherwise.
	 *
	 * @return array{policy: string, instance: string}
	 */
	public function mediaPolicy(UserPreference $preference): array
	{
		$instance = $this->instanceMediaPolicy();

		return [
			'policy' => $preference->mediaChoice ?? $instance,
			'instance' => $instance,
		];
	}

	/**
	 * The instance-wide media default, one of the three known policies.
	 */
	public function instanceMediaPolicy(): string
	{
		$configured = $this->config->get(self::CONFIG_APP, self::CONFIG_MEDIA_POLICY);
		if (is_string($configured) && in_array($configured, UserPreference::MEDIA_CHOICES, true)) {
			return $configured;
		}

		return self::DEFAULT_MEDIA_POLICY;
	}

	/**
	 * @param array<string, mixed> $changes
	 *
	 * @throws ValidationException
	 */
	public function update(string $userId, array $changes): UserPreference
	{
		$current = $this->preference($userId);
		$errors = [];

		$visibility = $current->postingVisibility;
		if (array_key_exists('default_visibility', $changes)) {
			$visibility = $this->visibility($changes['default_visibility'], $errors);
		}

		$language = $current->postingLanguage;
		if (array_key_exists('default_language', $changes)) {
			$language = $this->language($changes['default_language'], $errors);
		}

		$sensitive = $current->postingSensitive;
		if (array_key_exists('default_sensitive', $changes)) {
			$sensitive = $this->boolean($changes['default_sensitive'], 'default_sensitive', $sensitive, $errors);
		}

		$mediaChoice = $current->mediaChoice;
		if (array_key_exists('expand_media', $changes)) {
			$mediaChoice = $this->mediaChoice($changes['expand_media'], $errors);
		}

		$hideAi = $current->hideAi;
		if (array_key_exists('hide_ai', $changes)) {
			$hideAi = $this->boolean($changes['hide_ai'], 'hide_ai', $hideAi, $errors);
		}

		$hideCounts = $current->hideCounts;
		if (array_key_exists('hide_counts', $changes)) {
			$hideCounts = $this->boolean($changes['hide_counts'], 'hide_counts', $hideCounts, $errors);
		}

		if ($errors !== []) {
			throw new ValidationException($errors);
		}

		$preference = $current->with(
			$visibility,
			$language,
			$sensitive,
			$mediaChoice,
			$hideAi,
			$hideCounts,
			Time::toSecondPrecision($this->clock->now()),
		);
		$this->preferences->savePreference($preference);
		$this->resolved[$userId] = $preference;

		return $preference;
	}

	/**
	 * The `hide` switch behind `/social/ai-content` and `/social/counts`.
	 *
	 * The spellings the compatibility clients send — booleans, `1`/`0`,
	 * `on`/`off`, `yes`/`no` — all count; anything unclear is a 422 rather
	 * than a silent flip of a privacy switch.
	 *
	 * @throws ValidationException
	 */
	public function setHidden(string $userId, mixed $hide, bool $counts): UserPreference
	{
		$toggle = $this->toggle($hide);
		if ($toggle === null) {
			throw new ValidationException(['hide' => 'hide must be a boolean.']);
		}

		return $this->update($userId, $counts ? ['hide_counts' => $toggle] : ['hide_ai' => $toggle]);
	}

	/**
	 * @param array<string, string> $errors
	 */
	private function visibility(mixed $value, array &$errors): ?Visibility
	{
		if ($value === null) {
			return null;
		}

		if (!is_string($value)) {
			$errors['default_visibility'] = 'default_visibility must be a visibility or null.';

			return null;
		}

		try {
			return Visibility::fromString($value);
		} catch (InvalidArgumentException $exception) {
			$errors['default_visibility'] = $exception->getMessage();

			return null;
		}
	}

	/**
	 * @param array<string, string> $errors
	 */
	private function language(mixed $value, array &$errors): ?string
	{
		if ($value === null) {
			return null;
		}

		if (!is_string($value)) {
			$errors['default_language'] = 'default_language must be a language tag or null.';

			return null;
		}

		$language = trim($value);
		if ($language === '') {
			return null;
		}

		try {
			new UserPreference('probe', null, $language, false, null, false, true, $this->clock->now());
		} catch (InvalidArgumentException) {
			$errors['default_language'] = 'default_language must be a valid BCP 47 language tag.';

			return null;
		}

		return $language;
	}

	/**
	 * @param array<string, string> $errors
	 */
	private function mediaChoice(mixed $value, array &$errors): ?string
	{
		if (!is_string($value)) {
			$errors['expand_media'] = 'expand_media must be one of show_all, default, hide_all or an empty string.';

			return null;
		}

		$choice = trim($value);
		if ($choice === '') {
			return null;
		}

		if (!in_array($choice, UserPreference::MEDIA_CHOICES, true)) {
			$errors['expand_media'] = 'expand_media must be one of show_all, default, hide_all or an empty string.';

			return null;
		}

		return $choice;
	}

	/**
	 * @param array<string, string> $errors
	 */
	private function boolean(mixed $value, string $field, bool $default, array &$errors): bool
	{
		if (!is_bool($value)) {
			$errors[$field] = 'Expected a boolean.';

			return $default;
		}

		return $value;
	}

	private function toggle(mixed $value): ?bool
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
				default => null,
			};
		}

		return null;
	}
}
