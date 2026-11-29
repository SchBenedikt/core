<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\EmojiService;

/**
 * `GET /api/v1/custom_emojis`
 *
 * The instance emoji catalog for pickers: only entries the host marked
 * visible. Entries hidden from the picker still render wherever their
 * shortcode is written — see {@see EmojiService::pickerEntries()}.
 */
final class CustomEmojisHandler implements Handler
{
	public function __construct(
		private readonly ?EmojiService $emojis,
	) {
	}

	public function handle(Request $request): Response
	{
		return Response::json(['emojis' => $this->emojis?->pickerEntries() ?? []]);
	}
}
