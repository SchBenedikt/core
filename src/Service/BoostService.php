<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\InboxResolver;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobSubject;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Platform\Events\EventBroker;
use AlohaSocial\Core\Platform\Events\StreamAudience;
use AlohaSocial\Core\Platform\Events\StreamEventDraft;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Support\IdGenerator;
use AlohaSocial\Core\Support\Time;
use Throwable;

use function array_filter;
use function array_unique;
use function array_values;
use function in_array;
use function is_string;

/**
 * Sharing and unsharing a visible local post.
 *
 * Only public and unlisted posts can be boosted: a narrower post is not
 * addressed to the booster's followers, so announcing it would create a new
 * audience. The local row, its stream event and the delivery jobs commit in
 * one transaction, so a queue failure rolls the whole boost back and the
 * caller can retry. A follower-inbox lookup or activity-build failure still
 * only skips the federation fan-out, never the local action.
 */
final class BoostService
{
	public function __construct(
		private readonly PostService $posts,
		private readonly BoostRepository $boosts,
		private readonly Clock $clock,
		private readonly IdGenerator $ids,
		private readonly ?JobQueue $queue = null,
		private readonly ?ActivityFactory $activities = null,
		private readonly ?InboxResolver $inboxes = null,
		private readonly ?NotificationService $notifications = null,
		private readonly ?EventBroker $events = null,
		private readonly ?LocalRelationshipService $relationships = null,
		private readonly ?TransactionRunner $transactions = null,
	) {
	}

	/**
	 * @throws \AlohaSocial\Core\Domain\Post\PostNotFoundException when the post is not visible
	 */
	public function boost(string $userId, string $postId): BoostResult
	{
		$post = $this->posts->getVisible($postId, $userId);
		if (!in_array($post->visibility, [Visibility::Public, Visibility::Unlisted], true)) {
			throw new ValidationException([
				'visibility' => 'Only public and unlisted posts can be boosted.',
			]);
		}

		$existing = $this->boosts->findByUserAndPost($userId, $post->id);
		if ($existing !== null) {
			return new BoostResult($existing, false);
		}

		$boost = new Boost(
			id: 'boost-' . $this->ids->generate(),
			userId: $userId,
			postId: $post->id,
			createdAt: Time::toSecondPrecision($this->clock->now()),
		);

		$delivery = $this->deliveryPlan($boost, false);
		$persist = function () use ($boost, $post, $delivery): void {
			$this->boosts->insert($boost);
			$this->events?->publish($this->streamEventFor($boost, $post, 'status.created'));
			if ($delivery !== null) {
				$this->enqueueDeliveries($delivery);
			}
		};

		try {
			$this->write($persist);
		} catch (DatabaseException $exception) {
			// The unique (user, post) index is the authority. Two concurrent
			// taps of the same button answer with the stored winner.
			$winner = $this->boosts->findByUserAndPost($userId, $post->id);
			if ($winner !== null) {
				return new BoostResult($winner, false);
			}

			throw $exception;
		}

		$this->notifications?->recordReblog($post->authorId, $userId, $post->id);

		return new BoostResult($boost, true);
	}

	/**
	 * @return bool whether a local boost was removed
	 */
	public function unboost(string $userId, string $postId): bool
	{
		$boost = $this->boosts->findByUserAndPost($userId, $postId);
		if ($boost === null) {
			return false;
		}
		try {
			$post = $this->posts->get($postId);
		} catch (PostNotFoundException) {
			$post = null;
		}
		$delivery = $this->deliveryPlan($boost, true);
		$removed = false;
		$this->write(function () use ($userId, $postId, $boost, $post, $delivery, &$removed): void {
			$removed = $this->boosts->remove($userId, $postId);
			if ($removed) {
				if ($post !== null) {
					$this->events?->publish($this->streamEventFor($boost, $post, 'status.deleted'));
				}
				if ($delivery !== null) {
					$this->enqueueDeliveries($delivery);
				}
			}
		});
		if (!$removed) {
			return false;
		}

		return true;
	}

	private function write(callable $work): void
	{
		if ($this->transactions === null) {
			$work();
			return;
		}

		$this->transactions->transaction($work);
	}

	private function streamEventFor(Boost $boost, Post $post, string $name): StreamEventDraft
	{
		$audience = $post->visibility === Visibility::Public
			? StreamAudience::Public
			: StreamAudience::Followers;
		$recipientIds = array_values(array_unique([
			$boost->userId,
			...($this->relationships?->localFollowerIds($boost->userId) ?? []),
		]));

		return new StreamEventDraft(
			name: $name,
			audience: $audience,
			actorId: $boost->userId,
			recipientIds: $recipientIds,
			payload: ['status_id' => $boost->id],
			occurredAt: $name === 'status.created'
				? Time::format($boost->createdAt)
				: Time::format($this->clock->now()),
		);
	}

	/**
	 * Resolves the follower inboxes and builds the Announce/Undo activity
	 * before the write transaction opens. Read and configuration failures
	 * only skip the fan-out; they must not roll the local action back.
	 *
	 * @return array{activity: array<string, mixed>, key_id: string, inboxes: list<string>, user_id: string}|null
	 */
	private function deliveryPlan(Boost $boost, bool $undo): ?array
	{
		if ($this->queue === null || $this->activities === null || $this->inboxes === null) {
			return null;
		}

		try {
			$inboxes = array_values(array_unique(array_filter(
				$this->inboxes->inboxesFor($boost->userId),
				static fn (mixed $inbox): bool => is_string($inbox) && trim($inbox) !== '',
			)));
		} catch (Throwable) {
			// A failing follower lookup must not turn the local action into a 500.
			return null;
		}
		if ($inboxes === []) {
			return null;
		}

		try {
			$activity = $undo
				? $this->activities->undoAnnounce($boost)
				: $this->activities->announce($boost);
			$keyId = $this->activities->keyId($boost->userId);
		} catch (ConfigurationException) {
			return null;
		}

		return ['activity' => $activity, 'key_id' => $keyId, 'inboxes' => $inboxes, 'user_id' => $boost->userId];
	}

	/**
	 * @param array{activity: array<string, mixed>, key_id: string, inboxes: list<string>, user_id: string} $delivery
	 */
	private function enqueueDeliveries(array $delivery): void
	{
		foreach ($delivery['inboxes'] as $inbox) {
			$this->queue?->push(JobType::FEDERATION_DELIVER, [
				'inbox' => $inbox,
				'activity' => $delivery['activity'],
				'key_id' => $delivery['key_id'],
			], subject: JobSubject::account($delivery['user_id']));
		}
	}
}
