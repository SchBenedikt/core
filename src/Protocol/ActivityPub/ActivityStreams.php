<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\ActivityPub;

use function array_is_list;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * The bounded JSON-LD vocabulary the inbox understands.
 *
 * Peers do not all send the same ActivityStreams spelling: Mastodon and
 * Pixelfed use bare type names inside a large @context block, Misskey adds
 * its own namespaced fields, PeerTube embeds objects, and compact IRIs such
 * as `as:Note` appear in the wild. This class resolves the forms that name
 * the *same* ActivityStreams term — a bare name, an `as:`/`toot:` compact
 * IRI, or a full IRI inside one of the ActivityStreams namespaces — onto the
 * internal vocabulary. It deliberately does not fetch or interpret @context:
 * a remote context document is never retrieved, and a type IRI outside the
 * known namespaces is not truncated into a known name, so unknown required
 * types fail closed instead of being guessed at.
 */
final class ActivityStreams
{
	/** The canonical IRI of the public audience collection. */
	public const PUBLIC = 'https://www.w3.org/ns/activitystreams#Public';

	/**
	 * Activity types the inbox dispatches on, in canonical casing. Object
	 * types (Note, Video, …) are deliberately absent: they are resolved by
	 * {@see \AlohaSocial\Core\Domain\Federation\RemoteObjectType} instead.
	 */
	private const ACTIVITIES = [
		'Accept',
		'Add',
		'Announce',
		'Block',
		'Create',
		'Delete',
		'EmojiReact',
		'Flag',
		'Follow',
		'Like',
		'Move',
		'QuoteRequest',
		'Reject',
		'Undo',
		'Update',
	];

	/**
	 * Compact prefixes that peers define for ActivityStreams terms. `as:` is
	 * the standard prefix; `toot:` is the Mastodon namespace peers sometimes
	 * leave expanded (its Emoji term is the one that matters here).
	 */
	private const COMPACT_PREFIXES = ['as:', 'toot:'];

	/** Full IRIs that name the ActivityStreams vocabulary. */
	private const NAMESPACES = [
		'https://www.w3.org/ns/activitystreams',
		'http://www.w3.org/ns/activitystreams',
		'http://activitystreams.org/ns/activitystreams',
	];

	/** A type list is a set; only the first candidates are ever inspected. */
	private const MAX_TYPE_CANDIDATES = 16;

	private function __construct()
	{
	}

	/**
	 * The local names every candidate of a `type` value resolves to, in
	 * order. A string yields one name; a list yields one per string entry.
	 * Foreign IRIs and unknown compact prefixes are returned unchanged —
	 * they simply match nothing downstream.
	 *
	 * @return list<string>
	 */
	public static function typeNames(mixed $value): array
	{
		$names = [];
		foreach (self::typeCandidates($value) as $candidate) {
			$name = self::localName($candidate);
			if ($name !== null && !in_array($name, $names, true)) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * The first local name a `type` value carries, or null when the value
	 * has no usable string candidate.
	 */
	public static function typeName(mixed $value): ?string
	{
		return self::typeNames($value)[0] ?? null;
	}

	/**
	 * The activity type an inbox activity declares: the first candidate that
	 * names a dispatched activity type, or null when none does. A `type`
	 * list is a set, so the first *supported* entry wins and unsupported
	 * siblings do not poison it.
	 */
	public static function activityType(mixed $value): ?string
	{
		foreach (self::typeNames($value) as $name) {
			if (in_array($name, self::ACTIVITIES, true)) {
				return $name;
			}
		}

		return null;
	}

	/**
	 * The IRI an actor, object or audience reference carries.
	 *
	 * ActivityStreams allows a reference to be a bare IRI string or an
	 * object with `id`/`@id`/`href`; embedded actor documents are reduced
	 * to their id here. Anything else — lists, empty strings, numbers —
	 * resolves to null so callers keep failing closed.
	 */
	public static function reference(mixed $value): ?string
	{
		if (is_string($value)) {
			$id = trim($value);

			return $id === '' ? null : $id;
		}

		if (is_array($value)) {
			foreach (['id', '@id', 'href'] as $key) {
				$id = self::reference($value[$key] ?? null);
				if ($id !== null) {
					return $id;
				}
			}
		}

		return null;
	}

	/**
	 * Whether a `to`/`cc`/`audience` entry claims the public audience.
	 *
	 * Accepted spellings are the canonical IRI, the compact `as:Public`,
	 * the bare `Public`, and the legacy ActivityStreams namespaces. A
	 * foreign IRI that merely ends in `#Public` is not the public
	 * collection.
	 */
	public static function isPublic(mixed $value): bool
	{
		if (is_array($value) && array_is_list($value)) {
			foreach ($value as $entry) {
				if (self::isPublic($entry)) {
					return true;
				}
			}

			return false;
		}

		$id = self::reference($value);
		if ($id === null) {
			return false;
		}

		if ($id === 'Public' || $id === 'as:Public') {
			return true;
		}

		foreach (self::NAMESPACES as $namespace) {
			if ($id === $namespace . '#Public' || $id === $namespace . '/Public') {
				return true;
			}
		}

		return false;
	}

	/**
	 * An audience recipient normalized for comparison: the canonical public
	 * IRI for any accepted public spelling, otherwise the referenced IRI.
	 * Unresolvable entries return null and are ignored by the caller.
	 */
	public static function recipient(mixed $value): ?string
	{
		if (self::isPublic($value)) {
			return self::PUBLIC;
		}

		return self::reference($value);
	}

	/**
	 * @return list<string>
	 */
	private static function typeCandidates(mixed $value): array
	{
		if (is_string($value)) {
			return [$value];
		}

		if (!is_array($value)) {
			return [];
		}

		$candidates = [];
		foreach ($value as $entry) {
			if (count($candidates) >= self::MAX_TYPE_CANDIDATES) {
				break;
			}

			if (is_string($entry)) {
				$candidates[] = $entry;
			}
		}

		return $candidates;
	}

	/**
	 * The local name one type candidate denotes.
	 *
	 * ActivityStreams-namespace IRIs and the known compact prefixes resolve
	 * to their local name; every other value — bare names included — is
	 * returned unchanged so it can only match the vocabulary verbatim.
	 */
	private static function localName(string $candidate): ?string
	{
		$candidate = trim($candidate);
		if ($candidate === '') {
			return null;
		}

		foreach (self::NAMESPACES as $namespace) {
			foreach (['#', '/'] as $separator) {
				$prefix = $namespace . $separator;
				if (str_starts_with($candidate, $prefix)) {
					$name = substr($candidate, strlen($prefix));

					return $name === '' ? null : $name;
				}
			}
		}

		foreach (self::COMPACT_PREFIXES as $prefix) {
			if (str_starts_with($candidate, $prefix)) {
				$name = substr($candidate, strlen($prefix));

				return $name === '' ? null : $name;
			}
		}

		return $candidate;
	}
}
