<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Platform\Config\Config;

/**
 * How much raw timeline work one page request may do.
 *
 * Reader-side filters can hide most of a batch, so filling a page means
 * scanning past rows the reader never sees. Each knob bounds a different
 * stage of that scan; all of them are host-configurable so an operator can
 * trade freshness for cost without a code change. The defaults reproduce the
 * historical fixed budgets, and every value is clamped so a configuration
 * typo cannot unbound a request.
 */
final readonly class TimelinePageBudget
{
	public const APP = 'social';

	/**
	 * Raw source posts `PostTimelinePage::collect` may scan while filling one
	 * public/tag/link/followed-tag page.
	 */
	public const PAGE_SCAN_LIMIT = 'timeline.page_scan_limit';

	/**
	 * Raw home-timeline rows one `/timelines/home` request may examine while
	 * applying moderation and keyword filters.
	 */
	public const FILTER_SCAN_LIMIT = 'timeline.filter_scan_limit';

	/**
	 * Raw rows one `TimelineService::homePage` call may scan while merging,
	 * deduplicating and applying instance moderation. The home handler passes
	 * the smaller of this and its remaining request budget.
	 */
	public const HOME_SCAN_LIMIT = 'timeline.home_scan_limit';

	public const DEFAULT_PAGE_SCAN_LIMIT = 200;

	public const DEFAULT_FILTER_SCAN_LIMIT = 200;

	public const DEFAULT_HOME_SCAN_LIMIT = 200;

	/** Hard ceiling for every scan budget; a larger configured value clamps here. */
	public const MAX_SCAN_LIMIT = 10_000;

	public function __construct(
		public int $pageScanLimit,
		public int $filterScanLimit,
		public int $homeScanLimit,
	) {
	}

	public static function defaults(): self
	{
		return new self(
			self::DEFAULT_PAGE_SCAN_LIMIT,
			self::DEFAULT_FILTER_SCAN_LIMIT,
			self::DEFAULT_HOME_SCAN_LIMIT,
		);
	}

	public static function fromConfig(Config $config): self
	{
		return new self(
			self::limit($config->getInt(self::APP, self::PAGE_SCAN_LIMIT, self::DEFAULT_PAGE_SCAN_LIMIT)),
			self::limit($config->getInt(self::APP, self::FILTER_SCAN_LIMIT, self::DEFAULT_FILTER_SCAN_LIMIT)),
			self::limit($config->getInt(self::APP, self::HOME_SCAN_LIMIT, self::DEFAULT_HOME_SCAN_LIMIT)),
		);
	}

	private static function limit(int $value): int
	{
		return max(1, min(self::MAX_SCAN_LIMIT, $value));
	}
}
