<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * Saved AT Protocol feed subscriptions: one row per local user, linked AT
 * identity and generator AT URI.
 *
 * The display columns are the snapshot taken at subscribe time; the feed
 * URI and CID are the stable reference back to the AppView record.
 */
final class AtprotoFeedSubscriptionSchema
{
	public const TABLE = 'social_atproto_feed_subscription';

	/** @return list<string> */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' user_id VARCHAR(255) NOT NULL,'
			. ' account_did VARCHAR(512) NOT NULL,'
			. ' feed_uri VARCHAR(1024) NOT NULL,'
			. ' cid VARCHAR(256) NOT NULL,'
			. ' name VARCHAR(2000) NULL,'
			. ' description VARCHAR(2000) NULL,'
			. ' avatar VARCHAR(2000) NULL,'
			. ' creator_handle VARCHAR(253) NULL,'
			. ' creator_did VARCHAR(512) NULL,'
			. ' pinned SMALLINT NOT NULL DEFAULT 0,'
			. ' created_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (user_id, account_did, feed_uri)'
			. ')',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
