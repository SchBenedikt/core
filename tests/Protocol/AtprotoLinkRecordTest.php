<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Protocol;

use AlohaSocial\Core\Protocol\Atproto\AtprotoBlob;
use AlohaSocial\Core\Protocol\Atproto\AtprotoLinkRecord;
use AlohaSocial\Core\Protocol\Atproto\AtprotoProfileLink;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

final class AtprotoLinkRecordTest extends TestCase
{
	public function testTheRecordCarriesTheLinkFields(): void
	{
		$link = new AtprotoProfileLink('https://example.com', 'Example');

		$record = AtprotoLinkRecord::fromLink(
			$link,
			new AtprotoBlob('bafy-icon', 'image/png', 42),
			Time::parse('2026-11-29T10:00:00Z'),
		);

		self::assertSame('app.bsky.actor.link', $record['$type']);
		self::assertSame('https://example.com', $record['url']);
		self::assertSame('Example', $record['title']);
		self::assertSame('2026-11-29T10:00:00Z', $record['createdAt']);
		self::assertSame('bafy-icon', $record['icon']['ref']['$link']);
		self::assertSame('image/png', $record['icon']['mimeType']);
	}

	public function testTheRecordOmitsMissingTitleAndIcon(): void
	{
		$record = AtprotoLinkRecord::fromLink(
			new AtprotoProfileLink('https://example.com'),
			null,
			Time::parse('2026-11-29T10:00:00Z'),
		);

		self::assertSame(['$type', 'url', 'createdAt'], array_keys($record));
	}

	public function testTheRecordKeyIsStableForTheSameLink(): void
	{
		$first = new AtprotoProfileLink('https://example.com', 'Example');
		$second = new AtprotoProfileLink('https://example.com', 'Example');
		$other = new AtprotoProfileLink('https://example.com', 'Other');
		$otherAccount = new AtprotoProfileLink('https://example.com', 'Example');

		self::assertSame(
			AtprotoLinkRecord::rkey('did:plc:alice', $first),
			AtprotoLinkRecord::rkey('did:plc:alice', $second),
		);
		self::assertNotSame(
			AtprotoLinkRecord::rkey('did:plc:alice', $first),
			AtprotoLinkRecord::rkey('did:plc:alice', $other),
		);
		self::assertNotSame(
			AtprotoLinkRecord::rkey('did:plc:alice', $first),
			AtprotoLinkRecord::rkey('did:plc:bob', $otherAccount),
		);
		self::assertMatchesRegularExpression('/^link-[a-f0-9]{32}$/', AtprotoLinkRecord::rkey('did:plc:alice', $first));
	}
}
