<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use InvalidArgumentException;

use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function mb_strlen;
use function trim;

/**
 * The place a remote Event names, exactly as the peer published it.
 *
 * Every field is opt-in peer data: a bare `location` string yields a name
 * only, and address or coordinates exist solely because the origin's Place
 * object carried them. Nothing is geocoded, inferred or completed locally —
 * sharing a precise position is the author's explicit choice on their home
 * instance, and this object only ever mirrors what arrived signed.
 *
 * Coordinates are a pair: a latitude without a longitude (or the reverse)
 * cannot describe a place and is refused rather than stored half-formed.
 */
final readonly class RemotePlaceMetadata
{
	public const MAX_NAME_LENGTH = 255;

	public const MAX_ADDRESS_LENGTH = 500;

	public function __construct(
		public string $name,
		public ?string $address = null,
		public ?float $latitude = null,
		public ?float $longitude = null,
	) {
		if (trim($name) === '') {
			throw new InvalidArgumentException('A place needs a name.');
		}

		if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
			throw new InvalidArgumentException('The place name is too long.');
		}

		if ($address !== null) {
			if (trim($address) === '') {
				throw new InvalidArgumentException('A place address cannot be blank.');
			}

			if (mb_strlen($address) > self::MAX_ADDRESS_LENGTH) {
				throw new InvalidArgumentException('The place address is too long.');
			}
		}

		if (($latitude === null) !== ($longitude === null)) {
			throw new InvalidArgumentException('A place needs both a latitude and a longitude.');
		}

		if ($latitude !== null && ($latitude < -90.0 || $latitude > 90.0)) {
			throw new InvalidArgumentException('A place latitude must be between -90 and 90.');
		}

		if ($longitude !== null && ($longitude < -180.0 || $longitude > 180.0)) {
			throw new InvalidArgumentException('A place longitude must be between -180 and 180.');
		}
	}

	/**
	 * One-line rendering for cards and exports: the name, with the address
	 * appended only when the peer published one.
	 */
	public function summary(): string
	{
		return $this->address === null ? $this->name : $this->name . ', ' . $this->address;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'name' => $this->name,
			'address' => $this->address,
			'latitude' => $this->latitude,
			'longitude' => $this->longitude,
		];
	}

	/**
	 * Rehydrates stored place JSON leniently: a half-written or hand-edited
	 * row degrades to "no structured place" instead of breaking the read.
	 */
	public static function fromArray(mixed $data): ?self
	{
		if (!is_array($data)) {
			return null;
		}

		$name = $data['name'] ?? null;
		if (!is_string($name) || trim($name) === '') {
			return null;
		}

		$address = null;
		if (isset($data['address']) && is_string($data['address']) && trim($data['address']) !== '') {
			$address = $data['address'];
		}

		$latitude = self::coordinate($data['latitude'] ?? null);
		$longitude = self::coordinate($data['longitude'] ?? null);
		if ($latitude === null || $longitude === null) {
			$latitude = null;
			$longitude = null;
		}

		try {
			return new self($name, $address, $latitude, $longitude);
		} catch (InvalidArgumentException) {
			return null;
		}
	}

	private static function coordinate(mixed $value): ?float
	{
		if (is_int($value) || is_float($value)) {
			return (float) $value;
		}

		return null;
	}
}
