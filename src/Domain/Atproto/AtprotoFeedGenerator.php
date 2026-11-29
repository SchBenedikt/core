<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use InvalidArgumentException;

use function is_array;
use function is_int;
use function is_string;
use function mb_strlen;
use function trim;

/**
 * One `app.bsky.feed.generator` record as an AppView reports it.
 *
 * The AT URI and CID are the stable identity of the generator: the URI is
 * what a saved subscription stores and what `app.bsky.feed.getFeed` is
 * queried with, while the CID pins the exact record version that was
 * resolved. Display fields are a snapshot — an AppView may rewrite them —
 * so a host must not treat them as authorization or ownership proof.
 */
final readonly class AtprotoFeedGenerator
{
	public const COLLECTION = 'app.bsky.feed.generator';

	public const MAX_TEXT_LENGTH = 2000;

	public const MAX_CID_LENGTH = 256;

	/**
	 * @param string      $uri            `at://<did>/app.bsky.feed.generator/<rkey>`
	 * @param string      $cid            CID of the generator record
	 * @param string      $did            DID of the account that owns the generator
	 * @param string|null $creatorHandle  handle of the owning account, when known
	 */
	public function __construct(
		public string $uri,
		public string $cid,
		public string $did,
		public ?string $creatorHandle,
		public ?string $displayName,
		public ?string $description,
		public ?string $avatar,
		public ?string $createdAt,
		public int $likeCount,
	) {
		if (!self::isGeneratorUri($uri)) {
			throw new InvalidArgumentException('An AT Protocol feed generator needs a valid generator URI.');
		}

		if ($cid === '' || trim($cid) !== $cid || mb_strlen($cid) > self::MAX_CID_LENGTH) {
			throw new InvalidArgumentException('An AT Protocol feed generator needs a valid CID.');
		}

		if (!AtprotoIdentifiers::isDid($did)) {
			throw new InvalidArgumentException('An AT Protocol feed generator needs a valid owner DID.');
		}

		foreach (['displayName' => $displayName, 'description' => $description, 'avatar' => $avatar] as $field => $value) {
			if ($value !== null && mb_strlen($value) > self::MAX_TEXT_LENGTH) {
				throw new InvalidArgumentException('An AT Protocol feed generator ' . $field . ' is too long.');
			}
		}

		if ($likeCount < 0) {
			throw new InvalidArgumentException('An AT Protocol feed generator like count cannot be negative.');
		}
	}

	/**
	 * Whether an `at://` URI names an `app.bsky.feed.generator` record.
	 */
	public static function isGeneratorUri(mixed $uri): bool
	{
		return is_string($uri)
			&& AtprotoIdentifiers::isAtUri($uri)
			&& self::collectionOf($uri) === self::COLLECTION;
	}

	/**
	 * Reads one `app.bsky.feed.generator` view (`getFeedGenerator`,
	 * `getSuggestedFeeds` and record fetches share the shape). An unusable
	 * entry returns null rather than a guessed generator.
	 *
	 * @param array<string, mixed> $view
	 */
	public static function fromView(array $view): ?self
	{
		$uri = $view['uri'] ?? null;
		$cid = $view['cid'] ?? null;
		$did = $view['did'] ?? null;

		if (!is_string($uri) || !is_string($cid) || !is_string($did)) {
			return null;
		}

		$creator = $view['creator'] ?? null;
		$creatorHandle = is_array($creator) && is_string($creator['handle'] ?? null)
			? $creator['handle']
			: null;

		$displayName = $view['displayName'] ?? null;
		$description = $view['description'] ?? null;
		$avatar = $view['avatar'] ?? null;
		$createdAt = $view['createdAt'] ?? null;
		$likeCount = $view['likeCount'] ?? 0;

		try {
			return new self(
				uri: $uri,
				cid: $cid,
				did: $did,
				creatorHandle: $creatorHandle,
				displayName: is_string($displayName) ? $displayName : null,
				description: is_string($description) ? $description : null,
				avatar: is_string($avatar) ? $avatar : null,
				createdAt: is_string($createdAt) ? $createdAt : null,
				likeCount: is_int($likeCount) && $likeCount >= 0 ? $likeCount : 0,
			);
		} catch (InvalidArgumentException) {
			return null;
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'uri' => $this->uri,
			'cid' => $this->cid,
			'did' => $this->did,
			'handle' => $this->creatorHandle,
			'display_name' => $this->displayName,
			'description' => $this->description,
			'avatar' => $this->avatar,
			'created_at' => $this->createdAt,
			'like_count' => $this->likeCount,
		];
	}

	private static function collectionOf(string $uri): ?string
	{
		$parts = explode('/', $uri);

		return $parts[3] ?? null;
	}
}
