<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\UnknownActorException;
use AlohaSocial\Core\Domain\Moderation\DomainHides;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\FeedPreferenceRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\Federation\RemotePollException;
use AlohaSocial\Core\Service\Federation\RemotePollService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\ReactionException;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Service\UserPreferenceService;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

/**
 * Shared plumbing for the Mastodon compatibility facade: the enablement
 * gate, local-account guard, clock, pagination clamps and cursors,
 * post-visibility checks and remote-status presentation.
 *
 * Extracted verbatim from MastodonService (5655 lines) so the endpoint
 * clusters share one implementation instead of reaching into the facade.
 * Not a public API surface: MastodonService delegates its own public
 * helpers (isEnabled, requireEnabled, clamp, clampAccountList, baseUrl)
 * here, and the clusters call the rest through $this->support.
 */

final class MastodonSupport
{
	public function __construct(
		private readonly Config $config,
		private readonly PostRepository $posts,
		private readonly PostService $postService,
		private readonly MastodonPresenter $presenter,
		private readonly ?LocalActorDirectory $localActors,
		private readonly ?Clock $clock,
		private readonly ?ReactionService $reactions,
		private readonly ?RemotePollService $remotePolls,
		private readonly ?HiddenDomainRepository $hiddenDomains,
		private readonly ?RemoteActorFetcher $remoteActors,
		private readonly ?AiContentService $aiContent,
		private readonly ?UserPreferenceService $userPreferences,
		private readonly ?FeedPreferenceRepository $feedPreferences,
	) {
	}

	public function isEnabled(): bool
	{
		return MastodonApiConfig::enabled($this->config);
	}

	public function requireEnabled(): void
	{
		if (!$this->isEnabled()) {
			throw new MastodonRequestException(
				404,
				'mastodon_api_disabled',
				'The Mastodon-compatible API is disabled on this instance.',
			);
		}
	}

	public function requireLocalAccount(string $accountId): void
	{
		if ($this->localActors !== null && !$this->localActors->has($accountId)) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}
	}

	public function now(): DateTimeImmutable
	{
		return Time::toSecondPrecision(($this->clock ?? new SystemClock())->now());
	}

	public function clamp(int $limit): int
	{
		return max(1, min(MastodonService::MAX_LIMIT, $limit));
	}

	public function clampAccountList(int $limit): int
	{
		return max(1, min(MastodonService::MAX_ACCOUNT_LIST_LIMIT, $limit));
	}

	public function baseUrl(): string
	{
		return $this->presenter->baseUrl();
	}

	/**
	 * @return array{0: ?\DateTimeImmutable, 1: ?string, 2: ?\DateTimeImmutable, 3: ?string}
	 */
	public function cursor(?string $maxId, ?string $sinceId): array
	{
		if ($maxId !== null && $maxId !== '' && $sinceId !== null && $sinceId !== '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$beforeId = null;
		if ($maxId !== null && $maxId !== '') {
			$post = $this->cursorPost($maxId);
			$before = $post->publishedAt;
			$beforeId = $post->id;
		}

		$after = null;
		$afterId = null;
		if ($sinceId !== null && $sinceId !== '') {
			$post = $this->cursorPost($sinceId);
			$after = $post->publishedAt;
			$afterId = $post->id;
		}

		return [$before, $beforeId, $after, $afterId];
	}

	public function cursorPost(string $id): Post
	{
		$post = $this->posts->find($id);
		if ($post === null || $post->isDeleted() || !$post->visibility->mayListPublicly()) {
			throw new MastodonRequestException(404, 'not_found', 'Status cursor not found.');
		}

		return $post;
	}

	public function visiblePost(string $postId, ?string $viewerId): Post
	{
		try {
			return $this->postService->getVisible($postId, $viewerId);
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		}
	}

	/**
	 * The single-status counterpart of the list filter: a viewer who asked
	 * AI-tagged content hidden gets the same 404 a missing status answers,
	 * so the read cannot confirm the post exists. Without the preference
	 * service or tagger wired the status stays visible and labelled.
	 */
	public function requireAiVisible(Post|RemotePost $post, ?string $viewerId): void
	{
		if ($viewerId === null
			|| $this->userPreferences === null
			|| $this->aiContent === null
			|| $this->userPreferences->preference($viewerId)->hideAi !== true
		) {
			return;
		}

		if ($this->aiContent->isAiGenerated($post->content)) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		}
	}

	public function remotePost(string $userId, string $objectId): RemotePost
	{
		try {
			return $this->requireReactionService()->remotePostFor($userId, $objectId);
		} catch (ReactionException $exception) {
			throw $this->mapRemoteReactionException($exception);
		}
	}

	public function mapRemoteReactionException(ReactionException $exception): MastodonRequestException
	{
		return match ($exception->reason) {
			'remote_post_not_found', 'remote_post_not_followed' => new MastodonRequestException(404, 'not_found', 'Status not found.'),
			'blocked_actor' => new MastodonRequestException(403, 'blocked_actor', $exception->getMessage()),
			default => new MastodonRequestException(422, $exception->reason, $exception->getMessage()),
		};
	}

	public function requireReactionService(): ReactionService
	{
		if ($this->reactions === null) {
			throw new MastodonRequestException(503, 'reactions_not_configured', 'Remote reactions are not configured.');
		}

		return $this->reactions;
	}

	/**
	 * The remote status projection plus the poll a Question object carries.
	 *
	 * The presenter stays storage-free; the poll lookup lives here because
	 * `RemotePollService::present` already resolves viewer votes and pending
	 * local counts. A poll the viewer may not read stays null rather than
	 * failing the whole status.
	 *
	 * @return array<string, mixed>
	 */
	public function remoteStatus(RemotePost $post, bool $favourited, bool $reblogged, ?string $viewerId): array
	{
		return $this->withRemotePoll(
			$this->presenter->remoteStatus($post, $favourited, $reblogged, $viewerId),
			$post,
			$viewerId,
		);
	}

	/**
	 * Attaches the Question poll a remote status carries, when one is stored
	 * and readable for the viewer. Shared by the single-status path and the
	 * batched home-timeline projection.
	 *
	 * @param array<string, mixed> $status
	 *
	 * @return array<string, mixed>
	 */
	public function withRemotePoll(array $status, RemotePost $post, ?string $viewerId): array
	{
		if ($post->objectType === RemoteObjectType::Question && $this->remotePolls !== null) {
			try {
				$status['poll'] = $this->remoteMastodonPoll(
					$this->remotePolls->present($post->objectId, $viewerId),
				);
			} catch (RemotePollException) {
				// The status itself was already authorized; an unreadable poll
				// projection stays null instead of leaking or failing the read.
			}
		}

		return $status;
	}

	/**
	 * @param array<string, mixed> $poll
	 *
	 * @return array<string, mixed>
	 */
	public function remoteMastodonPoll(array $poll): array
	{
		return [
			'id' => $poll['object_id'],
			'expires_at' => $poll['ends_at'],
			'expired' => $poll['closed'],
			'multiple' => $poll['multiple'],
			'votes_count' => $poll['votes_count'],
			'voters_count' => $poll['voters_count'],
			'voted' => $poll['voted'],
			'own_votes' => $poll['own_votes'],
			'options' => $poll['options'],
			'emojis' => [],
		];
	}

	public function isRemoteObjectTarget(string $targetId): bool
	{
		$parts = parse_url($targetId);

		return is_array($parts)
			&& in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
			&& isset($parts['host']);
	}

	public function isRemoteActorId(string $targetId): bool
	{
		$parts = parse_url($targetId);

		return is_array($parts)
			&& isset($parts['scheme'], $parts['host'])
			&& in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
			&& (string) $parts['host'] !== '';
	}

	public function isRemoteActorTarget(string $targetId): bool
	{
		if ($this->localActors?->has($targetId) === true) {
			return false;
		}

		$parts = parse_url($targetId);
		return is_array($parts)
			&& in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
			&& isset($parts['host']);
	}

	/**
	 * Pages a stable account-id list with the Mongo-style id cursors Mastodon
	 * clients take from the Link header. The cursor must be part of this exact
	 * collection: a stale id from another account or page is a 404, not an
	 * accidental offset.
	 *
	 * @param list<string> $accountIds newest first
	 *
	 * @return list<array<string, mixed>>
	 */
	public function accountPage(
		array $accountIds,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$max = $maxId !== null && $maxId !== '' ? $maxId : null;
		$since = $sinceId !== null && $sinceId !== ''
			? $sinceId
			: ($minId !== null && $minId !== '' ? $minId : null);

		if ($max !== null && $since !== null) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$cursor = $max ?? $since;
		if ($cursor !== null) {
			$index = array_search($cursor, $accountIds, true);
			if ($index === false) {
				throw new MastodonRequestException(404, 'not_found', 'Account cursor not found.');
			}

			$accountIds = $max !== null
				? array_slice($accountIds, $index + 1)
				: array_slice($accountIds, 0, $index);
		}

		$page = array_slice($accountIds, 0, $this->clampAccountList($limit));
		$accounts = $this->presenter->actorAccountsFor($page);

		return array_map(
			fn (string $accountId): array => $accounts[$accountId] ?? $this->presenter->actorAccount($accountId),
			$page,
		);
	}

	/**
	 * One cursor page of an already-projected engagement list
	 * (`reblogged_by`/`favourited_by`). The cursor is the account id, in
	 * the same newest-first order the list presents; `since_id` and
	 * `min_id` are the same forward cursor. Unknown cursors fail closed
	 * with 404 instead of silently restarting the list.
	 *
	 * @param list<array<string, mixed>> $accounts
	 *
	 * @return list<array<string, mixed>>
	 */
	public function engagementPage(
		array $accounts,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
	): array {
		$max = $maxId !== null && $maxId !== '' ? $maxId : null;
		$since = $sinceId !== null && $sinceId !== ''
			? $sinceId
			: ($minId !== null && $minId !== '' ? $minId : null);

		if ($max !== null && $since !== null) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$cursor = $max ?? $since;
		if ($cursor !== null) {
			$index = null;
			foreach ($accounts as $position => $account) {
				if ((string) $account['id'] === $cursor) {
					$index = $position;
					break;
				}
			}
			if ($index === null) {
				throw new MastodonRequestException(404, 'not_found', 'Account cursor not found.');
			}

			$accounts = $max !== null
				? array_slice($accounts, $index + 1)
				: array_slice($accounts, 0, $index);
		}

		return array_slice($accounts, 0, $this->clamp($limit));
	}

	/**
	 * Drops posts whose author — or a remote parent author — sits on a domain
	 * the signed-in reader personally hid. Anonymous reads skip the lookup;
	 * the hide is a display rule, never an authorization change.
	 *
	 * @param list<Post> $posts
	 *
	 * @return list<Post>
	 */
	public function withoutHiddenDomains(array $posts, ?string $userId): array
	{
		if ($userId === null || $this->hiddenDomains === null) {
			return $posts;
		}

		$hidden = $this->hiddenDomains->domainsFor($userId);
		if ($hidden === []) {
			return $posts;
		}

		return array_values(array_filter(
			$posts,
			static fn (Post $post): bool => !DomainHides::actorIsHidden($hidden, $post->authorId)
				&& ($post->remoteParentAuthorId === null
					|| !DomainHides::actorIsHidden($hidden, $post->remoteParentAuthorId)),
		));
	}

	public function fetchRemoteActor(string $actorId): RemoteActor
	{
		if ($this->remoteActors === null) {
			throw new MastodonRequestException(503, 'remote_accounts_not_configured', 'Remote account resolution is not configured.');
		}

		try {
			$actor = $this->remoteActors->fetch($actorId);
		} catch (UnknownActorException) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		if ($actor->actorId !== $actorId) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		return $actor;
	}

	/**
	 * The reader's stored feed display preference, or null when none was ever
	 * saved. These are display choices only — visibility, blocks and content
	 * warnings are applied downstream exactly as without them.
	 */
	public function feedPreference(?string $userId): ?FeedPreference
	{
		if ($userId === null || $userId === '' || $this->feedPreferences === null) {
			return null;
		}

		return $this->feedPreferences->preference($userId);
	}

}
