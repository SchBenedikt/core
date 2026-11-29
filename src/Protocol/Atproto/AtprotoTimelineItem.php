<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelVerdict;
use DateTimeImmutable;
use Exception;

use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function trim;

/**
 * One post from an AppView timeline.
 *
 * The AppView returns a post view with the author, the engagement counters and
 * an optional embed. The core keeps those fields and nothing else: rendering
 * and identity mapping stay with the host, which owns the local account and
 * the UI. Media inside `embed` stays raw because the AppView already resolved
 * the blob URLs.
 */
final readonly class AtprotoTimelineItem
{
	/**
	 * @param array<string, mixed>|null $embed
	 */
	public function __construct(
		public string $uri,
		public string $cid,
		public string $authorDid,
		public string $authorHandle,
		public ?string $authorDisplayName,
		public string $text,
		public string $createdAt,
		public int $replyCount,
		public int $repostCount,
		public int $likeCount,
		public ?array $embed,
		public ?string $indexedAt = null,
		/** @var list<AtprotoLabel> labels the AppView attached to the post */
		public array $labels = [],
		/** The signed-in viewer's resolved label decision, when one was applied. */
		public ?AtprotoLabelVerdict $labelVerdict = null,
	) {
	}

	/**
	 * Reads one `feed[].post` view; an unusable entry is skipped, not guessed.
	 *
	 * @param array<string, mixed> $view
	 */
	public static function fromView(array $view): ?self
	{
		$uri = $view['uri'] ?? null;
		$cid = $view['cid'] ?? null;
		$author = $view['author'] ?? null;
		$text = $view['text'] ?? '';

		if (!is_string($uri) || !is_string($cid) || !is_array($author)) {
			return null;
		}

		$did = $author['did'] ?? null;
		$handle = $author['handle'] ?? null;
		if (!is_string($did) || !is_string($handle) || $did === '' || $handle === '') {
			return null;
		}

		$displayName = $author['displayName'] ?? null;
		$createdAt = $view['createdAt'] ?? null;
		$indexedAt = $view['indexedAt'] ?? null;
		$embed = $view['embed'] ?? null;
		$labels = $view['labels'] ?? null;

		return new self(
			$uri,
			$cid,
			$did,
			$handle,
			is_string($displayName) ? $displayName : null,
			is_string($text) ? $text : '',
			is_string($createdAt) ? $createdAt : '',
			self::count($view, 'replyCount'),
			self::count($view, 'repostCount'),
			self::count($view, 'likeCount'),
			is_array($embed) ? $embed : null,
			is_string($indexedAt) ? $indexedAt : null,
			self::labels($labels),
		);
	}

	/**
	 * Returns a copy carrying the viewer's resolved label decision. Used by
	 * the feed service after the host moderation filter; the AppView payload
	 * itself is never rewritten.
	 */
	public function withLabelVerdict(AtprotoLabelVerdict $verdict): self
	{
		return new self(
			uri: $this->uri,
			cid: $this->cid,
			authorDid: $this->authorDid,
			authorHandle: $this->authorHandle,
			authorDisplayName: $this->authorDisplayName,
			text: $this->text,
			createdAt: $this->createdAt,
			replyCount: $this->replyCount,
			repostCount: $this->repostCount,
			likeCount: $this->likeCount,
			embed: $this->embed,
			indexedAt: $this->indexedAt,
			labels: $this->labels,
			labelVerdict: $verdict,
		);
	}

	/**
	 * Reads the `labels` array of a post view; an entry without a usable
	 * value or labeler DID is dropped because a label without its labeler
	 * cannot be judged by the moderation policy. `neg`, `exp` and `uri` map
	 * to the label's negation, expiry and subject scope; an unparseable
	 * expiry drops the label because its lifetime cannot be judged.
	 *
	 * @return list<AtprotoLabel>
	 */
	private static function labels(mixed $labels): array
	{
		if (!is_array($labels)) {
			return [];
		}

		$result = [];
		foreach ($labels as $label) {
			if (!is_array($label)) {
				continue;
			}

			$value = $label['val'] ?? null;
			$src = $label['src'] ?? null;
			if (!is_string($value) || !is_string($src)) {
				continue;
			}

			$negated = $label['neg'] ?? false;
			if (!is_bool($negated)) {
				continue;
			}

			$expiresAt = null;
			$exp = $label['exp'] ?? null;
			if ($exp !== null) {
				if (!is_string($exp)) {
					continue;
				}

				$expiresAt = self::expiry($exp);
				if ($expiresAt === null) {
					continue;
				}
			}

			$subject = $label['uri'] ?? null;
			if ($subject !== null && !is_string($subject)) {
				continue;
			}

			try {
				$result[] = new AtprotoLabel(
					$value,
					$src,
					$negated,
					is_string($subject) ? $subject : null,
					$expiresAt,
				);
			} catch (\InvalidArgumentException) {
				continue;
			}
		}

		return $result;
	}

	private static function expiry(string $value): ?DateTimeImmutable
	{
		$value = trim($value);
		if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
			return null;
		}

		try {
			return new DateTimeImmutable($value);
		} catch (Exception) {
			return null;
		}
	}

	/**
	 * @param array<string, mixed> $view
	 */
	private static function count(array $view, string $key): int
	{
		$value = $view[$key] ?? 0;

		return is_int($value) && $value >= 0 ? $value : 0;
	}
}
