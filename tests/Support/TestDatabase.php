<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Account\AccountDeletionSchema;
use AlohaSocial\Core\Domain\Account\AccountEndorsementSchema;
use AlohaSocial\Core\Domain\Account\AccountNoteSchema;
use AlohaSocial\Core\Domain\Account\FeaturedTagSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscriptionSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoFollowSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingEventSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationSchema;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationSchema;
use AlohaSocial\Core\Domain\Collection\MediaCollectionSchema;
use AlohaSocial\Core\Domain\Emoji\EmojiSchema;
use AlohaSocial\Core\Domain\Federation\AccountMoveSchema;
use AlohaSocial\Core\Domain\Federation\ActivityLogSchema;
use AlohaSocial\Core\Domain\Federation\BlockSchema;
use AlohaSocial\Core\Domain\Federation\FollowerSchema;
use AlohaSocial\Core\Domain\Federation\FollowingSchema;
use AlohaSocial\Core\Domain\Federation\HiddenDomainSchema;
use AlohaSocial\Core\Domain\Federation\InboundBlockSchema;
use AlohaSocial\Core\Domain\Federation\InteractionDeliverySchema;
use AlohaSocial\Core\Domain\Federation\MuteSchema;
use AlohaSocial\Core\Domain\Federation\PendingRemoteUpdateSchema;
use AlohaSocial\Core\Domain\Federation\PeerCapabilitySchema;
use AlohaSocial\Core\Domain\Federation\PostDeliverySchema;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiSchema;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotalsSchema;
use AlohaSocial\Core\Domain\Federation\RemotePollSchema;
use AlohaSocial\Core\Domain\Federation\RemoteObjectTombstoneSchema;
use AlohaSocial\Core\Domain\Federation\RemotePostSchema;
use AlohaSocial\Core\Domain\Federation\RemoteThreadSchema;
use AlohaSocial\Core\Domain\Filter\FilterSchema;
use AlohaSocial\Core\Domain\Gif\GifSchema;
use AlohaSocial\Core\Domain\Interaction\ReactionSchema;
use AlohaSocial\Core\Domain\LinkCard\LinkCardSchema;
use AlohaSocial\Core\Domain\Media\AttachmentSchema;
use AlohaSocial\Core\Domain\Media\MediaRenditionSchema;
use AlohaSocial\Core\Domain\Moderation\HeldPostSchema;
use AlohaSocial\Core\Domain\Moderation\ModerationActionSchema;
use AlohaSocial\Core\Domain\Moderation\ReportSchema;
use AlohaSocial\Core\Domain\Notification\ConversationMuteSchema;
use AlohaSocial\Core\Domain\Notification\NotificationPolicySchema;
use AlohaSocial\Core\Domain\Notification\NotificationSchema;
use AlohaSocial\Core\Domain\Notification\NotificationSenderSchema;
use AlohaSocial\Core\Domain\Post\BookmarkSchema;
use AlohaSocial\Core\Domain\Post\BoostSchema;
use AlohaSocial\Core\Domain\Post\FavouriteSchema;
use AlohaSocial\Core\Domain\Post\PollSchema;
use AlohaSocial\Core\Domain\Post\PostPinSchema;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Domain\Preference\UserPreferenceSchema;
use AlohaSocial\Core\Domain\Post\QuoteGrantSchema;
use AlohaSocial\Core\Domain\Post\ReplyGrantSchema;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSchema;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostSchema;
use AlohaSocial\Core\Domain\Search\SearchIndexSchema;
use AlohaSocial\Core\Domain\Search\TrendSchema;
use AlohaSocial\Core\Domain\Story\StorySchema;
use AlohaSocial\Core\Domain\Tagging\PhotoTagSchema;
use AlohaSocial\Core\Domain\Team\TeamSchema;
use AlohaSocial\Core\Domain\Timeline\AccountListSchema;
use AlohaSocial\Core\Domain\Timeline\FeedMarkerSchema;
use AlohaSocial\Core\Domain\Timeline\FeedPreferenceSchema;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagSchema;
use AlohaSocial\Core\Jobs\JobSchema;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use PDO;

/**
 * A throwaway SQLite database with every schema the host assembly can touch.
 *
 * Contract tests that drive `Application::forHost()` need the same tables a
 * real host migrates, so the list lives here once instead of being copied
 * into every suite that builds a PDO-backed application.
 */
final class TestDatabase
{
	/**
	 * The environment variable that points the PDO-backed suites at a
	 * non-SQLite driver, e.g. `pgsql:host=127.0.0.1;dbname=core_test;user=…`.
	 */
	public const DSN_ENV = 'ALOHASOCIAL_WRITE_TESTS_DSN';

	/**
	 * A PDO for the driver named by {@see DSN_ENV}, or null when the
	 * variable is unset and the caller should fall back to `sqlite::memory:`.
	 *
	 * The suites build many worlds per run, so a shared PostgreSQL database
	 * cannot host them all at once. Each call therefore gets a private
	 * schema — `search_path` is set on the connection and unqualified table
	 * names land inside it — and the caller drops it with
	 * {@see dropSchema()} when the test finishes.
	 *
	 * @return array{pdo: PDO, schema: ?string}|null
	 */
	public static function dsnPdo(): ?array
	{
		$dsn = getenv(self::DSN_ENV);
		if (!is_string($dsn) || $dsn === '') {
			return null;
		}

		$pdo = new PDO($dsn);
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

		if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
			return ['pdo' => $pdo, 'schema' => null];
		}

		$schema = 'core_test_' . bin2hex(random_bytes(6));
		$pdo->exec('CREATE SCHEMA ' . $schema);
		$pdo->exec('SET search_path TO ' . $schema);

		return ['pdo' => $pdo, 'schema' => $schema];
	}

	public static function dropSchema(PDO $pdo, string $schema): void
	{
		try {
			$pdo->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
		} catch (\Throwable) {
			// Cleanup is best-effort: a dead connection must not mask the
			// test result that already ran.
		}
	}

	public static function create(?PDO $pdo = null): PdoConnection
	{
		$database = new PdoConnection($pdo ?? new PDO('sqlite::memory:'));
		PostSchema::create($database);
		UserPreferenceSchema::create($database);
		PostPinSchema::create($database);
		MediaCollectionSchema::create($database);
		AttachmentSchema::create($database);
		MediaRenditionSchema::create($database);
		PollSchema::create($database);
		BookmarkSchema::create($database);
		BoostSchema::create($database);
		FavouriteSchema::create($database);
		ReactionSchema::create($database);
		ScheduledPostSchema::create($database);
		FilterSchema::create($database);
		RecommendationSchema::create($database);
		StorySchema::create($database);
		TeamSchema::create($database);
		PhotoTagSchema::create($database);
		RemotePollSchema::create($database);
		QuoteGrantSchema::create($database);
		ReplyGrantSchema::create($database);
		NotificationSchema::create($database);
		NotificationPolicySchema::create($database);
		NotificationSenderSchema::create($database);
		ConversationMuteSchema::create($database);
		HiddenDomainSchema::create($database);
		SearchIndexSchema::create($database);
		TrendSchema::create($database);
		FollowerSchema::create($database);
		FollowingSchema::create($database);
		AtprotoFollowSchema::create($database);
		AccountMoveSchema::create($database);
		RemotePostSchema::create($database);
		PendingRemoteUpdateSchema::create($database);
		PeerCapabilitySchema::create($database);
		RemoteEngagementTotalsSchema::create($database);
		RemoteObjectTombstoneSchema::create($database);
		PostDeliverySchema::create($database);
		InteractionDeliverySchema::create($database);
		RemoteThreadSchema::create($database);
		LinkCardSchema::create($database);
		EmojiSchema::create($database);
		GifSchema::create($database);
		RemoteEmojiSchema::create($database);
		BlockSchema::create($database);
		InboundBlockSchema::create($database);
		MuteSchema::create($database);
		AccountListSchema::create($database);
		FollowedHashtagSchema::create($database);
		FeedMarkerSchema::create($database);
		FeedPreferenceSchema::create($database);
		JobSchema::create($database);
		AccountDeletionSchema::create($database);
		FeaturedTagSchema::create($database);
		AccountNoteSchema::create($database);
		AccountEndorsementSchema::create($database);
		ActivityLogSchema::create($database);
		AtprotoPublicationSchema::create($database);
		AtprotoFeedSubscriptionSchema::create($database);
		AtprotoLabelerSchema::create($database);
		AtprotoPendingEventSchema::create($database);
		ReportSchema::create($database);
		ModerationActionSchema::create($database);
		HeldPostSchema::create($database);
		PdsMigrationSchema::create($database);

		return $database;
	}
}
