<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The extended label model: expiry horizons and per-target subjects.
 */
final class AtprotoLabelTest extends TestCase
{
	private const DID = 'did:plc:labeler';

	private const AUTHOR = 'did:plc:author';

	private const URI = 'at://did:plc:author/app.bsky.feed.post/abc';

	public function testExpiryHorizon(): void
	{
		$label = new AtprotoLabel('spam', self::DID, expiresAt: new DateTimeImmutable('2026-11-11T10:00:00Z'));
		$now = new DateTimeImmutable('2026-11-11T10:00:00Z');

		self::assertTrue($label->isExpired($now));
		self::assertTrue($label->isExpired(new DateTimeImmutable('2026-11-11T10:00:01Z')));
		self::assertFalse($label->isExpired(new DateTimeImmutable('2026-11-11T09:59:59Z')));
		self::assertFalse((new AtprotoLabel('spam', self::DID))->isExpired($now));
	}

	public function testSubjectScoping(): void
	{
		$unscoped = new AtprotoLabel('spam', self::DID);
		self::assertTrue($unscoped->appliesTo(self::URI, self::AUTHOR));

		$record = new AtprotoLabel('spam', self::DID, subject: self::URI);
		self::assertTrue($record->appliesTo(self::URI, self::AUTHOR));
		self::assertFalse($record->appliesTo('at://did:plc:author/app.bsky.feed.post/other', self::AUTHOR));

		$account = new AtprotoLabel('spam', self::DID, subject: self::AUTHOR);
		self::assertTrue($account->appliesTo(self::URI, self::AUTHOR));
		self::assertFalse($account->appliesTo(self::URI, 'did:plc:someone-else'));
	}

	public function testInvalidSubjectsAreRejected(): void
	{
		$this->expectException(InvalidArgumentException::class);

		new AtprotoLabel('spam', self::DID, subject: 'not-a-uri');
	}

	public function testArrayRoundTripKeepsEveryField(): void
	{
		$label = new AtprotoLabel(
			'spam',
			self::DID,
			true,
			self::URI,
			new DateTimeImmutable('2027-01-01T00:00:00Z'),
		);

		$wire = $label->toArray();
		self::assertSame('spam', $wire['val']);
		self::assertSame(self::DID, $wire['src']);
		self::assertTrue($wire['neg']);
		self::assertSame(self::URI, $wire['uri']);
		self::assertSame('2027-01-01T00:00:00+00:00', $wire['exp']);

		$parsed = AtprotoLabel::fromArray($wire);
		self::assertNotNull($parsed);
		self::assertEquals($label, $parsed);
	}

	public function testFromArrayRejectsWhatItCannotJudge(): void
	{
		self::assertNull(AtprotoLabel::fromArray('spam'));
		self::assertNull(AtprotoLabel::fromArray(['val' => 'spam']));
		self::assertNull(AtprotoLabel::fromArray(['val' => 'spam', 'src' => self::DID, 'neg' => 'yes']));
		self::assertNull(AtprotoLabel::fromArray([
			'val' => 'spam',
			'src' => self::DID,
			'exp' => 'next tuesday',
		]));
		self::assertNull(AtprotoLabel::fromArray(['val' => 'spam', 'src' => 'not-a-did']));
	}
}
