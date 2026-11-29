<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Discovery\DiscoverableAccountSource;
use AlohaSocial\Core\Domain\Discovery\DismissedSuggestion;
use AlohaSocial\Core\Domain\Discovery\DismissedSuggestionRepository;
use AlohaSocial\Core\Domain\Federation\UnknownLocalActorException;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Support\Time;

use function count;
use function in_array;
use function is_string;
use function mb_strlen;
use function trim;

/**
 * The local discovery directory and the reader's account suggestions.
 *
 * The host supplies the candidate pool through {@see DiscoverableAccountSource}
 * — the only place that knows which local accounts opted in to discovery —
 * and the core applies the per-reader rules on top: a suggestion is never
 * the reader, an account the reader already follows, blocks or mutes, or a
 * target the reader dismissed. Dismissals persist per reader so a dismissed
 * account stays dismissed across reads and hosts.
 *
 * Both reads are bounded: the directory pages the source directly, and
 * suggestions scan at most {@see self::SOURCE_FETCH_LIMIT} candidates in
 * the host's order, which keeps ranking deterministic without a scoring
 * model or a remote fetch per card.
 */
final class DiscoveryService
{
	public const DEFAULT_LIMIT = 40;

	public const MAX_LIMIT = 80;

	/**
	 * The most candidates one suggestions read inspects. Filtering can only
	 * shrink the pool, so a larger scan would not change the answer.
	 */
	public const SOURCE_FETCH_LIMIT = 200;

	public function __construct(
		private readonly DiscoverableAccountSource $accounts,
		private readonly DismissedSuggestionRepository $dismissals,
		private readonly ?LocalRelationshipService $relationships,
		private readonly LocalAccountService $profiles,
		private readonly Clock $clock,
	) {
	}

	/**
	 * One page of the public directory, in the host's order.
	 *
	 * Without a local actor directory there is no way to confirm the
	 * accounts exist, so the answer fails closed to an empty page rather
	 * than publishing ids the host cannot back.
	 *
	 * @return array{accounts: list<array<string, mixed>>, total: int}
	 */
	public function directory(int $limit, int $offset): array
	{
		$limit = self::limit($limit);
		$offset = max(0, $offset);

		if ($this->relationships === null) {
			return ['accounts' => [], 'total' => 0];
		}

		$accounts = [];
		foreach ($this->accounts->page($limit, $offset) as $entry) {
			$account = $this->profile($entry->userId, null);
			if ($account !== null) {
				$accounts[] = $account;
			}
		}

		return ['accounts' => $accounts, 'total' => $this->accounts->count()];
	}

	/**
	 * The reader's suggestions: the host's discoverable pool minus the
	 * reader's own exclusions, in the host's order.
	 *
	 * @return list<array{account: array<string, mixed>, reason: ?string}>
	 */
	public function suggestions(string $viewerId, int $limit): array
	{
		$limit = self::limit($limit);

		if ($this->relationships === null || !$this->relationships->hasLocalActor($viewerId)) {
			return [];
		}

		$entries = $this->accounts->page(self::SOURCE_FETCH_LIMIT, 0);
		if ($entries === []) {
			return [];
		}

		$targets = [];
		foreach ($entries as $entry) {
			if (!in_array($entry->userId, $targets, true)) {
				$targets[] = $entry->userId;
			}
		}

		$dismissed = [];
		foreach ($this->dismissals->dismissedAmong($viewerId, $targets) as $targetId) {
			$dismissed[$targetId] = true;
		}

		$suggestions = [];
		foreach ($entries as $entry) {
			if (count($suggestions) >= $limit) {
				break;
			}

			$userId = $entry->userId;
			if ($userId === $viewerId
				|| isset($dismissed[$userId])
				|| !$this->relationships->hasLocalActor($userId)
				|| $this->excluded($viewerId, $userId)
			) {
				continue;
			}

			$account = $this->profiles->profile($userId, $viewerId);
			$suggestions[] = [
				'account' => $account,
				'reason' => $entry->reason,
			];
		}

		return $suggestions;
	}

	/**
	 * "Stop suggesting this account": permanent for this reader.
	 *
	 * The target is stored as an opaque id and the call is idempotent —
	 * dismissing an account that was never suggested still succeeds, as the
	 * reference API does.
	 *
	 * @throws ValidationException when the id is empty or unbounded
	 */
	public function dismiss(string $userId, mixed $targetId): void
	{
		$targetId = is_string($targetId) ? $targetId : '';
		if ($targetId === ''
			|| trim($targetId) !== $targetId
			|| mb_strlen($targetId) > DismissedSuggestion::MAX_TARGET_LENGTH
		) {
			throw new ValidationException(
				['id' => 'The account id is not valid.'],
				'The account id is not valid.',
			);
		}

		$this->dismissals->save(new DismissedSuggestion(
			$userId,
			$targetId,
			Time::toSecondPrecision($this->clock->now()),
		));
	}

	/**
	 * Whether the reader already has a relationship that keeps the target
	 * out of suggestions: following, blocking or muting.
	 */
	private function excluded(string $viewerId, string $targetId): bool
	{
		try {
			$relationship = $this->relationships?->relationship($viewerId, $targetId);
		} catch (UnknownLocalActorException) {
			// A candidate that vanished between the directory read and this
			// check is excluded rather than failing the whole page.
			return true;
		}

		return $relationship === null
			|| $relationship['following']
			|| $relationship['blocking']
			|| $relationship['muting'];
	}

	/**
	 * The neutral account shape, or null when the id is not a local account
	 * the host directory still knows.
	 *
	 * @return array<string, mixed>|null
	 */
	private function profile(string $userId, ?string $viewerId): ?array
	{
		if (!$this->relationships?->hasLocalActor($userId)) {
			return null;
		}

		return $this->profiles->profile($userId, $viewerId);
	}

	private static function limit(int $limit): int
	{
		return max(1, min(self::MAX_LIMIT, $limit));
	}
}
