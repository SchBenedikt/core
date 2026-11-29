<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Timeline\FeedPreference;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Service\ReplyAudienceService;

use function implode;
use function in_array;
use function strtolower;

/**
 * Resolves the reply mode one timeline request runs with.
 *
 * Precedence mirrors the existing `hide_replies` contract: an explicit
 * `reply_mode` query parameter wins, then a legacy `hide_replies` parameter
 * (which can only express `all`/`none`), then the reader's stored preference,
 * then the historical default — replies hidden for a signed-in reader,
 * shown for an anonymous one.
 */
final class FeedReplyMode
{
	public static function resolve(Request $request, ?FeedPreference $stored, bool $authenticated): string
	{
		$modeParam = $request->queryParam('reply_mode');
		if ($modeParam !== null) {
			$mode = strtolower($modeParam);
			if (!in_array($mode, FeedPreference::REPLY_MODES, true)) {
				throw HttpException::validationFailed([
					'reply_mode' => 'Use ' . implode(', ', FeedPreference::REPLY_MODES) . '.',
				]);
			}

			return $mode;
		}

		$hideRepliesParam = $request->queryParam('hide_replies');
		if ($hideRepliesParam !== null) {
			return in_array(strtolower($hideRepliesParam), ['0', 'false', 'no'], true)
				? FeedPreference::REPLY_MODE_ALL
				: FeedPreference::REPLY_MODE_NONE;
		}

		return $stored?->replyMode ?? ($authenticated ? FeedPreference::REPLY_MODE_NONE : FeedPreference::REPLY_MODE_ALL);
	}

	/**
	 * The followed-author set the `followed` mode filters against, or null
	 * when the mode does not apply (or no audience service is wired, in
	 * which case replies degrade to the `all` behaviour — a display choice,
	 * never an authorization one).
	 *
	 * @return array<string, true>|null
	 */
	public static function followedSet(
		string $replyMode,
		?string $userId,
		?ReplyAudienceService $replyAudience,
	): ?array {
		if ($replyMode !== FeedPreference::REPLY_MODE_FOLLOWED || $userId === null || $replyAudience === null) {
			return null;
		}

		return $replyAudience->followedSet($userId);
	}
}
