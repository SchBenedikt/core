<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

use InvalidArgumentException;

use function array_filter;
use function array_intersect;
use function array_pop;
use function array_slice;
use function array_unique;
use function array_values;
use function explode;
use function implode;
use function preg_match;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * Who may reply to one post, as the author set it.
 *
 * The rule is a small normalized string: `everyone` (the default), `nobody`,
 * or a comma-separated combination of `followers` (the author's followers),
 * `following` (the accounts the author follows), `mentioned` (the accounts
 * the post mentions) and up to five `list:<id>` parts naming the author's own
 * account lists. The parts are alternatives — any one of them admits the
 * replier — and the author always may reply to their own post.
 *
 * The same shape is what GoToSocial publishes as `interactionPolicy.canReply`
 * and what a Bluesky threadgate expresses, so keeping it a string keeps the
 * stored form, the wire form and the client form identical.
 */
final readonly class ReplyRule
{
	public const EVERYONE = 'everyone';

	public const FOLLOWERS = 'followers';

	public const FOLLOWING = 'following';

	public const MENTIONED = 'mentioned';

	public const NOBODY = 'nobody';

	/** The prefix of a part that names one of the author's account lists. */
	public const LIST_PREFIX = 'list:';

	/** A threadgate takes five rules at most; the plain parts come first. */
	public const MAX_PARTS = 5;

	public const MAX_LENGTH = 255;

	/** @var list<string> the non-list parts, in their canonical order */
	private const PART_ORDER = [self::FOLLOWERS, self::FOLLOWING, self::MENTIONED];

	private function __construct(
		public string $rule,
	) {
		if (strlen($rule) > self::MAX_LENGTH) {
			throw new InvalidArgumentException('A reply rule is too long.');
		}
	}

	public static function everyone(): self
	{
		return new self(self::EVERYONE);
	}

	/**
	 * The stored/wire form of a rule: anything unrecognized collapses to
	 * `everyone`, `nobody` only ever stands alone, the plain parts keep their
	 * canonical order and at most {@see MAX_PARTS} parts survive.
	 */
	public static function normalize(string $rule): string
	{
		$parts = [];
		foreach (explode(',', strtolower(trim($rule))) as $part) {
			$part = trim($part);
			if ($part !== '') {
				$parts[] = $part;
			}
		}
		$parts = array_values(array_unique($parts));

		if ($parts === [self::NOBODY]) {
			return self::NOBODY;
		}

		$kept = array_values(array_intersect(self::PART_ORDER, $parts));
		foreach ($parts as $part) {
			if (self::isListPart($part)) {
				$kept[] = $part;
			}
		}
		$kept = array_slice($kept, 0, self::MAX_PARTS);

		return $kept === [] ? self::EVERYONE : implode(',', $kept);
	}

	/**
	 * A rule as stored on the post: the normalized form, except that a rule
	 * which named only parts the instance cannot honor becomes `nobody`
	 * rather than silently widening to `everyone`.
	 *
	 * Syntactic cleanup alone cannot know whether a `list:<id>` belongs to
	 * the author; {@see \AlohaSocial\Core\Service\ReplyPolicyService} applies
	 * that check on top of this normalization.
	 */
	public static function forAuthor(?string $rule): string
	{
		if ($rule === null) {
			return self::EVERYONE;
		}

		$normalized = self::normalize($rule);
		$hadParts = self::partsOf($normalized) !== [];

		// A rule that kept nothing but was not literally "everyone" asked for
		// a restriction this instance cannot express: fail closed.
		if (!$hadParts && strtolower(trim($rule)) !== '' && strtolower(trim($rule)) !== self::EVERYONE) {
			return self::NOBODY;
		}

		return $normalized;
	}

	/**
	 * The tolerant read of a stored rule: an unknown or malformed value is
	 * `everyone`, because a stored row always carries a normalized rule and a
	 * corrupt one must not lock a thread forever.
	 */
	public static function fromStored(?string $rule): self
	{
		return new self(self::normalize($rule ?? self::EVERYONE));
	}

	/**
	 * @return list<string>
	 */
	public static function partsOf(string $rule): array
	{
		$normalized = self::normalize($rule);
		if ($normalized === self::EVERYONE) {
			return [];
		}

		return explode(',', $normalized);
	}

	public static function isListPart(string $part): bool
	{
		// A list part names one of the author's account lists; the id shape is
		// the repository's business, so only the prefix and a bounded,
		// whitespace-free tail are checked here.
		return preg_match('/^' . self::LIST_PREFIX . '\S{1,64}$/', $part) === 1;
	}

	/**
	 * @return list<string>
	 */
	public function parts(): array
	{
		return self::partsOf($this->rule);
	}

	public function isRestricted(): bool
	{
		return $this->rule !== self::EVERYONE;
	}

	/**
	 * Whether the rule names a `list:<id>` part at all.
	 */
	public function hasListParts(): bool
	{
		foreach ($this->parts() as $part) {
			if (self::isListPart($part)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The `list:<id>` parts of the rule, as bare list ids.
	 *
	 * @return list<string>
	 */
	public function listIds(): array
	{
		$ids = [];
		foreach ($this->parts() as $part) {
			if (self::isListPart($part)) {
				$ids[] = substr($part, strlen(self::LIST_PREFIX));
			}
		}

		return $ids;
	}

	/**
	 * What a refusal says, in the words the API and the inbox log share.
	 */
	public function describe(): string
	{
		if ($this->rule === self::NOBODY) {
			return 'The author of this post allows no replies.';
		}

		$who = [];
		foreach ($this->parts() as $part) {
			$who[] = match (true) {
				$part === self::FOLLOWERS => "the author's followers",
				$part === self::FOLLOWING => 'the accounts the author follows',
				$part === self::MENTIONED => 'the accounts the post mentions',
				self::isListPart($part) => "the members of one of the author's lists",
				default => null,
			};
		}
		$who = array_values(array_unique(array_filter($who, static fn (?string $one): bool => $one !== null && $one !== '')));

		if ($who === []) {
			return 'The author of this post allows no replies.';
		}

		$last = array_pop($who);
		$allowed = $who === [] ? $last : implode(', ', $who) . ' and ' . $last;

		return 'The author of this post allows replies only from ' . $allowed . '.';
	}
}
