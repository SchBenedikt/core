<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Moderation\DomainHides;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Domain\Post\Hashtags;
use AlohaSocial\Core\Domain\Post\Links;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Service\Search\SearchService;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function array_key_first;
use function array_slice;
use function count;
use function explode;
use function in_array;
use function is_string;
use function max;
use function mb_stripos;
use function mb_strtolower;
use function mb_strlen;
use function min;
use function parse_url;
use function preg_match;
use function strcmp;
use function strtolower;
use function trim;
use function usort;

/**
 * Federated trending over the posts this instance already stores.
 *
 * The read unions the local public corpus with stored remote public posts —
 * never a network fan-out — inside one bounded window. Each side contributes
 * at most {@see self::SCAN_LIMIT_PER_SOURCE} of its newest rows, so a request
 * is a fixed amount of indexed work regardless of corpus size. Deleted,
 * restricted, non-public, sensitive (content-warned) and viewer-blocked
 * content is filtered before aggregation, which is also why results reflect
 * deletions immediately: there is no trend cache in the core.
 *
 * Ranking is deliberately simple and inspectable: an item scores the number
 * of distinct actors behind it, with each author domain contributing at most
 * {@see self::ACTORS_PER_DOMAIN_CAP} actors, so one busy instance cannot
 * dominate a tag or link. Raw `uses`, `accounts` and `domains` counts are
 * reported next to the score; nothing is estimated. Hosts that want decay,
 * personalization or caching compose this read behind their own job — the
 * issue leaves ranking weights and cache refresh host-side.
 */
final class FederatedTrendingService
{
	public const DEFAULT_LIMIT = 20;

	public const MAX_LIMIT = 50;

	public const MAX_OFFSET = 100000;

	public const MAX_QUERY_LENGTH = 100;

	/** Newest rows each source may contribute to one aggregation. */
	public const SCAN_LIMIT_PER_SOURCE = 500;

	/** Below this many eligible posts a trend list is reported as a small sample. */
	public const MIN_SAMPLE_POSTS = 10;

	/** Distinct actors one author domain may add to an item's score. */
	public const ACTORS_PER_DOMAIN_CAP = 3;

	/** Account-trend entries one author domain may occupy in a ranking. */
	public const MAX_ACCOUNT_ENTRIES_PER_DOMAIN = 5;

	public const KINDS = ['hashtags', 'links', 'accounts'];

	public function __construct(
		private readonly PostRepository $posts,
		private readonly RemotePostRepository $remotePosts,
		private readonly Clock $clock,
		private readonly ?ModerationPolicy $moderation = null,
		private readonly ?HiddenDomainRepository $hiddenDomains = null,
		private readonly ?LocalRelationshipService $relationships = null,
		private readonly ?MuteService $mutes = null,
		private readonly ?BlockRepository $blocks = null,
	) {
	}

	/**
	 * One page of federated trends.
	 *
	 * `kind` is `hashtags`, `links` or `accounts`; `q` is an optional
	 * case-insensitive substring of the trend key; `lang` keeps only posts
	 * whose language primary subtag matches (posts without a verified
	 * language never match a language filter).
	 *
	 * @return array{
	 *   kind: string,
	 *   window_seconds: int,
	 *   generated_at: string,
	 *   scope: array<string, mixed>,
	 *   sample: array{posts: int, sufficient: bool},
	 *   trends: list<array<string, mixed>>
	 * }
	 *
	 * @throws InvalidArgumentException for an unknown kind or malformed filter
	 */
	public function trends(
		?string $viewerId,
		string $kind,
		int $limit,
		int $offset,
		int $windowSeconds,
		?string $language = null,
		?string $query = null,
	): array {
		$kind = strtolower(trim($kind));
		if (!in_array($kind, self::KINDS, true)) {
			throw new InvalidArgumentException('The trend kind must be hashtags, links or accounts.');
		}

		$limit = max(1, min(self::MAX_LIMIT, $limit));
		$offset = max(0, min(self::MAX_OFFSET, $offset));
		$windowSeconds = max(60, min(SearchService::MAX_TREND_WINDOW_SECONDS, $windowSeconds));
		$language = $language === null ? null : $this->normalizeLanguage($language);
		$query = $query === null ? null : mb_strtolower(trim($query));
		if ($query === '') {
			$query = null;
		}
		if ($query !== null && mb_strlen($query) > self::MAX_QUERY_LENGTH) {
			throw new InvalidArgumentException('The trend query is too long.');
		}

		$since = Time::toSecondPrecision($this->clock->now()->modify('-' . $windowSeconds . ' seconds'));

		$local = $this->posts->publicPostsSince($since, self::SCAN_LIMIT_PER_SOURCE);
		$remote = $this->remotePosts->publicPostsSince($since, self::SCAN_LIMIT_PER_SOURCE);

		$excluded = $this->excludedActors($viewerId);
		$hidden = $viewerId === null ? [] : ($this->hiddenDomains?->domainsFor($viewerId) ?? []);

		$eligible = [];
		$sensitiveSkipped = 0;
		foreach ($this->candidates($local, $remote) as $candidate) {
			if ($candidate['warning'] !== null) {
				// A content warning marks the post as sensitive; trends must not
				// amplify it, whatever its hashtags happen to be.
				$sensitiveSkipped++;
				continue;
			}

			if (isset($excluded[$candidate['author']])
				|| ($this->moderation !== null && !$this->moderation->allowsActor($candidate['author']))
				|| DomainHides::actorIsHidden($hidden, $candidate['author'])
				|| ($language !== null && !$this->languageMatches($candidate['language'], $language))
			) {
				continue;
			}

			$eligible[] = $candidate;
		}

		$ranked = $this->rank($eligible, $kind, $query);
		$trends = [];
		foreach (array_slice($ranked, $offset, $limit) as $entry) {
			$trends[] = $kind === 'accounts'
				? ['account' => $entry['key'], 'uses' => $entry['uses']]
				: [
					$kind === 'hashtags' ? 'hashtag' : 'url' => $entry['key'],
					'uses' => $entry['uses'],
					'accounts' => $entry['accounts'],
					'domains' => $entry['domains'],
					'score' => $entry['score'],
				];
		}

		return [
			'kind' => $kind,
			'window_seconds' => $windowSeconds,
			'generated_at' => Time::format($this->clock->now()),
			'scope' => [
				'sources' => ['local', 'remote'],
				'local_posts_scanned' => count($local),
				'remote_posts_scanned' => count($remote),
				'scan_limit_per_source' => self::SCAN_LIMIT_PER_SOURCE,
				'truncated' => [
					'local' => count($local) >= self::SCAN_LIMIT_PER_SOURCE,
					'remote' => count($remote) >= self::SCAN_LIMIT_PER_SOURCE,
				],
				'content_warnings_excluded' => $sensitiveSkipped,
				'weighting' => 'distinct actors; each domain contributes at most '
					. self::ACTORS_PER_DOMAIN_CAP . ' actors to the score',
			],
			'sample' => [
				'posts' => count($eligible),
				'sufficient' => count($eligible) >= self::MIN_SAMPLE_POSTS,
			],
			'trends' => $trends,
		];
	}

	/**
	 * Merges both corpora into one deterministic candidate stream: newest
	 * first, post key ascending on a timestamp tie. Remote boosts never reach
	 * here — the repository scan already excludes them — and duplicate remote
	 * deliveries of one object collapse to the newest activity.
	 *
	 * @param list<Post> $local
	 * @param list<RemotePost> $remote
	 *
	 * @return list<array{key: string, author: string, domain: string, language: ?string, content: string, warning: ?string, published: DateTimeImmutable}>
	 */
	private function candidates(array $local, array $remote): array
	{
		$candidates = [];
		foreach ($local as $post) {
			$candidates[] = [
				'key' => 'local:' . $post->id,
				'author' => $post->authorId,
				'domain' => StoredModerationPolicy::domainOf($post->authorId) ?? 'local',
				'language' => $post->language,
				'content' => $post->content,
				'warning' => $post->contentWarning,
				'published' => $post->publishedAt,
			];
		}

		$seenObjects = [];
		foreach ($remote as $post) {
			if (isset($seenObjects[$post->objectId])) {
				continue;
			}
			$seenObjects[$post->objectId] = true;

			$author = $post->objectAuthorId ?? $post->actorId;
			$candidates[] = [
				'key' => 'remote:' . $post->objectId,
				'author' => $author,
				'domain' => StoredModerationPolicy::domainOf($author) ?? 'local',
				'language' => $post->metadata?->language,
				'content' => $post->content,
				'warning' => $post->contentWarning,
				'published' => $post->publishedAt,
			];
		}

		usort($candidates, static function (array $a, array $b): int {
			$byTime = $b['published'] <=> $a['published'];

			return $byTime !== 0 ? $byTime : strcmp($a['key'], $b['key']);
		});

		return $candidates;
	}

	/**
	 * Aggregates eligible candidates into a deterministically ordered ranking.
	 *
	 * @param list<array{key: string, author: string, domain: string, language: ?string, content: string, warning: ?string, published: DateTimeImmutable}> $eligible
	 *
	 * @return list<array{key: string, uses: int, accounts: int, domains: int, score: int, domain: string}>
	 */
	private function rank(array $eligible, string $kind, ?string $query): array
	{
		$items = [];
		foreach ($eligible as $candidate) {
			foreach ($this->features($candidate, $kind) as $key) {
				$item = $items[$key] ??= ['uses' => [], 'actors' => [], 'actorDomains' => []];
				$item['uses'][$candidate['key']] = true;
				$item['actors'][$candidate['author']] = true;
				// First-seen order inside a domain is the candidate order, which
				// is deterministic, so the domain cap always keeps the same actors.
				$item['actorDomains'][$candidate['domain']][$candidate['author']] = true;
				$items[$key] = $item;
			}
		}

		$entries = [];
		foreach ($items as $key => $item) {
			if ($query !== null && mb_stripos($key, $query) === false) {
				continue;
			}

			$score = 0;
			foreach ($item['actorDomains'] as $domainActors) {
				$score += min(count($domainActors), self::ACTORS_PER_DOMAIN_CAP);
			}
			if ($kind === 'accounts') {
				// One actor per account item; the meaningful weight is how many
				// distinct posts it published, already counted in `uses`.
				$score = count($item['uses']);
			}

			$entries[] = [
				'key' => $key,
				'uses' => count($item['uses']),
				'accounts' => count($item['actors']),
				'domains' => count($item['actorDomains']),
				'score' => $score,
				'domain' => $kind === 'accounts' ? (string) array_key_first($item['actorDomains']) : '',
			];
		}

		usort($entries, static function (array $a, array $b): int {
			return ($b['score'] <=> $a['score'])
				?: ($b['uses'] <=> $a['uses'])
				?: ($b['accounts'] <=> $a['accounts'])
				?: ($b['domains'] <=> $a['domains'])
				?: strcmp($a['key'], $b['key']);
		});

		if ($kind !== 'accounts') {
			return $entries;
		}

		// Account trends list authors, so the anti-spam rule moves to the
		// ranking: one domain may not fill the board with its own accounts.
		$perDomain = [];
		$kept = [];
		foreach ($entries as $entry) {
			$domain = $entry['domain'];
			if (($perDomain[$domain] ?? 0) >= self::MAX_ACCOUNT_ENTRIES_PER_DOMAIN) {
				continue;
			}
			$perDomain[$domain] = ($perDomain[$domain] ?? 0) + 1;
			$kept[] = $entry;
		}

		return $kept;
	}

	/**
	 * The trend keys one candidate contributes to the requested kind.
	 *
	 * @param array{key: string, author: string, domain: string, language: ?string, content: string, warning: ?string, published: DateTimeImmutable} $candidate
	 *
	 * @return list<string>
	 */
	private function features(array $candidate, string $kind): array
	{
		return match ($kind) {
			'hashtags' => Hashtags::extract($candidate['content']),
			'links' => $this->links($candidate['content']),
			default => [$candidate['author']],
		};
	}

	/**
	 * Links the moderation policy does not disallow, matching the read-side
	 * filter {@see \AlohaSocial\Core\Service\Search\SearchService::trendingLinks()} applies.
	 *
	 * @return list<string>
	 */
	private function links(string $content): array
	{
		$links = [];
		foreach (Links::extract($content) as $url) {
			if ($this->moderation !== null) {
				$host = parse_url($url, PHP_URL_HOST);
				if (is_string($host) && !$this->moderation->allowsDomain($host)) {
					continue;
				}
			}

			$links[] = $url;
		}

		return $links;
	}

	/**
	 * Actor ids the viewer must not see surfaced: their blocks (local ids and
	 * remote actor URLs), mutes and, through the moderation policy, instance
	 * restrictions. Anonymous readers have no personal exclusions.
	 *
	 * @return array<string, true>
	 */
	private function excludedActors(?string $viewerId): array
	{
		if ($viewerId === null) {
			return [];
		}

		$excluded = [];
		foreach ($this->relationships?->blockedAccountIds($viewerId) ?? [] as $actorId) {
			$excluded[$actorId] = true;
		}
		foreach ($this->blocks?->actorIds($viewerId) ?? [] as $actorId) {
			$excluded[$actorId] = true;
		}
		foreach ($this->mutes?->actorIds($viewerId) ?? [] as $actorId) {
			$excluded[$actorId] = true;
		}

		return $excluded;
	}

	private function normalizeLanguage(string $language): string
	{
		$language = strtolower(trim($language));
		if (preg_match('/^[a-z]{2,8}(?:-[a-z0-9]{1,8})*$/D', $language) !== 1) {
			throw new InvalidArgumentException('The language must be a valid language tag.');
		}

		return $language;
	}

	/**
	 * Primary-subtag match: `pt` covers `pt` and `pt-BR`, never `en`.
	 */
	private function languageMatches(?string $postLanguage, string $wanted): bool
	{
		if ($postLanguage === null) {
			return false;
		}

		return explode('-', strtolower($postLanguage))[0] === explode('-', $wanted)[0];
	}
}
