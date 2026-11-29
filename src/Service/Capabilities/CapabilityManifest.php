<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Capabilities;

use InvalidArgumentException;

use function array_keys;
use function array_map;
use function is_string;
use function ksort;
use function trim;

/**
 * The feature capability manifest of one assembled application.
 *
 * It is built once during assembly from the services and configuration that
 * were actually wired, so it can never promise a feature whose routes would
 * answer 503. Reading it is side-effect free; a host that caches it must key
 * the cache by its config revision and drop it when configuration or roles
 * change.
 */
final readonly class CapabilityManifest
{
	public const VERSION = 1;

	/** The feature exists but its configuration flag is off. */
	public const REASON_DISABLED = 'disabled';

	/** The feature needs a port or service the host did not provide. */
	public const REASON_NOT_CONFIGURED = 'not_configured';

	/** The feature is wired but currently unavailable for another reason. */
	public const REASON_UNAVAILABLE = 'unavailable';

	/**
	 * @var array<string, Capability>
	 */
	private array $features;

	/**
	 * @param array<string, Capability> $features feature name to capability
	 */
	public function __construct(array $features)
	{
		foreach ($features as $name => $capability) {
			if (!is_string($name) || trim($name) === '') {
				throw new InvalidArgumentException('A capability feature name must be a non-empty string.');
			}

			if (!$capability instanceof Capability) {
				throw new InvalidArgumentException('A capability must be a ' . Capability::class . '.');
			}
		}

		ksort($features);
		$this->features = $features;
	}

	public function isEnabled(string $feature): bool
	{
		return ($this->features[$feature] ?? null)?->enabled ?? false;
	}

	/**
	 * The reason code for a disabled feature, or null when enabled or unknown.
	 */
	public function reason(string $feature): ?string
	{
		return ($this->features[$feature] ?? null)?->reason;
	}

	/**
	 * @return list<string>
	 */
	public function features(): array
	{
		return array_keys($this->features);
	}

	/**
	 * The stable wire shape served by `GET /api/v1/capabilities`.
	 *
	 * @return array{version: int, features: array<string, array{enabled: bool, reason: string|null}>}
	 */
	public function toArray(): array
	{
		return [
			'version' => self::VERSION,
			'features' => array_map(
				static fn (Capability $capability): array => $capability->toArray(),
				$this->features,
			),
		];
	}
}
