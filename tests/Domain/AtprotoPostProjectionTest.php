<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\AtprotoPostProjection;
use AlohaSocial\Core\Domain\Atproto\AtprotoRemoteRecord;
use AlohaSocial\Core\Tests\Support\FixedAtprotoBlobUrlBuilder;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class AtprotoPostProjectionTest extends TestCase
{
	private const DID = 'did:plc:alice';

	private const URI = 'at://' . self::DID . '/app.bsky.feed.post/one';

	public function testAGalleryEmbedProjectsEveryItemInOrder(): void
	{
		$projection = AtprotoPostProjection::fromRecord(
			$this->record([
				'$type' => 'app.bsky.embed.gallery',
				'items' => [
					$this->galleryItem('bafy-one', 'first', 10, 20),
					$this->galleryItem('bafy-two', '', 30, 40),
				],
			]),
			new FixedAtprotoBlobUrlBuilder(),
		);

		self::assertNotNull($projection);
		self::assertCount(2, $projection->images);
		self::assertSame('bafy-one', $projection->images[0]['cid']);
		self::assertSame('first', $projection->images[0]['alt']);
		self::assertSame(10, $projection->images[0]['width']);
		self::assertSame('', $projection->images[1]['alt'], 'An empty alt text is preserved.');
		self::assertSame(30, $projection->images[1]['width']);
		self::assertSame(
			'https://cdn.example/' . rawurlencode(self::DID) . '/bafy-two',
			$projection->images[1]['url'],
		);
	}

	public function testAGalleryItemWithoutAnAspectRatioIsRejected(): void
	{
		$item = $this->galleryItem('bafy-one', 'alt', 10, 20);
		unset($item['aspectRatio']);

		self::assertNull(AtprotoPostProjection::fromRecord(
			$this->record([
				'$type' => 'app.bsky.embed.gallery',
				'items' => [$item],
			]),
		));
	}

	public function testAGalleryAboveTheClientLimitIsRejected(): void
	{
		$items = [];
		for ($index = 0; $index <= AtprotoPostProjection::MAX_GALLERY_ITEMS; $index++) {
			$items[] = $this->galleryItem('bafy-' . $index, 'alt', 1, 1);
		}

		self::assertNull(AtprotoPostProjection::fromRecord(
			$this->record([
				'$type' => 'app.bsky.embed.gallery',
				'items' => $items,
			]),
		));
	}

	public function testRecordWithMediaProjectsItsMediaEmbed(): void
	{
		$projection = AtprotoPostProjection::fromRecord(
			$this->record([
				'$type' => 'app.bsky.embed.recordWithMedia',
				'record' => [
					'$type' => 'app.bsky.embed.record',
					'record' => ['uri' => 'at://did:plc:bob/app.bsky.feed.post/quoted', 'cid' => 'bafkquoted'],
				],
				'media' => [
					'$type' => 'app.bsky.embed.images',
					'images' => [[
						'image' => [
							'$type' => 'blob',
							'ref' => ['$link' => 'bafy-media'],
							'mimeType' => 'image/png',
							'size' => 10,
						],
						'alt' => 'quoted with an image',
					]],
				],
			]),
		);

		self::assertNotNull($projection);
		self::assertCount(1, $projection->images);
		self::assertSame('bafy-media', $projection->images[0]['cid']);
		self::assertSame('quoted with an image', $projection->images[0]['alt']);
	}

	public function testRecordWithMediaProjectsAnExternalCard(): void
	{
		$projection = AtprotoPostProjection::fromRecord(
			$this->record([
				'$type' => 'app.bsky.embed.recordWithMedia',
				'record' => [
					'$type' => 'app.bsky.embed.record',
					'record' => ['uri' => 'at://did:plc:bob/app.bsky.feed.post/quoted', 'cid' => 'bafkquoted'],
				],
				'media' => [
					'$type' => 'app.bsky.embed.external',
					'external' => [
						'uri' => 'https://example.com/story',
						'title' => 'A story',
					],
				],
			]),
		);

		self::assertNotNull($projection);
		self::assertSame('https://example.com/story', $projection->external['uri']);
		self::assertSame('A story', $projection->external['title']);
	}

	public function testRecordWithMediaWithoutAReadableMediaIsRejected(): void
	{
		self::assertNull(AtprotoPostProjection::fromRecord(
			$this->record([
				'$type' => 'app.bsky.embed.recordWithMedia',
				'record' => [
					'$type' => 'app.bsky.embed.record',
					'record' => ['uri' => 'at://did:plc:bob/app.bsky.feed.post/quoted', 'cid' => 'bafkquoted'],
				],
			]),
		));
	}

	/**
	 * @param array<string, mixed> $embed
	 */
	private function record(array $embed): AtprotoRemoteRecord
	{
		return new AtprotoRemoteRecord(
			'relay',
			self::DID,
			'app.bsky.feed.post',
			'one',
			self::URI,
			'bafy-post',
			'3krev',
			1,
			[
				'$type' => 'app.bsky.feed.post',
				'text' => 'a post',
				'createdAt' => '2026-11-15T10:00:00Z',
				'embed' => $embed,
			],
			false,
			new DateTimeImmutable('2026-11-15T10:00:00Z'),
			new DateTimeImmutable('2026-11-15T10:00:01Z'),
			new DateTimeImmutable('2026-11-15T10:00:01Z'),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function galleryItem(string $cid, string $alt, int $width, int $height): array
	{
		return [
			'image' => [
				'$type' => 'blob',
				'ref' => ['$link' => $cid],
				'mimeType' => 'image/png',
				'size' => 10,
			],
			'alt' => $alt,
			'aspectRatio' => ['width' => $width, 'height' => $height],
		];
	}
}
