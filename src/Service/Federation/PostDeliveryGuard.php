<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Post\PostRepository;

use function in_array;
use function is_int;
use function is_string;

/**
 * Applies the per-object ordering rule for post activities at dispatch time.
 *
 * A `Create`, `Update` or `Delete` job is a snapshot from enqueue time. The
 * guard re-reads the post and answers "still current?" so a retry cannot
 * resurrect or regress what a later activity already superseded:
 *
 * - a deleted post only accepts its `Delete`: a queued `Create` or `Update`
 *   must not bring the object back;
 * - a `Create` is current only while the post is still at revision 1 — an
 *   edit before first delivery means the queued `Update` jobs carry the
 *   newer state, and a stale revision-1 `Create` arriving last would regress
 *   the peer;
 * - an `Update` is current only while no newer revision exists: a strictly
 *   older `Update` retry must not overwrite a newer one the peer already
 *   applied;
 * - a `Delete` is always current: it is idempotent at the peer.
 */
final class PostDeliveryGuard implements OutboundInteractionGuard
{
	private const OPERATIONS = ['create', 'update', 'delete'];

	public function __construct(
		private readonly PostRepository $posts,
	) {
	}

	public function isCurrent(array $descriptor): bool
	{
		$postId = $descriptor['post_id'] ?? null;
		$operation = $descriptor['operation'] ?? null;
		$revision = $descriptor['revision'] ?? null;

		if (
			!is_string($postId) || $postId === ''
			|| !is_string($operation) || !in_array($operation, self::OPERATIONS, true)
			|| !is_int($revision) || $revision < 1
		) {
			throw new InvalidJobPayloadException(
				'A post delivery guard needs post_id, operation and revision.',
			);
		}

		$post = $this->posts->find($postId);
		if ($post === null) {
			return false;
		}

		if ($post->isDeleted()) {
			return $operation === 'delete';
		}

		return match ($operation) {
			'create' => $post->revision === $revision,
			'update' => $post->revision === $revision,
			'delete' => false,
		};
	}
}
