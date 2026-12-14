<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Protocol;

use AlohaSocial\Core\Domain\Atproto\AtprotoDeleter;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublisher;
use AlohaSocial\Core\Domain\Atproto\AtprotoRecordPublisher;
use AlohaSocial\Core\Protocol\Atproto\AtprotoPostRecord;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The AT Protocol ports default to a post record. The default lives on the
 * interface, so a host implementing the port without naming a collection
 * must resolve it without a missing-class error.
 */
final class AtprotoInterfaceDefaultsTest extends TestCase
{
	public function testPublisherPortsDefaultToThePostCollection(): void
	{
		foreach ([AtprotoPublisher::class, AtprotoRecordPublisher::class] as $port) {
			$parameter = (new ReflectionMethod($port, 'publish'))->getParameters()[3];
			self::assertSame(AtprotoPostRecord::COLLECTION, $parameter->getDefaultValue(), $port);
		}

		$parameter = (new ReflectionMethod(AtprotoDeleter::class, 'delete'))->getParameters()[2];
		self::assertSame(AtprotoPostRecord::COLLECTION, $parameter->getDefaultValue());
	}
}
