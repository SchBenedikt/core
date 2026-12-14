<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto\Repository;

use InvalidArgumentException;
use UnexpectedValueException;

/**
 * CAR v1 archive of CID-addressed repository blocks.
 *
 * The header is a DAG-CBOR map with exactly one root. Decoding verifies the
 * CID digest of every block, rejects duplicates and requires the root block to
 * be present. Those checks make a malformed archive fail at the boundary
 * rather than during a later repository walk.
 */
final readonly class Car
{
	public const MAX_BLOCK_BYTES = 8_388_608;

	public const MAX_BLOCKS = 10_000;

	/**
	 * @param array<string, string> $blocks keyed by CID string
	 */
	public function __construct(
		public Cid $root,
		public array $blocks,
	) {
		if (!isset($blocks[$root->toString()])) {
			throw new InvalidArgumentException('A CAR archive must contain its root block.');
		}
	}

	public static function decode(string $car): self
	{
		$offset = 0;
		$headerLength = Varint::decode($car, $offset);
		if ($headerLength < 1 || $headerLength > strlen($car) - $offset) {
			throw new InvalidArgumentException('The CAR header length is invalid.');
		}

		$header = DagCbor::decode(substr($car, $offset, $headerLength));
		$offset += $headerLength;

		if (!is_array($header) || array_is_list($header)
			|| !array_key_exists('roots', $header)
			|| !array_key_exists('version', $header)
			|| $header['version'] !== 1) {
			throw new InvalidArgumentException('A CAR header must declare version 1 and roots.');
		}

		$roots = $header['roots'];
		if (!is_array($roots) || !array_is_list($roots) || count($roots) !== 1 || !$roots[0] instanceof Cid) {
			throw new InvalidArgumentException('A repository CAR archive must have exactly one root CID.');
		}

		$blocks = [];
		while ($offset < strlen($car)) {
			if (count($blocks) >= self::MAX_BLOCKS) {
				throw new InvalidArgumentException('The CAR archive contains too many blocks.');
			}

			$length = Varint::decode($car, $offset);
			if ($length < 1 || $length > self::MAX_BLOCK_BYTES) {
				throw new InvalidArgumentException('The CAR block length is invalid.');
			}

			if ($length > strlen($car) - $offset) {
				throw new InvalidArgumentException('The CAR block is truncated.');
			}

			$blockOffset = $offset;
			$cid = Cid::readFrom($car, $offset);
			$cidLength = $offset - $blockOffset;
			$dataLength = $length - $cidLength;
			if ($dataLength < 0 || $dataLength > strlen($car) - $offset) {
				throw new InvalidArgumentException('The CAR block CID does not fit its length.');
			}

			$data = substr($car, $offset, $dataLength);
			$offset += $dataLength;

			if (!Cid::forData($data)->equals($cid)) {
				throw new UnexpectedValueException('A CAR block does not match its CID.');
			}

			$key = $cid->toString();
			if (isset($blocks[$key])) {
				throw new InvalidArgumentException('The CAR archive contains a duplicate block.');
			}

			$blocks[$key] = $data;
		}

		return new self($roots[0], $blocks);
	}

	public function encode(): string
	{
		$car = '';
		self::writeTo($this->root, $this->blocks, static function (string $chunk) use (&$car): void {
			$car .= $chunk;
		});

		return $car;
	}

	/**
	 * Stream a CAR archive chunk by chunk without materializing it (or
	 * the whole block set) as one string: the header is yielded first,
	 * then each block as the iterable yields it. Every block keeps the
	 * size cap and CID digest verification {@see encode()} applies, and
	 * a repeated CID is refused (a map cannot repeat one, an iterator
	 * can) unless the caller guarantees uniqueness by construction —
	 * the seen-set costs one CID string per block, so paged/diff export
	 * sources (primary-key pages, map keys) pass false and pay nothing.
	 * Callers that must return one string collect the chunks — peak
	 * memory is then the archive plus one block instead of the archive
	 * plus the full block map.
	 *
	 * @param iterable<string, string> $blocks CID string to block bytes
	 *
	 * @return iterable<string>
	 */
	public static function chunks(Cid $root, iterable $blocks, bool $rejectDuplicates = true): iterable
	{
		$header = DagCbor::encode(['roots' => [$root], 'version' => 1]);
		yield Varint::encode(strlen($header)) . $header;

		$seen = [];
		foreach ($blocks as $key => $block) {
			$cid = Cid::fromString((string) $key);
			if ($rejectDuplicates) {
				if (isset($seen[$key])) {
					throw new InvalidArgumentException('A CAR archive contains a duplicate block.');
				}
				$seen[$key] = true;
			}

			if (strlen($block) > self::MAX_BLOCK_BYTES) {
				throw new InvalidArgumentException('A CAR block exceeds the maximum size.');
			}

			if (!Cid::forData($block)->equals($cid)) {
				throw new UnexpectedValueException('A CAR block does not match its CID.');
			}

			$payload = $cid->bytes() . $block;
			yield Varint::encode(strlen($payload)) . $payload;
		}
	}

	/**
	 * @param iterable<string, string> $blocks CID string to block bytes
	 * @param callable(string): void $emit
	 */
	public static function writeTo(Cid $root, iterable $blocks, callable $emit, bool $rejectDuplicates = true): void
	{
		foreach (self::chunks($root, $blocks, $rejectDuplicates) as $chunk) {
			$emit($chunk);
		}
	}
}
