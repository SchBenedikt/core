<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Federation\RemotePlaceMetadata;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The place value object only ever mirrors what a peer published: a name is
 * required, address and coordinates are optional, and the coordinate pair
 * is all-or-nothing.
 */
final class RemotePlaceMetadataTest extends TestCase
{
	public function testABareNameIsACompletePlace(): void
	{
		$place = new RemotePlaceMetadata(name: 'Town hall');

		self::assertSame('Town hall', $place->name);
		self::assertNull($place->address);
		self::assertNull($place->latitude);
		self::assertNull($place->longitude);
		self::assertSame('Town hall', $place->summary());
	}

	public function testTheSummaryAppendsOnlyAPublishedAddress(): void
	{
		$place = new RemotePlaceMetadata(name: 'Arena', address: '5 Arena Way');

		self::assertSame('Arena, 5 Arena Way', $place->summary());
	}

	public function testABlankNameIsRefused(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new RemotePlaceMetadata(name: '   ');
	}

	public function testALoneCoordinateIsRefused(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new RemotePlaceMetadata(name: 'Park', latitude: 48.2);
	}

	public function testAnOutOfRangeCoordinateIsRefused(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new RemotePlaceMetadata(name: 'Park', latitude: 91.0, longitude: 0.0);
	}

	public function testStoredJsonRoundTrips(): void
	{
		$place = new RemotePlaceMetadata(name: 'Hall', address: '1 Main St', latitude: 52.5, longitude: 13.4);

		$decoded = json_decode((string) json_encode($place->toArray()), true);

		$restored = RemotePlaceMetadata::fromArray($decoded);
		self::assertNotNull($restored);
		self::assertSame('Hall', $restored->name);
		self::assertSame('1 Main St', $restored->address);
		self::assertSame(52.5, $restored->latitude);
		self::assertSame(13.4, $restored->longitude);
	}

	public function testMalformedStoredPlaceDegradesToNull(): void
	{
		self::assertNull(RemotePlaceMetadata::fromArray(null));
		self::assertNull(RemotePlaceMetadata::fromArray('Town hall'));
		self::assertNull(RemotePlaceMetadata::fromArray(['address' => '1 Main St']));
		self::assertNull(RemotePlaceMetadata::fromArray(['name' => 'Park', 'latitude' => 200.0, 'longitude' => 0.0]));
	}
}
