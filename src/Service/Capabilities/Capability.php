<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Capabilities;

use InvalidArgumentException;

/**
 * One feature's availability on this instance.
 *
 * `reason` is a stable machine-readable code that explains why an enabled
 * feature is unavailable; it is `null` exactly when `enabled` is `true`.
 * Clients show it instead of offering an action that can only fail.
 */
final readonly class Capability
{
	private function __construct(
		public bool $enabled,
		public ?string $reason,
	) {
		if ($enabled && $reason !== null) {
			throw new InvalidArgumentException('An enabled capability cannot carry a reason.');
		}

		if (!$enabled && ($reason === null || trim($reason) === '')) {
			throw new InvalidArgumentException('A disabled capability needs a reason code.');
		}
	}

	public static function enabled(): self
	{
		return new self(true, null);
	}

	public static function disabled(string $reason): self
	{
		return new self(false, $reason);
	}

	/**
	 * A feature that needs a port or service the assembly did not get.
	 */
	public static function fromAvailability(bool $available): self
	{
		return $available
			? self::enabled()
			: self::disabled(CapabilityManifest::REASON_NOT_CONFIGURED);
	}

	/**
	 * A feature behind a configuration flag; off means `disabled`, not a
	 * missing port.
	 */
	public static function fromFlag(bool $on): self
	{
		return $on
			? self::enabled()
			: self::disabled(CapabilityManifest::REASON_DISABLED);
	}

	/**
	 * @return array{enabled: bool, reason: string|null}
	 */
	public function toArray(): array
	{
		return [
			'enabled' => $this->enabled,
			'reason' => $this->reason,
		];
	}
}
