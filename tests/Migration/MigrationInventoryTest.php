<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Migration;

use AlohaSocial\Core\Migration\MigrationInventory;
use PHPUnit\Framework\TestCase;

use function array_count_values;
use function array_keys;
use function array_map;
use function json_decode;

use const JSON_THROW_ON_ERROR;

final class MigrationInventoryTest extends TestCase
{
	public function testEveryDomainAppearsExactlyOnce(): void
	{
		$features = array_map(
			static fn (array $entry): string => $entry['feature'],
			MigrationInventory::entries(),
		);

		self::assertSame(MigrationInventory::DOMAINS, $features);
		self::assertSame([], array_keys(array_filter(
			array_count_values($features),
			static fn (int $count): bool => $count !== 1,
		)));
	}

	public function testNoFeatureIsSilentlyDropped(): void
	{
		foreach (MigrationInventory::entries() as $entry) {
			self::assertContains($entry['retention'], ['preserve', 'convert'], $entry['feature']);
			self::assertNotSame('drop', $entry['retention'], $entry['feature']);
		}
	}

	public function testEveryOpenGapNamesItsIssue(): void
	{
		foreach (MigrationInventory::entries() as $entry) {
			if ($entry['status'] === MigrationInventory::STATUS_GAP
				|| $entry['status'] === MigrationInventory::STATUS_PARTIAL) {
				self::assertIsString($entry['gap_issue'], $entry['feature']);
				self::assertMatchesRegularExpression('/^#\d+$/', $entry['gap_issue'], $entry['feature']);
				continue;
			}

			self::assertNull($entry['gap_issue'], $entry['feature']);
		}
	}

	public function testEveryFeatureNamesItsOwnerAndValidationLevel(): void
	{
		$levels = ['v1', 'v2', 'v3', 'v4', 'v5', 'v6', 'v7', 'v8', 'v9', 'v10', 'v11', 'v12', 'v13', 'v14', 'v15', 'v16', 'v17', 'v18', 'v19', 'v20', 'v21', 'v22', 'v23', 'v24', 'v25', 'inventory-only'];

		foreach (MigrationInventory::entries() as $entry) {
			self::assertContains($entry['owner'], [MigrationInventory::OWNER_CORE, MigrationInventory::OWNER_HOST]);
			self::assertContains($entry['status'], [
				MigrationInventory::STATUS_SUPPORTED,
				MigrationInventory::STATUS_PARTIAL,
				MigrationInventory::STATUS_GAP,
				MigrationInventory::STATUS_HOST_ONLY,
			]);
			self::assertContains($entry['validation'], $levels);
			self::assertNotSame('', $entry['destination']);
			self::assertNotSame('', $entry['rollback']);
			self::assertSame($entry['owner'] === MigrationInventory::OWNER_CORE, $entry['url_identity']);
		}
	}

	public function testTheExportValidatedFeaturesAreMarkedWithTheirVersion(): void
	{
		$byFeature = [];
		foreach (MigrationInventory::entries() as $entry) {
			$byFeature[$entry['feature']] = $entry;
		}

		foreach (['accounts', 'posts', 'followers', 'following', 'activity_log'] as $feature) {
			self::assertSame('v1', $byFeature[$feature]['validation'], $feature);
		}

		foreach (['post_revisions', 'emoji_reactions', 'quotes'] as $feature) {
			self::assertSame('v2', $byFeature[$feature]['validation'], $feature);
		}

		foreach (['boosts', 'bookmarks'] as $feature) {
			self::assertSame('v3', $byFeature[$feature]['validation'], $feature);
		}

		foreach (['post_pins'] as $feature) {
			self::assertSame('v4', $byFeature[$feature]['validation'], $feature);
		}

		foreach (['blocks', 'mutes'] as $feature) {
			self::assertSame('v5', $byFeature[$feature]['validation'], $feature);
		}

		foreach (['account_lists', 'followed_hashtags'] as $feature) {
			self::assertSame('v6', $byFeature[$feature]['validation'], $feature);
		}

		self::assertSame('v7', $byFeature['notifications']['validation'], 'notifications');
		self::assertSame('v8', $byFeature['scheduled_posts']['validation'], 'scheduled_posts');
		self::assertSame('v9', $byFeature['stories']['validation'], 'stories');
		self::assertSame('v10', $byFeature['media_collections']['validation'], 'media_collections');
		self::assertSame('v11', $byFeature['keyword_filters']['validation'], 'keyword_filters');
		self::assertSame('v12', $byFeature['account_moves']['validation'], 'account_moves');
		self::assertSame('v13', $byFeature['moderation']['validation'], 'moderation');
		self::assertSame('v14', $byFeature['profile_metadata']['validation'], 'profile_metadata');
		self::assertSame('v15', $byFeature['media_processing']['validation'], 'media_processing');
		self::assertSame('v16', $byFeature['recommendations']['validation'], 'recommendations');
		self::assertSame('v17', $byFeature['atproto_publications']['validation'], 'atproto_publications');
		self::assertSame('v18', $byFeature['atproto_inbound']['validation'], 'atproto_inbound');
		self::assertSame('v20', $byFeature['atproto_pds']['validation'], 'atproto_pds');
		self::assertSame('v21', $byFeature['queue']['validation'], 'queue');
		self::assertSame('v22', $byFeature['favourites']['validation'], 'favourites');
		self::assertSame('v23', $byFeature['attachments']['validation'], 'attachments');
		self::assertSame('v24', $byFeature['remote_posts']['validation'], 'remote_posts');
		self::assertSame('v25', $byFeature['polls']['validation'], 'polls');

		self::assertSame('supported', $byFeature['quotes']['status']);
		self::assertNull($byFeature['quotes']['gap_issue']);
		self::assertSame('supported', $byFeature['emoji_reactions']['status']);
		self::assertNull($byFeature['emoji_reactions']['gap_issue']);
		self::assertSame('supported', $byFeature['favourites']['status']);
		self::assertNull($byFeature['favourites']['gap_issue']);
	}

	public function testGapsOnlyListFeaturesWithoutACompleteDestination(): void
	{
		$gaps = MigrationInventory::gaps();

		self::assertNotSame([], $gaps);
		foreach ($gaps as $gap) {
			self::assertContains($gap['status'], [
				MigrationInventory::STATUS_GAP,
				MigrationInventory::STATUS_PARTIAL,
			]);
			self::assertNotNull($gap['gap_issue']);
		}
	}

	public function testTheInventorySerializesAsAStableDocument(): void
	{
		$document = json_decode(MigrationInventory::toJson(), true, 512, JSON_THROW_ON_ERROR);

		self::assertSame(MigrationInventory::FORMAT, $document['format']);
		self::assertSame(MigrationInventory::VERSION, $document['version']);
		self::assertCount(count(MigrationInventory::DOMAINS), $document['entries']);
		self::assertSame('preserve', $document['entries'][0]['retention']);
		self::assertFalse($document['entries'][0]['url_identity']);
		self::assertTrue($document['entries'][2]['url_identity']);
	}
}
