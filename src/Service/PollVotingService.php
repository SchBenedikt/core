<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Post\Poll;
use AlohaSocial\Core\Domain\Post\PollVote;
use AlohaSocial\Core\Domain\Post\PollVoteRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use DateTimeImmutable;
use DateTimeZone;

use function array_is_list;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function preg_match;
use function sort;
use function trim;

/**
 * Local poll voting, shared by the neutral API route and the Mastodon
 * compatibility endpoint. Extracted from the Mastodon poll cluster so
 * the neutral route does not inherit the compatibility enable gate or
 * its exception shape; refusals carry stable reasons instead (see
 * {@see PollVoteException}).
 */
final class PollVotingService
{
	public function __construct(
		private readonly PostService $posts,
		private readonly ?PollVoteRepository $votes,
		private readonly ?Clock $clock = null,
	) {
	}

	private function now(): DateTimeImmutable
	{
		return $this->clock?->now() ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
	}

	/**
	 * Casts one vote, or returns the stored one for an identical retry.
	 * Visibility is the read rule: an invisible post, a missing post and
	 * a post without a poll all answer as not found.
	 *
	 * @param array<mixed> $choices option positions (int or digit string)
	 * @return array{post: Post, vote: PollVote}
	 */
	public function vote(string $userId, string $postId, array $choices): array
	{
		$post = $this->posts->getVisible($postId, $userId);
		$poll = $post->poll;
		if ($poll === null) {
			throw new PostNotFoundException($postId);
		}

		if ($poll->isExpired($this->now())) {
			throw new PollVoteException('poll_ended', 'This poll has ended.');
		}

		$positions = $this->validatedChoices($choices, $poll);
		$votes = $this->requireVotes();

		$existing = $this->findVote($votes, $post->id, $userId);
		if ($existing !== null) {
			if ($existing->positions === $positions) {
				return ['post' => $this->posts->getVisible($post->id, $userId), 'vote' => $existing];
			}

			throw new PollVoteException('already_voted', 'You have already voted in this poll.');
		}

		$vote = new PollVote(
			postId: $post->id,
			userId: $userId,
			positions: $positions,
			createdAt: $this->now(),
		);

		try {
			$votes->insert($vote);
		} catch (DatabaseException) {
			// Another request may have inserted the same row between the
			// read above and this insert. Return the winner for an
			// identical retry; anything else is a real conflict or a
			// missing table.
			$existing = $this->findVote($votes, $post->id, $userId);
			if ($existing !== null && $existing->positions === $positions) {
				return ['post' => $this->posts->getVisible($post->id, $userId), 'vote' => $existing];
			}

			if ($existing !== null) {
				throw new PollVoteException('already_voted', 'You have already voted in this poll.');
			}

			throw new PollVoteException('polls_not_configured', 'Poll voting storage is not configured.', 503);
		}

		return ['post' => $this->posts->getVisible($post->id, $userId), 'vote' => $vote];
	}

	/**
	 * @param array<mixed> $choices
	 * @return list<int>
	 */
	private function validatedChoices(array $choices, Poll $poll): array
	{
		if (!array_is_list($choices) || $choices === []) {
			throw new PollVoteException('validation_failed', 'choices must be a non-empty list of poll option positions.');
		}

		$positions = [];
		foreach ($choices as $choice) {
			if (is_int($choice)) {
				$position = $choice;
			} elseif (is_string($choice) && preg_match('/^\d+$/', trim($choice)) === 1) {
				$position = (int) $choice;
			} else {
				throw new PollVoteException('validation_failed', 'choices must contain poll option positions.');
			}

			if (!isset($poll->options[$position])) {
				throw new PollVoteException('validation_failed', 'A poll option does not exist.');
			}

			if (in_array($position, $positions, true)) {
				throw new PollVoteException('validation_failed', 'A poll option cannot be selected twice.');
			}

			$positions[] = $position;
		}

		if (!$poll->multiple && count($positions) !== 1) {
			throw new PollVoteException('validation_failed', 'This poll accepts exactly one choice.');
		}

		sort($positions);

		return $positions;
	}

	private function findVote(PollVoteRepository $votes, string $postId, string $userId): ?PollVote
	{
		try {
			return $votes->find($postId, $userId);
		} catch (DatabaseException) {
			throw new PollVoteException('polls_not_configured', 'Poll voting storage is not configured.', 503);
		}
	}

	private function requireVotes(): PollVoteRepository
	{
		if ($this->votes === null) {
			throw new PollVoteException('polls_not_configured', 'Poll voting storage is not configured.', 503);
		}

		return $this->votes;
	}
}
