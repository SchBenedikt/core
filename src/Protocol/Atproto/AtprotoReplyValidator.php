<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoIdentifiers;
use InvalidArgumentException;

use function array_is_list;
use function count;
use function explode;
use function is_array;
use function is_string;
use function strlen;
use function substr;
use function trim;

/**
 * Shared validation for the `reply` block of an `app.bsky.feed.post` record.
 *
 * Both writers of reply records use this: the publish path resolves remote
 * parents through `AtprotoRecordResolver`, and the native PDS checks the same
 * invariants against its own repository before a commit. A reply must name a
 * root and a parent as strong references to feed post records; anything else
 * fails closed instead of producing a record the AppView cannot thread.
 */
final class AtprotoReplyValidator
{
	/**
	 * The bounded ancestor walk shared by both writers. A chain deeper than
	 * this is refused rather than followed forever; it also bounds the number
	 * of record reads one reply costs.
	 */
	public const MAX_ANCESTOR_DEPTH = 64;

	private function __construct()
	{
	}

	/**
	 * The root and parent strong references of a record's `reply` block.
	 *
	 * @param array<string, mixed> $record
	 *
	 * @return array{rootUri: string, rootCid: string, parentUri: string, parentCid: string}|null
	 *         `null` when the record is not a reply
	 *
	 * @throws AtprotoReplyException when the block is malformed or points at
	 *                              records outside the feed post audience
	 */
	public static function references(array $record): ?array
	{
		$reply = $record['reply'] ?? null;
		if ($reply === null) {
			return null;
		}

		if (!is_array($reply) || array_is_list($reply)) {
			throw self::malformed('A reply block must be an object with root and parent references.');
		}

		[$rootUri, $rootCid] = self::reference($reply['root'] ?? null, 'root');
		[$parentUri, $parentCid] = self::reference($reply['parent'] ?? null, 'parent');

		return [
			'rootUri' => $rootUri,
			'rootCid' => $rootCid,
			'parentUri' => $parentUri,
			'parentCid' => $parentCid,
		];
	}

	/**
	 * Whether an AT URI names an `app.bsky.feed.post` record — the only
	 * audience a reply reference may point at.
	 */
	public static function isPostUri(string $uri): bool
	{
		$parts = self::parseUri($uri);

		return $parts !== null && $parts['collection'] === AtprotoPostRecord::COLLECTION;
	}

	/**
	 * Splits a validated AT URI into its repository parts.
	 *
	 * @return array{did: string, collection: string, rkey: string}|null
	 */
	public static function parseUri(string $uri): ?array
	{
		if (!AtprotoIdentifiers::isAtUri($uri)) {
			return null;
		}

		// at://did:plc:alice/app.bsky.feed.post/rkey — the DID never contains
		// a slash, so the first two separators split it cleanly.
		$parts = explode('/', substr($uri, 5), 3);
		if (count($parts) !== 3) {
			return null;
		}

		return ['did' => $parts[0], 'collection' => $parts[1], 'rkey' => $parts[2]];
	}

	/**
	 * @return array{0: string, 1: string} uri and cid of one strong reference
	 */
	private static function reference(mixed $value, string $kind): array
	{
		if (!is_array($value) || array_is_list($value)) {
			throw self::malformed('A reply ' . $kind . ' reference must be an object.');
		}

		$uri = $value['uri'] ?? null;
		$cid = $value['cid'] ?? null;
		if (!is_string($uri) || !AtprotoIdentifiers::isAtUri($uri)) {
			throw self::malformed('A reply ' . $kind . ' reference needs a valid AT URI.');
		}

		if (!is_string($cid) || $cid === '' || trim($cid) !== $cid || strlen($cid) > AtprotoRecord::MAX_CID_LENGTH) {
			throw self::malformed('A reply ' . $kind . ' reference needs a CID.');
		}

		if (!self::isPostUri($uri)) {
			throw new AtprotoReplyException(
				AtprotoReplyException::TARGET_INVALID,
				'A reply ' . $kind . ' reference must point at a feed post record.',
			);
		}

		return [$uri, $cid];
	}

	private static function malformed(string $message): AtprotoReplyException
	{
		return new AtprotoReplyException(AtprotoReplyException::MALFORMED, $message);
	}
}
