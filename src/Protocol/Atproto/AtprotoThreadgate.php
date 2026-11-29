<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\ReplyRule;
use AlohaSocial\Core\Support\Time;

/**
 * The `app.bsky.feed.threadgate` record that carries a post's reply policy to
 * the Bluesky side of the network.
 *
 * The gate uses the post's own record key in the threadgate collection, so a
 * republished post replaces its gate and deleting the post's records removes
 * both. A rule of `everyone` needs no record: a missing threadgate already
 * means everyone may reply. Every other rule maps its parts onto the
 * lexicon's `allow` entries — followers, following and mentioned have direct
 * equivalents, while `list:<id>` parts do not: core publishes no
 * `app.bsky.graph.list` records a remote threadgate could name, so list parts
 * are dropped and a rule made only of them closes the gate (`allow: []`),
 * which is narrower than the author's intent but never wider.
 */
final class AtprotoThreadgate
{
	public const COLLECTION = 'app.bsky.feed.threadgate';

	/**
	 * @return array<string, mixed>|null the record to write, or null when the
	 *                                   post allows everyone and no gate is needed
	 */
	public static function forPost(Post $post, string $postUri): ?array
	{
		$allow = self::allowOf($post->replyRule);
		if ($allow === null) {
			return null;
		}

		return [
			'$type' => self::COLLECTION,
			'post' => $postUri,
			'allow' => $allow,
			'createdAt' => Time::format($post->publishedAt),
		];
	}

	/**
	 * The `allow` entries for a stored reply rule, or null for `everyone`.
	 *
	 * @return list<array<string, mixed>>|null
	 */
	public static function allowOf(string $rule): ?array
	{
		$parts = ReplyRule::partsOf($rule);
		if ($parts === []) {
			return null;
		}

		$allow = [];
		foreach ($parts as $part) {
			$ruleName = match ($part) {
				ReplyRule::FOLLOWERS => 'followerRule',
				ReplyRule::FOLLOWING => 'followingRule',
				ReplyRule::MENTIONED => 'mentionRule',
				default => null,
			};
			if ($ruleName !== null) {
				$allow[] = ['$type' => self::COLLECTION . '#' . $ruleName];
			}
		}

		return $allow;
	}
}
