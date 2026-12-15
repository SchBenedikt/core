<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Filter\FilterAction;
use AlohaSocial\Core\Domain\Filter\FilterContext;
use AlohaSocial\Core\Domain\Filter\FilterMatch;
use AlohaSocial\Core\Domain\Timeline\ConversationGroup;
use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\ConversationGroupingService;
use AlohaSocial\Core\Service\FeedDisplayFilter;
use AlohaSocial\Core\Service\FeedMarkerService;
use AlohaSocial\Core\Service\FeedPreferenceService;
use AlohaSocial\Core\Service\FilterService;
use AlohaSocial\Core\Service\InvalidCursorException;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Service\ReplyAudienceService;
use AlohaSocial\Core\Service\TimelinePageBudget;
use AlohaSocial\Core\Service\TimelineService;
use AlohaSocial\Core\Support\Time;

/**
 * `GET /api/v1/timelines/home?limit=&before=&before_id=&include_filtered=&grouped=`
 *
 * With `grouped=1` the page keeps its chronological anchors but visible
 * replies that resolve to a verified root collapse into a `conversation`
 * payload on the anchor row: canonical parent context (or a neutral
 * placeholder when the parent is missing or restricted), participants and a
 * bounded reply list. Grouping always fetches replies, so it overrides the
 * hide-replies preference; without the flag the response is unchanged.
 * Filters run after the timeline has applied visibility and block rules. A
 * hidden entry is removed from the page; a warned entry stays, carries its
 * `filtered` evidence and has its content redacted until the reader asks for
 * it with `include_filtered`. The handler over-fetches one extra batch so a
 * page filtered down does not come back half empty.
 */
final class HomeTimelineHandler implements Handler
{
	public function __construct(
		private readonly TimelineService $timelines,
		private readonly ?MediaService $media = null,
		private readonly ?FilterService $filters = null,
		private readonly ?FeedPreferenceService $feedPreferences = null,
		private readonly ?FeedMarkerService $feedMarkers = null,
		private readonly ?ConversationGroupingService $grouping = null,
		private readonly ?TimelinePageBudget $pageBudget = null,
		private readonly ?AiContentService $aiContent = null,
		private readonly ?ReplyAudienceService $replyAudience = null,
	) {
	}

	public function handle(Request $request): Response
	{
		$userId = $request->userId;
		if ($userId === null) {
			throw HttpException::unauthorized();
		}

		$limit = $request->queryInt('limit', TimelineService::DEFAULT_LIMIT, 1, TimelineService::MAX_LIMIT);
		$fetch = min(TimelineService::MAX_LIMIT, $limit * 2);
		$stored = $this->feedPreferences?->preference($userId);
		$hideBoostsParam = $request->queryParam('hide_boosts');
		$hideBoosts = $hideBoostsParam === null
			? ($stored->hideBoosts ?? false)
			: in_array(strtolower($hideBoostsParam), ['1', 'true'], true);
		$replyMode = FeedReplyMode::resolve($request, $stored, true);
		$hideReplies = $replyMode === FeedPreference::REPLY_MODE_NONE;
		$followedReplies = FeedReplyMode::followedSet($replyMode, $userId, $this->replyAudience);
		$groupedParam = $request->queryParam('grouped');
		$grouped = $this->grouping !== null
			&& $groupedParam !== null
			&& in_array(strtolower($groupedParam), ['1', 'true', 'yes'], true);
		// Source and language filters resolve like the reply mode: an explicit
		// query parameter wins, then the stored preference, then the
		// show-everything default. They run per entry inside the scan loop, so
		// a dropped row still advances the bounded page scan.
		$sources = FeedDisplayFilters::sources($request, $stored);
		$languages = FeedDisplayFilters::languages($request, $stored);
		$cursorTag = FeedCursorVersion::tag([
			'home',
			$replyMode,
			$hideBoosts ? '1' : '0',
			$grouped ? '1' : '0',
			implode(',', $sources),
			implode(',', $languages),
		]);
		[$before, $beforeId] = FeedCursorVersion::apply(
			$request->queryParam('before'),
			$request->queryParam('before_id'),
			$cursorTag,
		);
		if ($grouped) {
			// Grouping is the reply presentation: replies must be fetched so
			// they can collapse into their conversation instead of vanishing.
			$hideReplies = false;
			$followedReplies = null;
		}
		$kept = [];
		$matches = [];
		// `scanned` counts raw timeline rows examined by this request, across
		// both the service-level moderation scan and the keyword filters, so
		// the whole request stays inside the configured budget.
		$scanned = 0;
		$maxScan = $this->pageBudget?->filterScanLimit ?? TimelinePageBudget::DEFAULT_FILTER_SCAN_LIMIT;
		$homeScan = $this->pageBudget?->homeScanLimit ?? TimelinePageBudget::DEFAULT_HOME_SCAN_LIMIT;
		$fetchBefore = $before;
		$fetchBeforeId = $beforeId;
		$scanBefore = null;
		$scanBeforeId = null;
		$nextBefore = null;
		$nextBeforeId = null;
		$exhausted = false;
		$hasMore = false;

		try {
			// A hidden run must not make a populated feed look empty. Bound one
			// request's work; the returned cursor lets the client continue through
			// long runs of hidden entries without repeating already scanned rows.
			// The scan cursor is the raw position after the oldest row examined,
			// so rows dropped by moderation are not rescanned; the response
			// cursor only ever moves past entries this reader could see.
			while ($scanned < $maxScan && count($kept) <= $limit) {
				$page = $this->timelines->homePage(
					$userId,
					$fetch,
					$fetchBefore,
					$fetchBeforeId,
					hideReplies: $hideReplies,
					hideBoosts: $hideBoosts,
					scanLimit: min($homeScan, $maxScan - $scanned),
				);
				if ($page->scanned === 0) {
					$exhausted = true;
					break;
				}
				$scanned += $page->scanned;
				$exhausted = $page->exhausted;
				if ($page->cursor !== null) {
					$scanBefore = Time::format($page->cursor->publishedAt);
					$scanBeforeId = $page->cursor->id;
					$fetchBefore = $scanBefore;
					$fetchBeforeId = $scanBeforeId;
				}

				// One rules/preference load for the whole scanned page; the
				// per-entry loop below only reads the resulting map.
				$entryMatches = $this->filters?->matchEntries($userId, FilterContext::Home, $page->entries) ?? [];
				foreach ($page->entries as $entry) {
					if ($followedReplies !== null
						&& ReplyAudienceService::isHiddenReply($entry, $followedReplies)
					) {
						continue;
					}

					if (!FeedDisplayFilter::entryAllowed($entry, $sources, $languages)) {
						continue;
					}

					$match = $entryMatches[$entry->id] ?? null;
					if ($match?->action === FilterAction::Hide) {
						continue;
					}

					if ($match !== null) {
						$matches[$entry->id] = $match;
					}

					$kept[] = $entry;
					if (count($kept) > $limit) {
						break;
					}
				}

				if (count($kept) > $limit || $exhausted) {
					break;
				}
			}

			$hasMore = count($kept) > $limit || !$exhausted;
			if (count($kept) > $limit) {
				$next = $kept[$limit - 1];
				$nextBefore = Time::format($next->publishedAt);
				$nextBeforeId = $next->id;
			} elseif ($hasMore) {
				$nextBefore = $scanBefore;
				$nextBeforeId = $scanBeforeId;
			}
			if ($hasMore && $nextBeforeId !== null) {
				// The versioned cursor lets a mid-pagination preference change
				// reset the reader to the first page instead of silently
				// mixing two filter generations.
				$nextBeforeId = FeedCursorVersion::wrap($nextBeforeId, $cursorTag);
			}
		} catch (InvalidCursorException $exception) {
			throw HttpException::badRequest('invalid_cursor', $exception->getMessage());
		}

		$includeFiltered = FilterRequestParser::includeFiltered($request);
		$page = array_slice($kept, 0, $limit);

		if ($grouped) {
			$posts = $this->groupedPosts($page, $userId, $matches, $includeFiltered, $sources, $languages);
		} else {
			$posts = [];
			foreach ($this->presentEntries($page, $userId) as $row) {
				$posts[] = $this->applyEntryFilters($row, $matches, $includeFiltered);
			}
		}

		return Response::json([
			'posts' => $posts,
			'has_more' => $hasMore,
			'next_before' => $hasMore ? $nextBefore : null,
			'next_before_id' => $hasMore ? $nextBeforeId : null,
			'read_boundary' => FeedMarkerBoundary::present($this->feedMarkers, $userId, 'home'),
		]);
	}

	/**
	 * Present one page with conversations collapsed onto their anchors.
	 *
	 * Member replies are presented through the same media path as top-level
	 * rows and carry their own filter evidence; the cursor fields stay on the
	 * raw scanned entries, so grouping never changes pagination.
	 *
	 * @param list<TimelineEntry>                          $page
	 * @param array<string, FilterMatch>                   $matches
	 * @param list<string>                                 $sources
	 * @param list<string>                                 $languages
	 *
	 * @return list<array<string, mixed>>
	 */
	private function groupedPosts(array $page, string $userId, array $matches, bool $includeFiltered, array $sources, array $languages): array
	{
		$grouping = $this->grouping;
		if ($grouping === null) {
			return [];
		}

		$items = $grouping->group($page, $userId);
		$entries = [];
		foreach ($items as $item) {
			$entries[] = $item['entry'];
			$conversation = $item['conversation'];
			if ($conversation instanceof ConversationGroup) {
				foreach ($conversation->members as $member) {
					if (FeedDisplayFilter::entryAllowed($member, $sources, $languages)) {
						$entries[] = $member;
					}
				}
			}
		}

		$rows = $this->presentEntries($entries, $userId);
		$posts = [];
		foreach ($items as $item) {
			$row = $rows[$item['entry']->id] ?? $item['entry']->toArray();
			$row = $this->applyEntryFilters($row, $matches, $includeFiltered);

			$conversation = $item['conversation'];
			if ($conversation instanceof ConversationGroup) {
				$replies = [];
				foreach ($conversation->members as $member) {
					if (!FeedDisplayFilter::entryAllowed($member, $sources, $languages)) {
						continue;
					}
					$memberRow = $rows[$member->id] ?? $member->toArray();
					$replies[] = $this->applyEntryFilters($memberRow, $matches, $includeFiltered);
				}
				$row['conversation'] = $conversation->toArray($replies);
			}

			$posts[] = $row;
		}

		return $posts;
	}

	/**
	 * @param list<TimelineEntry> $entries
	 *
	 * @return array<string, array<string, mixed>> presented rows keyed by entry id
	 */
	private function presentEntries(array $entries, string $userId): array
	{
		$presented = $this->media === null
			? array_map(static fn (TimelineEntry $entry): array => $entry->toArray(), $entries)
			: $this->media->presentTimelineEntries($entries, $userId);

		if ($this->aiContent !== null) {
			$labels = [];
			foreach ($entries as $entry) {
				$labels[$entry->id] = $this->aiContent->isAiGenerated($entry->content);
			}

			foreach ($presented as $index => $row) {
				if (is_array($row) && isset($labels[$row['id']])) {
					$presented[$index]['ai_generated'] = $labels[$row['id']];
				}
			}
		}

		$rows = [];
		foreach ($presented as $row) {
			$rows[$row['id']] = $row;
		}

		return $rows;
	}

	/**
	 * @param array<string, mixed>  $row
	 * @param array<string, FilterMatch> $matches
	 *
	 * @return array<string, mixed>
	 */
	private function applyEntryFilters(array $row, array $matches, bool $includeFiltered): array
	{
		$match = $matches[$row['id']] ?? null;
		if (!$match instanceof FilterMatch || $this->filters === null) {
			return $row;
		}

		$row['filtered'] = [$this->filters->filterBlock($match)];
		if (!$includeFiltered) {
			$row = $this->filters->redact($row);
		}

		return $row;
	}
}
