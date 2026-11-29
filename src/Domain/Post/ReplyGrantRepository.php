<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Post;

/**
 * Storage of reply-request grants.
 *
 * The id is derived from the target post and the reply object, so a repeated
 * ReplyRequest finds the existing row instead of issuing a second grant.
 */
interface ReplyGrantRepository
{
	/**
	 * @throws \AlohaSocial\Core\Platform\Db\DatabaseException when the id is taken
	 */
	public function insert(ReplyGrant $grant): void;

	public function find(string $id): ?ReplyGrant;
}
