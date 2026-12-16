<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Emoji\CustomEmoji;
use AlohaSocial\Core\Domain\Emoji\InMemoryEmojiCatalog;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteEmojiRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiTag;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Image\GdImageProcessor;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Service\EmojiService;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

final class EmojiServiceTest extends TestCase
{
	private const BASE = 'https://social.example';

	private InMemoryEmojiCatalog $catalog;

	private InMemoryRemoteEmojiRepository $remoteTags;

	private InMemoryAttachmentRepository $attachments;

	private MediaService $media;

	protected function setUp(): void
	{
		$this->catalog = new InMemoryEmojiCatalog();
		$this->remoteTags = new InMemoryRemoteEmojiRepository();
		$this->attachments = new InMemoryAttachmentRepository();

		$config = new ArrayConfig(['social' => ['instance.url' => self::BASE]]);
		$this->media = new MediaService(
			attachments: $this->attachments,
			posts: new InMemoryPostRepository(),
			blobs: new InMemoryBlobStore(),
			images: new GdImageProcessor(),
			config: $config,
			clock: new FrozenClock(Time::parse('2026-11-29T12:00:00Z')),
			ids: new RandomIdGenerator(),
		);
	}

	private function service(?MediaService $media = null): EmojiService
	{
		return new EmojiService(
			new ArrayConfig(['social' => ['instance.url' => self::BASE]]),
			$this->catalog,
			$media ?? $this->media,
		);
	}

	public function testPickerEntriesExcludeHiddenEmojiButCatalogKeepsThem(): void
	{
		$this->catalog->put(new CustomEmoji('wave', 'gestures', true, 'att-1'));
		$this->catalog->put(new CustomEmoji('secret', null, false, 'att-2'));

		$picker = $this->service()->pickerEntries();
		$catalog = $this->service()->catalogEntries();

		self::assertSame(['wave'], array_column($picker, 'shortcode'));
		// The catalog sorts by shortcode; picker order is the host's concern.
		self::assertSame(['secret', 'wave'], array_column($catalog, 'shortcode'));

		$hidden = null;
		foreach ($catalog as $entry) {
			if ($entry['shortcode'] === 'secret') {
				$hidden = $entry;
			}
		}
		self::assertNotNull($hidden);
		self::assertFalse($hidden['visible_in_picker']);
	}

	public function testForContentRendersHiddenEmojiButNotRemoteOnes(): void
	{
		$this->catalog->put(new CustomEmoji('wave', null, true, 'att-1'));
		$this->catalog->put(new CustomEmoji('secret', null, false, 'att-2'));

		$entries = $this->service()->forContent(
			':wave: hi :secret: and :wave@remote.example: plus :unknown:',
		);

		// Picker visibility is not render visibility: `secret` resolves, the
		// remote-namespaced token belongs to another origin, `unknown` is text.
		self::assertSame(['wave', 'secret'], array_column($entries, 'shortcode'));
		self::assertSame(self::BASE . '/api/v1/emoji/wave', $entries[0]['url']);
		self::assertSame(self::BASE . '/api/v1/emoji/wave', $entries[0]['static_url']);
		self::assertTrue($entries[1]['visible_in_picker'] === false);
	}

	public function testForContentsMatchesForContentPerPost(): void
	{
		$this->catalog->put(new CustomEmoji('wave', null, true, 'att-1'));
		$this->catalog->put(new CustomEmoji('secret', null, false, 'att-2'));
		$service = $this->service();
		$contents = [
			':wave: hi :secret: and :wave@remote.example: plus :unknown:',
			'no emoji here',
			':wave: again :wave:',
		];

		$batched = $service->forContents($contents);

		self::assertSame(
			array_map(static fn (string $content): array => $service->forContent($content), $contents),
			$batched,
			'the batched projection must be identical to per-post forContent()',
		);
		self::assertSame([], $service->forContents([]));
	}

	public function testActivityTagsOnlyAdvertiseVerifiedCatalogEmoji(): void
	{
		$this->catalog->put(new CustomEmoji('wave', null, true, 'att-1'));

		$tags = $this->service()->activityTags('hi :wave: :unknown: :wave@remote.example:');

		self::assertSame([
			[
				'type' => 'Emoji',
				'name' => ':wave:',
				'icon' => ['type' => 'Image', 'url' => self::BASE . '/api/v1/emoji/wave'],
			],
		], $tags);
	}

	public function testRemoteTagsResolveOnlyWithALocalIcon(): void
	{
		$this->attachments->insert($this->attachment('att-a'));
		$this->attachments->insert($this->attachment('att-b'));

		// Two origins advertise the same bare shortcode — the collision the
		// per-activity store exists to isolate.
		$this->remoteTags->replaceForActivity('act-a', [
			new RemoteEmojiTag(':wave:', 'one.example', 'https://one.example/wave.png', 'att-a'),
			new RemoteEmojiTag(':noicon:', 'one.example', 'https://one.example/noicon.png'),
		]);
		$this->remoteTags->replaceForActivity('act-b', [
			new RemoteEmojiTag(':wave:', 'two.example', 'https://two.example/wave.png', 'att-b'),
		]);

		$service = $this->service();
		$tagsA = $this->remoteTags->forActivity('act-a');
		$tagsB = $this->remoteTags->forActivity('act-b');

		$entriesA = $service->forRemoteTags($tagsA, ':wave: and :noicon:');
		$entriesB = $service->forRemoteTags($tagsB, ':wave:');

		// Activity A's :wave: resolves to origin one's icon; the tag without an
		// imported attachment is omitted rather than hotlinked.
		self::assertCount(1, $entriesA);
		self::assertSame('wave', $entriesA[0]['shortcode']);
		self::assertSame(self::BASE . '/api/v1/media/att-a', $entriesA[0]['url']);
		self::assertTrue($entriesA[0]['visible_in_picker']);

		// Activity B's identical shortcode resolves to origin two's icon.
		self::assertSame(self::BASE . '/api/v1/media/att-b', $entriesB[0]['url']);
	}

	public function testRemoteTagsNeverMatchTheLocalCatalog(): void
	{
		$this->catalog->put(new CustomEmoji('wave', null, true, 'att-local'));
		$this->attachments->insert($this->attachment('att-remote'));
		$this->remoteTags->replaceForActivity('act-1', [
			new RemoteEmojiTag(':wave@one.example:', 'one.example', 'https://one.example/w.png', 'att-remote'),
		]);

		$entries = $this->service()->forRemoteTags(
			$this->remoteTags->forActivity('act-1'),
			':wave@one.example: and :wave:',
		);

		// Only the namespaced token matches the tag; the bare `:wave:` in the
		// same text does not claim the remote icon.
		self::assertCount(1, $entries);
		self::assertSame('wave@one.example', $entries[0]['shortcode']);
	}

	public function testForRemoteTagsWithoutMediaYieldsNothing(): void
	{
		$this->remoteTags->replaceForActivity('act-1', [
			new RemoteEmojiTag(':wave:', 'one.example', 'https://one.example/w.png', 'att-1'),
		]);

		$service = new EmojiService(
			new ArrayConfig(['social' => ['instance.url' => self::BASE]]),
			$this->catalog,
			null,
		);

		self::assertSame([], $service->forRemoteTags($this->remoteTags->forActivity('act-1'), ':wave:'));
	}

	private function attachment(string $id): Attachment
	{
		return new Attachment(
			id: $id,
			ownerId: 'author-1',
			storageKey: 'media/' . $id . '/original.png',
			thumbnailKey: 'media/' . $id . '/thumbnail.png',
			mimeType: 'image/png',
			width: 1,
			height: 1,
			byteSize: 8,
			altText: null,
			createdAt: Time::parse('2026-11-29T10:00:00Z'),
		);
	}
}
