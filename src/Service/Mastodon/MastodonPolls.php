<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Post\Poll;
use AlohaSocial\Core\Domain\Post\PollOption;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPoll;
use AlohaSocial\Core\Service\Federation\RemotePollException;
use AlohaSocial\Core\Service\Federation\RemotePollService;
use AlohaSocial\Core\Service\PollVoteException;
use AlohaSocial\Core\Service\PollVotingService;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Poll endpoints of the Mastodon compatibility API: local poll reads and
 * votes, remote Question reads and votes, and the shared poll input
 * parsing createStatus uses. Extracted verbatim from MastodonService;
 * visibility and remote-poll presentation resolve through
 * MastodonSupport.
 */

final class MastodonPolls
{
	public function __construct(
		private readonly MastodonSupport $support,
		private readonly MastodonPresenter $presenter,
		private readonly ?RemotePollService $remotePolls,
		private readonly ?FollowingRepository $followingRepository,
		private readonly PollVotingService $pollVoting,
	) {
	}

	/**
	 * Reads one local poll, including the viewer's own choices when the host
	 * supplied an authenticated user id.
	 *
	 * @return array<string, mixed>
	 */
	public function showPoll(string $pollId, ?string $viewerId): array
	{
		$this->support->requireEnabled();
		if ($this->isRemotePollId($pollId)) {
			try {
				$this->requireRemotePollAccess($pollId, $viewerId);
				return $this->support->remoteMastodonPoll($this->requireRemotePolls()->present($pollId, $viewerId));
			} catch (RemotePollException $exception) {
				throw new MastodonRequestException($exception->status, $exception->reason, $exception->getMessage());
			}
		}

		$post = $this->pollPost($pollId, $viewerId);
		$poll = $this->presenter->poll($post, $viewerId);
		if ($poll === null) {
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}

		return $poll;
	}

	/**
	 * Records one local account's choices and returns the updated poll.
	 *
	 * A retry with the same positions is an idempotent success; a different
	 * vote from the same account is refused. The repository's primary key is
	 * the race-safe authority, while this check keeps the response friendly.
	 *
	 * @param list<int|string> $choices option positions from the Mastodon request
	 *
	 * @return array<string, mixed>
	 */
	public function votePoll(string $userId, string $pollId, array $choices): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		if ($this->isRemotePollId($pollId)) {
			$positions = [];
			foreach ($choices as $choice) {
				if (is_int($choice)) {
					$positions[] = $choice;
				} elseif (is_string($choice) && preg_match('/^\\d+$/', trim($choice)) === 1) {
					$positions[] = (int) $choice;
				} else {
					throw new MastodonRequestException(422, 'validation_failed', 'choices must contain poll option positions.');
				}
			}

			try {
				$this->requireRemotePollAccess($pollId, $userId);
				return $this->support->remoteMastodonPoll($this->requireRemotePolls()->vote($userId, $pollId, $positions, $this->support->now()));
			} catch (RemotePollException $exception) {
				throw new MastodonRequestException($exception->status, $exception->reason, $exception->getMessage());
			}
		}

		// Keep pollPost() for the established error messages (malformed
		// id, invisible status, poll-less post); the vote itself is the
		// shared neutral service, reasons forwarded verbatim.
		$post = $this->pollPost($pollId, $userId);
		if ($post->poll === null) {
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}

		try {
			$result = $this->pollVoting->vote($userId, $post->id, $choices);
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		} catch (PollVoteException $exception) {
			throw new MastodonRequestException($exception->status, $exception->reason, $exception->getMessage());
		}

		return $this->presenter->poll($result['post'], $userId, $result['vote'], true) ?? [];
	}

	/**
	 * The raw Mastodon `poll` parameter as an unresolved spec.
	 *
	 * A scheduled status keeps `expires_in` relative: the poll's lifetime
	 * starts when the post is published, not when it is queued.
	 *
	 * @param array<string, mixed> $input
	 */
	public function scheduledPollSpec(array $input): ScheduledPoll
	{
		return $this->pollSpecFromInput($input);
	}

	/**
	 * Resolves the stable `poll-<postId>` projection back to its visible post.
	 *
	 * A poll has no separate id table. A malformed, missing or invisible id is
	 * the same 404 as a missing status, so the response cannot reveal whether
	 * the post exists.
	 */
	private function pollPost(string $pollId, ?string $viewerId): Post
	{
		if (!str_starts_with($pollId, 'poll-') || strlen($pollId) <= 5) {
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}

		$post = $this->support->visiblePost(substr($pollId, 5), $viewerId);
		if ($post->poll === null) {
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}

		return $post;
	}

	private function isRemotePollId(string $pollId): bool
	{
		return filter_var($pollId, FILTER_VALIDATE_URL) !== false
			&& in_array(strtolower((string) parse_url($pollId, PHP_URL_SCHEME)), ['http', 'https'], true);
	}

	private function requireRemotePolls(): RemotePollService
	{
		if ($this->remotePolls === null) {
			throw new MastodonRequestException(503, 'polls_not_configured', 'Remote poll storage is not configured.');
		}

		return $this->remotePolls;
	}

	private function requireRemotePollAccess(string $pollId, ?string $viewerId): void
	{
		$polls = $this->requireRemotePolls();
		$poll = $polls->find($pollId);
		$follow = $viewerId === null ? null : $this->followingRepository?->find($viewerId, $poll->actorId);
		if ($follow?->state !== FollowState::Accepted) {
			// Remote Question rows do not retain their original audience. Only
			// expose them through this compatibility endpoint to accepted followers.
			throw new MastodonRequestException(404, 'not_found', 'Poll not found.');
		}
	}

	/**
	 * Maps the Mastodon `poll` parameter into the core value object.
	 *
	 * `expires_in` wins when both expiration forms are present. The bounds are
	 * the same values the instance endpoint advertises, so a client cannot
	 * create a poll the server would describe as unsupported.
	 *
	 * @param array<string, mixed> $input
	 */
	public function pollFromInput(array $input): Poll
	{
		return $this->pollSpecFromInput($input)->resolve($this->support->now());
	}

	/**
	 * @param array<string, mixed> $input
	 */
	private function pollSpecFromInput(array $input): ScheduledPoll
	{
		$rawOptions = $input['options'] ?? null;
		if (!is_array($rawOptions) || !array_is_list($rawOptions)) {
			throw new MastodonRequestException(422, 'validation_failed', 'poll options must be a list.');
		}

		$options = [];
		foreach ($rawOptions as $rawOption) {
			if (!is_string($rawOption)) {
				throw new MastodonRequestException(422, 'validation_failed', 'poll options must be strings.');
			}

			$title = trim($rawOption);
			if ($title === '') {
				throw new MastodonRequestException(422, 'validation_failed', 'A poll option must not be empty.');
			}

			if (mb_strlen($title) > PollOption::MAX_TITLE_LENGTH) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'A poll option may be at most ' . PollOption::MAX_TITLE_LENGTH . ' characters long.',
				);
			}

			try {
				$options[] = new PollOption($title);
			} catch (InvalidArgumentException $exception) {
				throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
			}
		}

		if (count($options) < Poll::MIN_OPTIONS || count($options) > Poll::MAX_OPTIONS) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'A poll needs between ' . Poll::MIN_OPTIONS . ' and ' . Poll::MAX_OPTIONS . ' options.',
			);
		}

		[$expiresIn, $expiresAt] = $this->pollExpirySpec($input);

		return new ScheduledPoll(
			options: $options,
			multiple: $this->pollBoolean($input['multiple'] ?? false, 'multiple'),
			hideTotals: $this->pollBoolean($input['hide_totals'] ?? false, 'hide_totals'),
			expiresInSeconds: $expiresIn,
			expiresAt: $expiresAt,
		);
	}

	/**
	 * Exactly one expiry form, validated but not yet resolved against a
	 * publication time.
	 *
	 * @param array<string, mixed> $input
	 * @return array{?int, ?DateTimeImmutable}
	 */
	private function pollExpirySpec(array $input): array
	{
		$now = $this->support->now();
		$expiresIn = $input['expires_in'] ?? null;
		if ($expiresIn !== null) {
			if (!is_int($expiresIn) && !(is_string($expiresIn) && preg_match('/^\d+$/', trim($expiresIn)) === 1)) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'poll expires_in must be an integer number of seconds.',
				);
			}

			$seconds = (int) $expiresIn;
			if ($seconds < Poll::MIN_EXPIRY_SECONDS || $seconds > Poll::MAX_EXPIRY_SECONDS) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'poll expires_in must be between ' . Poll::MIN_EXPIRY_SECONDS
						. ' and ' . Poll::MAX_EXPIRY_SECONDS . ' seconds.',
				);
			}

			return [$seconds, null];
		}

		$expiresAt = $input['expires_at'] ?? null;
		if (is_string($expiresAt) && trim($expiresAt) !== '') {
			try {
				$parsed = Time::toSecondPrecision(new DateTimeImmutable(trim($expiresAt)));
			} catch (\Exception) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'poll expires_at must be a valid date and time.',
				);
			}

			$seconds = $parsed->getTimestamp() - $now->getTimestamp();
			if ($seconds < Poll::MIN_EXPIRY_SECONDS || $seconds > Poll::MAX_EXPIRY_SECONDS) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'poll expiry must be between ' . Poll::MIN_EXPIRY_SECONDS
						. ' and ' . Poll::MAX_EXPIRY_SECONDS . ' seconds from now.',
				);
			}

			return [null, $parsed];
		}

		throw new MastodonRequestException(
			422,
			'validation_failed',
			'poll expires_in or expires_at is required.',
		);
	}

	private function pollBoolean(mixed $value, string $field): bool
	{
		if (is_bool($value)) {
			return $value;
		}

		if (is_int($value) && ($value === 0 || $value === 1)) {
			return $value === 1;
		}

		if (is_string($value)) {
			$normalized = strtolower(trim($value));
			if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
				return true;
			}

			if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
				return false;
			}
		}

		throw new MastodonRequestException(422, 'validation_failed', 'poll ' . $field . ' must be a boolean.');
	}

}
