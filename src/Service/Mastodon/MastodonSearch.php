<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\LocalActorSearch;
use AlohaSocial\Core\Domain\Federation\RemotePostImporter;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Moderation\DomainHides;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostSearchRepository;
use AlohaSocial\Core\Domain\Search\RemoteActorSearch;
use AlohaSocial\Core\Domain\Search\RemoteHandle;
use AlohaSocial\Core\Domain\Search\RemoteSearchException;
use AlohaSocial\Core\Domain\Search\TrendRepository;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\MuteService;

/**
 * Search endpoint of the Mastodon compatibility API: accounts, statuses
 * and hashtags with blocked/muted author filtering and bounded remote
 * status URL resolution through the importer port. Extracted verbatim
 * from MastodonService; status reads resolve through MastodonStatuses
 * and shared plumbing through MastodonSupport.
 */

final class MastodonSearch
{
	private const SEARCH_TYPES = ['accounts', 'statuses', 'hashtags'];

	public function __construct(
		private readonly MastodonSupport $support,
		private readonly MastodonStatuses $statusesEndpoint,
		private readonly MastodonPresenter $presenter,
		private readonly ?PostSearchRepository $searchPosts,
		private readonly ?LocalActorSearch $searchActors,
		private readonly ?TrendRepository $trends,
		private readonly ?RemoteActorSearch $remoteAccountSearch,
		private readonly ?BlockRepository $blocks,
		private readonly ?InboundBlockRepository $inboundBlocks,
		private readonly ?FollowingRepository $followingRepository,
		private readonly ?LocalRelationshipService $relationships,
		private readonly ?HiddenDomainRepository $hiddenDomains,
		private readonly ?RemotePostRepository $remotePosts,
		private readonly ?RemotePostImporter $remotePostImporter,
		private readonly ?MuteService $mutes,
	) {
	}

	/**
	 * Mastodon v2 search shape.
	 *
	 * Status and account matches come from the host's local search ports;
	 * `account_id` narrows the status collection to one author, `following`
	 * narrows both collections to followed local accounts, and `resolve` on a
	 * first page may fetch one exact remote account handle or import one
	 * remote status URL through the bounded host ports. The neutral
	 * {@see SearchService} reads a different index for the core `/search`
	 * route; this method deliberately stays on the Mastodon ports so a host
	 * without a search index keeps working.
	 *
	 * @return array{accounts: list<array<string, mixed>>, statuses: list<array<string, mixed>>, hashtags: list<array{name: string, url: string, history: array{}}>}
	 */
	public function search(
		string $userId,
		string $query,
		?string $type,
		int $limit,
		int $offset,
		bool $following,
		bool $resolve = false,
		?string $accountId = null,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		$query = trim($query);
		if ($query === '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'The search query is required.',
			);
		}

		$type = $type === null ? null : strtolower(trim($type));
		if ($type === '') {
			$type = null;
		}
		if ($type !== null && !in_array($type, self::SEARCH_TYPES, true)) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'Invalid search type.',
			);
		}

		$limit = $this->support->clamp($limit);
		$offset = max(0, min(MastodonService::MAX_SEARCH_OFFSET, $offset));
		$accountId = $accountId === null ? null : trim($accountId);
		if ($accountId === '') {
			$accountId = null;
		}

		$hidden = $this->searchHiddenAuthors($userId);
		$hiddenDomains = $this->hiddenDomains?->domainsFor($userId) ?? [];

		$remoteHandle = $resolve && $offset === 0 && ($type === null || $type === 'accounts')
			? RemoteHandle::tryFrom($query)
			: null;
		$resolvedRemoteAccount = null;
		if ($remoteHandle !== null) {
			if ($this->remoteAccountSearch === null) {
				throw new MastodonRequestException(
					503,
					'search_not_configured',
					'Remote account search is not configured.',
				);
			}

			try {
				$profile = $this->remoteAccountSearch->lookup($remoteHandle);
			} catch (RemoteSearchException) {
				throw new MastodonRequestException(
					503,
					'remote_search_failed',
					'Remote account lookup failed.',
				);
			}

			if ($profile !== null
				&& (!$following || $this->followingRepository?->find($userId, $profile->actorId)?->state === FollowState::Accepted)
				&& $this->blocks?->findByActor($userId, $profile->actorId) === null
				&& $this->inboundBlocks?->isBlocked($userId, $profile->actorId) !== true
				&& !DomainHides::actorIsHidden($hiddenDomains, $profile->actorId)
			) {
				$resolvedRemoteAccount = $this->presenter->remoteAccount($profile);
			}
		}

		$resolvedStatus = null;
		if ($resolve && $offset === 0 && ($type === null || $type === 'statuses')) {
			$resolvedStatus = $this->resolveStatusUrl($query, $userId);
			// account_id scopes every returned status, resolved ones included,
			// and a personally hidden domain never surfaces through resolve.
			if ($resolvedStatus !== null) {
				$resolvedAuthor = (string) ($resolvedStatus['account']['id'] ?? '');
				if (($accountId !== null && $resolvedAuthor !== $accountId)
					|| DomainHides::actorIsHidden($hiddenDomains, $resolvedAuthor)
				) {
					$resolvedStatus = null;
				}
			}
		}

		$allowedAuthors = null;
		if ($following) {
			if ($this->relationships === null) {
				throw new MastodonRequestException(
					503,
					'search_not_configured',
					'Local following search is not configured.',
				);
			}

			$allowedAuthors = $this->relationships->localFollowingUserIds($userId);
		}

		$accounts = [];
		$statuses = [];
		$hashtags = [];

		if (($type === null || $type === 'hashtags') && $this->trends !== null) {
			$since = $this->support->now()->modify('-7 days');
			foreach ($this->trends->top($since, $limit, $query) as $trend) {
				$hashtags[] = [
					'name' => $trend->hashtag,
					'url' => $this->support->baseUrl() . '/tags/' . rawurlencode($trend->hashtag),
					'history' => [],
				];
			}
		}

		if ($type === null || $type === 'accounts') {
			if ($this->searchActors === null && $resolvedRemoteAccount === null) {
				throw new MastodonRequestException(
					503,
					'search_not_configured',
					'Local account search is not configured.',
				);
			}

			$foundIds = $this->searchActors === null
				? []
				: array_values(array_filter(
					$this->searchActors->search($query, $limit, $offset, $allowedAuthors),
					static fn (string $id): bool => !isset($hidden['blocked'][$id]),
				));
			$projected = $this->presenter->accountsForUsers($foundIds);
			$localAccounts = array_map(
				fn (string $accountId): array => $projected[$accountId] ?? $this->presenter->account($accountId),
				$foundIds,
			);
			$accounts = $resolvedRemoteAccount !== null && $offset === 0
				? array_slice([$resolvedRemoteAccount, ...$localAccounts], 0, $limit)
				: array_slice($localAccounts, 0, $limit);
		}

		if ($type === null || $type === 'statuses') {
			if ($this->searchPosts === null) {
				throw new MastodonRequestException(
					503,
					'search_not_configured',
					'Local status search is not configured.',
				);
			}

			// account_id narrows the status collection to one author; combined
			// with following=true the author must also be followed.
			$statusAuthors = $allowedAuthors;
			if ($accountId !== null) {
				$statusAuthors = $allowedAuthors === null
					? [$accountId]
					: (in_array($accountId, $allowedAuthors, true) ? [$accountId] : []);
			}

			$posts = $statusAuthors === []
				? []
				: $this->searchPosts->search($query, $limit, $offset, $statusAuthors);
			$posts = array_values(array_filter(
				$posts,
				static fn (Post $post): bool => !isset($hidden['blocked'][$post->authorId])
					&& !isset($hidden['muted'][$post->authorId]),
			));
			$statuses = $this->presenter->statuses(
				$this->support->withoutHiddenDomains($posts, $userId),
				$userId,
			);
		}

		if ($resolvedStatus !== null) {
			$statuses = array_slice([$resolvedStatus, ...$statuses], 0, $limit);
		}

		return [
			'accounts' => $accounts,
			'statuses' => $statuses,
			'hashtags' => $hashtags,
		];
	}

	/**
	 * Mastodon `resolve` on a status URL: the query names an object, so the
	 * answer is that object under the same visibility rule as a direct
	 * status read — never a search hit and never a private object.
	 *
	 * Two URL shapes resolve: a remote object IRI/activity id verbatim, and
	 * this instance's own post/status URLs, whose last path segment is the
	 * local id (or a percent-encoded remote object id on the compat route).
	 * Anything that does not resolve is simply absent from the results.
	 *
	 * @return array<string, mixed>|null
	 */
	private function resolveStatusUrl(string $query, string $userId): ?array
	{
		if (!str_contains($query, '://')) {
			return null;
		}

		$candidates = [$query];
		$path = parse_url($query, PHP_URL_PATH);
		if (is_string($path)
			&& preg_match('#/(?:api/v1/posts|api/mastodon/v1/statuses)/([^/]+)/?$#', $path, $matches) === 1
		) {
			$candidates[] = rawurldecode($matches[1]);
		}

		foreach ($candidates as $candidate) {
			$this->importRemoteStatusCandidate($candidate);
			try {
				return $this->statusesEndpoint->status($candidate, $userId);
			} catch (MastodonRequestException) {
				// Try the next candidate; an unresolvable URL is no result.
			}
		}

		return null;
	}

	/**
	 * Best-effort bounded import of a remote status URL before the read rule
	 * decides. The port is the host's fetch boundary: it may answer from its
	 * cache or fetch once from the origin, and it alone decides which objects
	 * are safe to store. A cached object skips the port entirely, and a local
	 * instance URL is never offered to it. Any failure keeps the object
	 * unknown, so the read below answers exactly as before.
	 */
	private function importRemoteStatusCandidate(string $candidate): void
	{
		if ($this->remotePostImporter === null
			|| !$this->support->isRemoteObjectTarget($candidate)
			|| $this->remotePosts?->findPostByObjectId($candidate) !== null
			|| $this->isLocalInstanceUrl($candidate)
		) {
			return;
		}

		try {
			$this->remotePostImporter->ensure($candidate);
		} catch (\Throwable) {
			// A failed import is an unknown object, not an error page.
		}
	}

	private function isLocalInstanceUrl(string $url): bool
	{
		$host = parse_url($url, PHP_URL_HOST);
		$base = parse_url($this->support->baseUrl(), PHP_URL_HOST);

		return is_string($host)
			&& is_string($base)
			&& strtolower($host) === strtolower($base);
	}

	/**
	 * @return array{blocked: array<string, true>, muted: array<string, true>}
	 */
	private function searchHiddenAuthors(string $userId): array
	{
		return [
			'blocked' => array_fill_keys($this->relationships?->blockedAccountIds($userId) ?? [], true),
			'muted' => array_fill_keys($this->mutes?->actorIds($userId) ?? [], true),
		];
	}

}
