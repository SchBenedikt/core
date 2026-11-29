<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use AlohaSocial\Core\Platform\Db\Connection;

/**
 * Per-viewer AT Protocol labeler trust: one subscription row per local user,
 * linked identity and labeler DID, and one preference row per label value
 * (`*` is the wildcard fallback).
 */
final class AtprotoLabelerSchema
{
	public const SUBSCRIPTION_TABLE = 'social_atproto_labeler_subscription';

	public const PREFERENCE_TABLE = 'social_atproto_label_preference';

	/** @return list<string> */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::SUBSCRIPTION_TABLE . ' ('
			. ' user_id VARCHAR(255) NOT NULL,'
			. ' account_did VARCHAR(512) NOT NULL,'
			. ' labeler_did VARCHAR(512) NOT NULL,'
			. ' created_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (user_id, account_did, labeler_did)'
			. ')',
			'CREATE TABLE ' . self::PREFERENCE_TABLE . ' ('
			. ' user_id VARCHAR(255) NOT NULL,'
			. ' account_did VARCHAR(512) NOT NULL,'
			. ' label_value VARCHAR(64) NOT NULL,'
			. ' action VARCHAR(8) NOT NULL,'
			. ' updated_at VARCHAR(20) NOT NULL,'
			. ' PRIMARY KEY (user_id, account_did, label_value)'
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
