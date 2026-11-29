<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\LinkCard;

use AlohaSocial\Core\Domain\LinkCard\LinkCard;
use AlohaSocial\Core\Domain\LinkCard\LinkCardRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkExtractor;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Config\Config;

/**
 * Schedules and invalidates link preview cards for local posts.
 *
 * The privacy gate lives here and only here: a card is queued exclusively for
 * a live post whose visibility is publicly dereferenceable (public or
 * unlisted). Followers-only and direct posts never produce a fetch, so a
 * private link cannot leak to a third-party server through our request.
 * Scheduling is idempotent per revision: it clears older rows first, so an
 * edit can never leave a card for content that no longer exists.
 */
final class LinkCardService
{
	public const CONFIG_APP = 'social';

	public const CONFIG_ENABLED = 'link_preview.enabled';

	public function __construct(
		private readonly LinkCardRepository $cards,
		private readonly JobQueue $queue,
		private readonly Config $config,
	) {
	}

	/**
	 * Drops every card of the post, then queues a fetch when the post is
	 * eligible. Called inside the post write transaction on create and edit.
	 */
	public function schedule(Post $post): void
	{
		$this->cards->removeForPost($post->id);

		if (!$this->enabled() || !$post->visibility->isPubliclyVisible()) {
			return;
		}

		$url = LinkExtractor::first($post->content);
		if ($url === null) {
			return;
		}

		$this->queue->push(
			JobType::LINK_PREVIEW,
			[
				'post_id' => $post->id,
				'revision' => $post->revision,
				'url' => $url,
			],
			subject: JobSubject::account($post->authorId),
		);
	}

	/**
	 * Removes every card of a post. Called on delete.
	 */
	public function removeForPost(string $postId): void
	{
		$this->cards->removeForPost($postId);
	}

	public function enabled(): bool
	{
		return $this->config->getBool(self::CONFIG_APP, self::CONFIG_ENABLED, true);
	}

	public function cardForPost(Post $post): ?LinkCard
	{
		return $this->cards->forPosts([$post->id])[$post->id] ?? null;
	}

	/**
	 * @param list<string> $postIds
	 *
	 * @return array<string, LinkCard> keyed by post id
	 */
	public function cardsForPosts(array $postIds): array
	{
		return $this->cards->forPosts($postIds);
	}

	/**
	 * The API shape of one card. The image is resolved by the caller through
	 * the media service; only its attachment id is stored here.
	 *
	 * @return array<string, mixed>
	 */
	public function present(LinkCard $card, ?string $imageUrl = null): array
	{
		return [
			'url' => $card->url,
			'title' => $card->title,
			'description' => $card->description,
			'image_url' => $imageUrl,
		];
	}
}
