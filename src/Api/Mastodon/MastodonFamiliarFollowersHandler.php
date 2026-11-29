<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api\Mastodon;

use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\FamiliarFollowersService;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function trim;

/**
 * `GET {mastodon.prefix}/accounts/familiar_followers?id=…`
 *
 * For each requested account, which of the people the viewer follows also
 * follow it. Answers `[{id, accounts}]` with at most ten accounts each and
 * at most {@see FamiliarFollowersService::MAX_TARGETS_PER_CALL} ids per
 * call. Mastodon clients use both `id` and `id[]`.
 */
final class MastodonFamiliarFollowersHandler extends MastodonHandler
{
	public function handle(Request $request): Response
	{
		$raw = $request->query['id'] ?? null;
		if ($raw === null) {
			throw HttpException::validationFailed(['id' => 'id is required.']);
		}

		$values = is_array($raw) ? $raw : [$raw];
		$ids = [];
		foreach ($values as $value) {
			if (!is_string($value) || trim($value) === '') {
				throw HttpException::validationFailed(['id' => 'id must be a non-empty string.']);
			}

			$id = trim($value);
			if (!in_array($id, $ids, true)) {
				$ids[] = $id;
			}
		}

		if ($ids === [] || count($ids) > FamiliarFollowersService::MAX_TARGETS_PER_CALL) {
			throw HttpException::validationFailed([
				'id' => 'Provide between 1 and ' . FamiliarFollowersService::MAX_TARGETS_PER_CALL . ' account ids.',
			]);
		}

		return $this->respond(fn (): array => $this->mastodon->familiarFollowers(
			(string) $request->userId,
			$ids,
		));
	}
}
