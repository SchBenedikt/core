<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\ActivityPub;

/**
 * The paged ActivityStreams collection shape used by the actor surface.
 *
 * The root document advertises `first`; a page is an `OrderedCollectionPage`
 * with `partOf`, `next` and `prev`. Page numbers are 1-based and a page URL
 * carries its own limit so a peer can follow the advertised links instead of
 * guessing query parameters.
 *
 * This class only builds documents; it never reads a repository. The caller
 * decides which page of items belongs in the document.
 */
final class OrderedCollection
{
	public const DEFAULT_LIMIT = 20;

	public const MAX_LIMIT = 40;

	/**
	 * A bound on page numbers keeps offset arithmetic and query input finite.
	 * A collection larger than this is beyond the current storage contract.
	 */
	public const MAX_PAGE = 1_000_000;

	/**
	 * @return array<string, mixed>
	 */
	public static function root(string $id, int $totalItems, int $limit = self::DEFAULT_LIMIT): array
	{
		$totalItems = max(0, $totalItems);
		$limit = self::clampLimit($limit);

		return [
			'@context' => ActivityFactory::CONTEXT,
			'id' => $id,
			'type' => 'OrderedCollection',
			'totalItems' => $totalItems,
			'first' => self::pageUrl($id, 1, $limit),
		];
	}

	/**
	 * @param list<mixed> $items
	 *
	 * @return array<string, mixed>
	 */
	public static function page(
		string $id,
		int $page,
		int $limit,
		int $totalItems,
		array $items,
	): array {
		$page = self::clampPage($page);
		$limit = self::clampLimit($limit);
		$totalItems = max(0, $totalItems);

		$document = [
			'@context' => ActivityFactory::CONTEXT,
			'id' => self::pageUrl($id, $page, $limit),
			'type' => 'OrderedCollectionPage',
			'partOf' => $id,
			'totalItems' => $totalItems,
			'orderedItems' => array_values($items),
		];

		$next = self::nextPage($page, $limit, $totalItems);
		if ($next !== null) {
			$document['next'] = self::pageUrl($id, $next, $limit);
		}

		if ($page > 1) {
			$document['prev'] = self::pageUrl($id, $page - 1, $limit);
		}

		return $document;
	}

	/**
	 * The root of a cursor-paged collection.
	 *
	 * Unlike {@see root()} this shape claims no `totalItems`: the per-post
	 * engagement collections list only what this instance observed, so an
	 * exact total is not knowable without scanning every source. `first`
	 * always carries the limit so the page URL cannot be mistaken for the
	 * root itself.
	 *
	 * @return array<string, mixed>
	 */
	public static function cursorRoot(string $id, int $limit = self::DEFAULT_LIMIT, ?string $summary = null): array
	{
		$document = [
			'@context' => ActivityFactory::CONTEXT,
			'id' => $id,
			'type' => 'OrderedCollection',
			'first' => self::cursorUrl($id, null, null, $limit),
		];

		if ($summary !== null) {
			$document['summary'] = $summary;
		}

		return $document;
	}

	/**
	 * One page of a cursor-paged collection.
	 *
	 * There is no `prev`: the continuation cursor only walks forward, so a
	 * page cannot honestly name the one before it. `$pageId` is the
	 * canonical URL of this page — the same cursor parameters the request
	 * carried, normalized — and `$next` is null on the last page.
	 *
	 * @param list<mixed> $items
	 *
	 * @return array<string, mixed>
	 */
	public static function cursorPage(
		string $id,
		string $pageId,
		?string $next,
		array $items,
		?string $summary = null,
	): array {
		$document = [
			'@context' => ActivityFactory::CONTEXT,
			'id' => $pageId,
			'type' => 'OrderedCollectionPage',
			'partOf' => $id,
			'orderedItems' => array_values($items),
		];

		if ($next !== null) {
			$document['next'] = $next;
		}

		if ($summary !== null) {
			$document['summary'] = $summary;
		}

		return $document;
	}

	/**
	 * The canonical URL of one cursor page.
	 *
	 * The first page carries only the limit; a continuation carries the
	 * `before`/`before_id` pair the REST engagement collections use, so a
	 * peer can follow `next` without translating cursor dialects.
	 */
	public static function cursorUrl(
		string $id,
		?string $before,
		?string $beforeId,
		int $limit = self::DEFAULT_LIMIT,
	): string {
		$limit = self::clampLimit($limit);
		$query = '';

		if ($before !== null && trim($before) !== '') {
			$query .= 'before=' . rawurlencode(trim($before));
			if ($beforeId !== null && trim($beforeId) !== '') {
				$query .= '&before_id=' . rawurlencode(trim($beforeId));
			}
			$query .= '&';
		}

		return $id . '?' . $query . 'limit=' . $limit;
	}

	public static function pageUrl(string $id, int $page, int $limit = self::DEFAULT_LIMIT): string
	{
		$page = self::clampPage($page);
		$limit = self::clampLimit($limit);

		$query = '?page=' . $page;
		if ($limit !== self::DEFAULT_LIMIT) {
			$query .= '&limit=' . $limit;
		}

		return $id . $query;
	}

	public static function offset(int $page, int $limit = self::DEFAULT_LIMIT): int
	{
		return (self::clampPage($page) - 1) * self::clampLimit($limit);
	}

	public static function clampLimit(int $limit): int
	{
		return max(1, min(self::MAX_LIMIT, $limit));
	}

	public static function clampPage(int $page): int
	{
		return max(1, min(self::MAX_PAGE, $page));
	}

	private static function nextPage(int $page, int $limit, int $totalItems): ?int
	{
		$offset = self::offset($page, $limit);

		return $offset + $limit < $totalItems ? $page + 1 : null;
	}
}
