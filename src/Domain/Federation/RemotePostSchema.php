<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\SchemaUpgrade;

/**
 * The canonical schema of the remote-post store.
 *
 * `activity_id` is the unique idempotence key. `object_id` is not unique:
 * different actors can boost the same object, and a post and an Announce can
 * legitimately refer to the same Note.
 */
final class RemotePostSchema
{
	public const TABLE = 'social_remote_post';

	public const ATTACHMENT_TABLE = 'social_remote_post_attachment';

	public const TAG_TABLE = 'social_remote_post_tag';

	/**
	 * Columns an existing installation has to add.
	 *
	 * `updated_at` records the last applied `Update`; a null value is a post
	 * that has only ever been seen in its created form. `media_urls` records
	 * the attachment URLs the newest applied revision advertises, so a queued
	 * media import can tell which candidates that revision still carries.
	 *
	 * @return list<string>
	 */
	public static function upgradeStatements(): array
	{
		return [
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN updated_at VARCHAR(20) NULL',
			"ALTER TABLE " . self::TABLE . " ADD COLUMN object_type VARCHAR(16) NOT NULL DEFAULT 'note'",
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN object_metadata TEXT NULL',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN quoted_object_id VARCHAR(512) NULL',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN in_reply_to_id VARCHAR(512) NULL',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN audience VARCHAR(16) NULL',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN media_urls TEXT NULL',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN reply_policy TEXT NULL',
			'ALTER TABLE ' . self::TABLE . ' ADD COLUMN hashtags TEXT NULL',
		];
	}

	/**
	 * Adds the per-link alt text column to an installation created before
	 * remote attachments carried their own description. Idempotent through
	 * the catalogue helper, so a host may call it from the same migration
	 * step on every deploy.
	 */
	public static function upgradeAttachmentAltText(Connection $connection): void
	{
		SchemaUpgrade::addColumnIfMissing(
			$connection,
			self::ATTACHMENT_TABLE,
			'alt_text',
			'VARCHAR(1000) NULL',
		);
	}

	/**
	 * Adds the quote index to an installation created before quote
	 * collections. Idempotent through the catalogue helper, so a host may
	 * call it from the same migration step on every deploy.
	 */
	public static function upgradeQuoteIndex(Connection $connection): void
	{
		SchemaUpgrade::createIndexIfMissing(
			$connection,
			self::TABLE,
			self::TABLE . '_quote',
			'quoted_object_id, published_at',
		);
	}

	/**
	 * Adds the publication-time index the bounded trend scan orders by.
	 *
	 * Idempotent through the catalogue helpers, so a host may call it from the
	 * same migration step on every deploy.
	 */
	public static function upgradeTrendIndex(Connection $connection): void
	{
		SchemaUpgrade::createIndexIfMissing(
			$connection,
			self::TABLE,
			self::TABLE . '_published',
			'published_at',
		);
	}

	/**
	 * Adds the hashtag column and tag index an installation needs before
	 * federated tag timelines can read stored remote posts. Idempotent
	 * through the catalogue helpers, so a host may call it from the same
	 * migration step on every deploy.
	 */
	public static function upgradeHashtags(Connection $connection): void
	{
		SchemaUpgrade::addColumnIfMissing(
			$connection,
			self::TABLE,
			'hashtags',
			'TEXT NULL',
		);
		SchemaUpgrade::createTableIfMissing(
			$connection,
			self::TAG_TABLE,
			'CREATE TABLE ' . self::TAG_TABLE . ' ('
			. ' activity_id VARCHAR(512) NOT NULL,'
			. ' hashtag VARCHAR(100) NOT NULL,'
			. ' position INTEGER NOT NULL,'
			. ' PRIMARY KEY (activity_id, hashtag)'
			. ')',
		);
		SchemaUpgrade::createIndexIfMissing(
			$connection,
			self::TAG_TABLE,
			self::TAG_TABLE . '_hashtag',
			'hashtag, activity_id',
		);
	}

	/**
	 * @return list<string>
	 */
	public static function statements(): array
	{
		return [
			'CREATE TABLE ' . self::TABLE . ' ('
			. ' activity_id VARCHAR(512) NOT NULL PRIMARY KEY,'
			. ' object_id VARCHAR(512) NOT NULL,'
			. ' object_author_id VARCHAR(255) NULL,'
			. ' actor_id VARCHAR(255) NOT NULL,'
			. ' kind VARCHAR(16) NOT NULL,'
			. " object_type VARCHAR(16) NOT NULL DEFAULT 'note',"
			. ' object_metadata TEXT NULL,'
			. ' quoted_object_id VARCHAR(512) NULL,'
			. ' in_reply_to_id VARCHAR(512) NULL,'
			. ' audience VARCHAR(16) NULL,'
			. ' content TEXT NOT NULL,'
			. ' content_warning VARCHAR(255) NULL,'
			. ' published_at VARCHAR(20) NOT NULL,'
			. ' updated_at VARCHAR(20) NULL,'
			. ' deleted_at VARCHAR(20) NULL,'
			. ' media_urls TEXT NULL,'
			. ' reply_policy TEXT NULL,'
			. ' hashtags TEXT NULL'
			. ')',
			'CREATE INDEX ' . self::TABLE . '_timeline ON ' . self::TABLE
			. ' (actor_id, published_at)',
			'CREATE INDEX ' . self::TABLE . '_object ON ' . self::TABLE
			. ' (object_id, kind)',
			'CREATE INDEX ' . self::TABLE . '_quote ON ' . self::TABLE
			. ' (quoted_object_id, published_at)',
			'CREATE INDEX ' . self::TABLE . '_published ON ' . self::TABLE
			. ' (published_at)',
			'CREATE TABLE ' . self::ATTACHMENT_TABLE . ' ('
			. ' activity_id VARCHAR(512) NOT NULL,'
			. ' attachment_id VARCHAR(64) NOT NULL,'
			. ' position INTEGER NOT NULL,'
			. ' alt_text VARCHAR(1000) NULL,'
			. ' PRIMARY KEY (activity_id, attachment_id)'
			. ')',
			'CREATE INDEX ' . self::ATTACHMENT_TABLE . '_activity ON ' . self::ATTACHMENT_TABLE
			. ' (activity_id, position)',
			'CREATE TABLE ' . self::TAG_TABLE . ' ('
			. ' activity_id VARCHAR(512) NOT NULL,'
			. ' hashtag VARCHAR(100) NOT NULL,'
			. ' position INTEGER NOT NULL,'
			. ' PRIMARY KEY (activity_id, hashtag)'
			. ')',
			'CREATE INDEX ' . self::TAG_TABLE . '_hashtag ON ' . self::TAG_TABLE
			. ' (hashtag, activity_id)',
		];
	}

	public static function create(Connection $connection): void
	{
		foreach (self::statements() as $statement) {
			$connection->execute($statement);
		}
	}
}
