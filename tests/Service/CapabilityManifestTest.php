<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Service\Capabilities\Capability;
use AlohaSocial\Core\Service\Capabilities\CapabilityManifest;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CapabilityManifestTest extends TestCase
{
	public function testToArraySortsFeaturesAndKeepsTheWireShape(): void
	{
		$manifest = new CapabilityManifest([
			'zeta' => Capability::enabled(),
			'alpha' => Capability::disabled(CapabilityManifest::REASON_DISABLED),
		]);

		self::assertSame(
			[
				'version' => 1,
				'features' => [
					'alpha' => ['enabled' => false, 'reason' => 'disabled'],
					'zeta' => ['enabled' => true, 'reason' => null],
				],
			],
			$manifest->toArray(),
		);
		self::assertSame(['alpha', 'zeta'], $manifest->features());
		self::assertTrue($manifest->isEnabled('zeta'));
		self::assertFalse($manifest->isEnabled('alpha'));
		self::assertSame('disabled', $manifest->reason('alpha'));
		self::assertNull($manifest->reason('zeta'));
	}

	public function testUnknownFeaturesReadAsDisabledWithoutAReason(): void
	{
		$manifest = new CapabilityManifest(['posts' => Capability::enabled()]);

		self::assertFalse($manifest->isEnabled('stories'));
		self::assertNull($manifest->reason('stories'));
	}

	public function testFactoriesMapAvailabilityAndFlagsToStableReasons(): void
	{
		self::assertTrue(Capability::fromAvailability(true)->enabled);
		$missing = Capability::fromAvailability(false);
		self::assertFalse($missing->enabled);
		self::assertSame(CapabilityManifest::REASON_NOT_CONFIGURED, $missing->reason);

		self::assertTrue(Capability::fromFlag(true)->enabled);
		$off = Capability::fromFlag(false);
		self::assertFalse($off->enabled);
		self::assertSame(CapabilityManifest::REASON_DISABLED, $off->reason);
	}

	public function testTheManifestRejectsNonCapabilityEntries(): void
	{
		$this->expectException(InvalidArgumentException::class);
		new CapabilityManifest(['posts' => 'yes']);
	}
}
