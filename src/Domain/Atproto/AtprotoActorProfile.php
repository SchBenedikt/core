<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use function array_is_list;
use function count;
use function filter_var;
use function is_array;
use function is_string;
use function mb_strlen;
use function parse_url;
use function preg_match_all;
use function strlen;
use function strtolower;
use function trim;

/**
 * A readable projection of one remote `app.bsky.actor.profile` record.
 *
 * Like `AtprotoPostProjection` this is a read model over the opaque stored
 * record: the scalar fields are bounded by the lexicon and each entry of the
 * ordered `links` array is resolved against its `app.bsky.actor.link` record.
 * A link whose record is missing, deleted, of the wrong collection or no
 * longer matches the pinned CID is dropped — the AppView resolves links the
 * same way — and a malformed scalar is treated as absent rather than guessed.
 */
final readonly class AtprotoActorProfile
{
	public const COLLECTION = 'app.bsky.actor.profile';

	public const MAX_DISPLAY_NAME_LENGTH = 640;

	public const MAX_DISPLAY_NAME_GRAPHEMES = 64;

	public const MAX_DESCRIPTION_LENGTH = 2560;

	public const MAX_DESCRIPTION_GRAPHEMES = 256;

	public const MAX_PRONOUNS_LENGTH = 200;

	public const MAX_PRONOUNS_GRAPHEMES = 20;

	public const MAX_LINKS = 10;

	public const MAX_URL_LENGTH = 2048;

	public const MAX_TITLE_LENGTH = 320;

	public const MAX_TITLE_GRAPHEMES = 40;

	/**
	 * @param list<AtprotoActorProfileLink> $links in profile display order
	 * @param list<AtprotoLabel> $labels labels retained from the latest accepted event
	 */
	public function __construct(
		public string $uri,
		public string $cid,
		public string $did,
		public ?string $handle,
		public ?string $displayName,
		public ?string $description,
		public ?string $pronouns,
		public ?string $website,
		public ?string $pinnedPostUri,
		public ?string $joinedViaStarterPackUri,
		public array $links,
		public array $labels = [],
		public ?AtprotoLabelVerdict $labelVerdict = null,
	) {
	}

	/**
	 * @param AtprotoRemoteRecord $profile     the stored profile record
	 * @param array<string, AtprotoRemoteRecord> $linkRecords live link records
	 *        keyed by AT URI, fetched for the profile's `links` references
	 */
	public static function fromRecords(
		AtprotoRemoteRecord $profile,
		array $linkRecords,
		?string $handle = null,
	): ?self {
		if ($profile->deleted
			|| $profile->collection !== self::COLLECTION
			|| $profile->cid === null
			|| $profile->cid === ''
		) {
			return null;
		}

		$record = $profile->record;

		return new self(
			$profile->uri,
			$profile->cid,
			$profile->did,
			$handle,
			self::text($record['displayName'] ?? null, self::MAX_DISPLAY_NAME_LENGTH, self::MAX_DISPLAY_NAME_GRAPHEMES),
			self::text($record['description'] ?? null, self::MAX_DESCRIPTION_LENGTH, self::MAX_DESCRIPTION_GRAPHEMES),
			self::text($record['pronouns'] ?? null, self::MAX_PRONOUNS_LENGTH, self::MAX_PRONOUNS_GRAPHEMES),
			self::httpsUrl($record['website'] ?? null),
			self::atUri($record['pinnedPost'] ?? null),
			self::atUri($record['joinedViaStarterPack'] ?? null),
			self::links($record['links'] ?? null, $linkRecords),
			$profile->labels,
		);
	}

	/**
	 * Returns a copy carrying the viewer's resolved label decision. Used by
	 * the sync read path after the viewer label policy ran; the stored
	 * record itself is never rewritten.
	 */
	public function withLabelVerdict(AtprotoLabelVerdict $verdict): self
	{
		return new self(
			uri: $this->uri,
			cid: $this->cid,
			did: $this->did,
			handle: $this->handle,
			displayName: $this->displayName,
			description: $this->description,
			pronouns: $this->pronouns,
			website: $this->website,
			pinnedPostUri: $this->pinnedPostUri,
			joinedViaStarterPackUri: $this->joinedViaStarterPackUri,
			links: $this->links,
			labels: $this->labels,
			labelVerdict: $verdict,
		);
	}

	/**
	 * Resolves the profile's ordered link references. The array order is the
	 * display order; only the first `MAX_LINKS` entries are considered, as the
	 * lexicon caps the field.
	 *
	 * @param array<string, AtprotoRemoteRecord> $linkRecords
	 *
	 * @return list<AtprotoActorProfileLink>
	 */
	private static function links(mixed $value, array $linkRecords): array
	{
		if ($value === null) {
			return [];
		}

		if (!is_array($value) || !array_is_list($value)) {
			return [];
		}

		$links = [];
		foreach ($value as $ref) {
			if (count($links) >= self::MAX_LINKS) {
				break;
			}

			if (!is_array($ref) || array_is_list($ref)) {
				continue;
			}

			$uri = $ref['uri'] ?? null;
			$cid = $ref['cid'] ?? null;
			if (!is_string($uri) || !AtprotoIdentifiers::isAtUri($uri)
				|| !is_string($cid) || $cid === '' || trim($cid) !== $cid
				|| strlen($cid) > AtprotoEvent::MAX_CID_LENGTH
			) {
				continue;
			}

			$record = $linkRecords[$uri] ?? null;
			if ($record === null
				|| $record->deleted
				|| $record->collection !== 'app.bsky.actor.link'
				|| $record->cid !== $cid
			) {
				continue;
			}

			$link = self::link($record, $uri, $cid);
			if ($link !== null) {
				$links[] = $link;
			}
		}

		return $links;
	}

	private static function link(AtprotoRemoteRecord $record, string $uri, string $cid): ?AtprotoActorProfileLink
	{
		$body = $record->record;
		$url = $body['url'] ?? null;
		if (!is_string($url)
			|| strlen($url) > self::MAX_URL_LENGTH
			|| self::httpsUrl($url) === null
		) {
			return null;
		}

		$title = self::text($body['title'] ?? null, self::MAX_TITLE_LENGTH, self::MAX_TITLE_GRAPHEMES);

		return new AtprotoActorProfileLink(
			$uri,
			$cid,
			$url,
			$title,
			self::blobCid($body['icon'] ?? null),
		);
	}

	private static function blobCid(mixed $blob): ?string
	{
		if (!is_array($blob) || array_is_list($blob)) {
			return null;
		}

		$ref = $blob['ref'] ?? null;
		$cid = is_array($ref) ? ($ref['$link'] ?? null) : $ref;
		if (!is_string($cid) || $cid === '' || trim($cid) !== $cid
			|| strlen($cid) > AtprotoEvent::MAX_CID_LENGTH
		) {
			return null;
		}

		return $cid;
	}

	private static function atUri(mixed $reference): ?string
	{
		if (!is_array($reference) || array_is_list($reference)) {
			return null;
		}

		$uri = $reference['uri'] ?? null;

		return is_string($uri) && AtprotoIdentifiers::isAtUri($uri) ? $uri : null;
	}

	private static function httpsUrl(mixed $value): ?string
	{
		if (!is_string($value) || $value === '' || strlen($value) > self::MAX_URL_LENGTH) {
			return null;
		}

		$scheme = parse_url($value, PHP_URL_SCHEME);
		$host = parse_url($value, PHP_URL_HOST);
		if (!is_string($scheme) || !is_string($host) || $host === ''
			|| strtolower($scheme) !== 'https'
		) {
			return null;
		}

		return filter_var($value, FILTER_VALIDATE_URL) !== false ? $value : null;
	}

	/**
	 * A bounded string field: trimmed, within the lexicon's character and
	 * grapheme limits. Anything else reads as absent.
	 */
	private static function text(mixed $value, int $maxLength, int $maxGraphemes): ?string
	{
		if (!is_string($value)) {
			return null;
		}

		$value = trim($value);
		if ($value === '' || mb_strlen($value) > $maxLength) {
			return null;
		}

		$graphemes = preg_match_all('/\X/u', $value);
		if ($graphemes === false || $graphemes > $maxGraphemes) {
			return null;
		}

		return $value;
	}
}
