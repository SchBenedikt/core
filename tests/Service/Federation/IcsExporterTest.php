<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemoteEventMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteEventStatus;
use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePlaceMetadata;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Service\Federation\IcsExporter;
use AlohaSocial\Core\Service\Federation\RemoteEventException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

use function explode;
use function strlen;
use function str_replace;

/**
 * The iCalendar projection of a stored remote Event.
 *
 * These cases pin the wire format a calendar client parses: UTC instants,
 * calendar dates for all-day events, RFC 5545 escaping and 75-octet folding,
 * and a stable UID/LAST-MODIFIED pair.
 */
final class IcsExporterTest extends TestCase
{
	private IcsExporter $exporter;

	protected function setUp(): void
	{
		$this->exporter = new IcsExporter();
	}

	public function testATimedEventExportsUtcInstants(): void
	{
		$ics = $this->exporter->export($this->post(
			new RemoteEventMetadata(
				name: 'Concert',
				startsAt: new DateTimeImmutable('2026-12-01T18:00:00+02:00'),
				endsAt: new DateTimeImmutable('2026-12-01T20:00:00+02:00'),
				location: 'Town hall',
			),
		));

		self::assertStringContainsString("DTSTART:20261201T160000Z\r\n", $ics);
		self::assertStringContainsString("DTEND:20261201T180000Z\r\n", $ics);
		self::assertStringContainsString("SUMMARY:Concert\r\n", $ics);
		self::assertStringContainsString("LOCATION:Town hall\r\n", $ics);
		self::assertStringContainsString("UID:https://gancio.example/events/1\r\n", $ics);
		self::assertStringNotContainsString('STATUS:', $ics);
		self::assertStringEndsWith("END:VCALENDAR\r\n", $ics);
	}

	public function testAPublishedAddressJoinsTheLocationLine(): void
	{
		$ics = $this->exporter->export($this->post(
			new RemoteEventMetadata(
				name: 'Concert',
				startsAt: new DateTimeImmutable('2026-12-01T18:00:00Z'),
				location: 'Town hall',
				place: new RemotePlaceMetadata(
					name: 'Town hall',
					address: '1 Main St, Springfield',
				),
			),
		));

		self::assertStringContainsString("LOCATION:Town hall\, 1 Main St\, Springfield\r\n", $ics);
	}

	public function testAnAllDayEventExportsCalendarDates(): void
	{
		$ics = $this->exporter->export($this->post(
			new RemoteEventMetadata(
				name: 'Fair',
				startsAt: new DateTimeImmutable('2026-06-01T00:00:00Z'),
				allDay: true,
			),
		));

		self::assertStringContainsString("DTSTART;VALUE=DATE:20260601\r\n", $ics);
		// No end was published: the export still marks exactly one day.
		self::assertStringContainsString("DTEND;VALUE=DATE:20260602\r\n", $ics);
	}

	public function testACancelledEventKeepsItsStatus(): void
	{
		$ics = $this->exporter->export($this->post(
			new RemoteEventMetadata(
				name: 'Concert',
				startsAt: new DateTimeImmutable('2026-12-01T18:00:00Z'),
				status: RemoteEventStatus::Cancelled,
			),
		));

		self::assertStringContainsString("STATUS:CANCELLED\r\n", $ics);
	}

	public function testTextIsEscapedForIcs(): void
	{
		$ics = $this->exporter->export($this->post(
			new RemoteEventMetadata(
				name: 'Gig, "Live"; tour\\night',
				startsAt: new DateTimeImmutable('2026-12-01T18:00:00Z'),
				location: "Halle\n1; side",
			),
			'<p>Doors <b>open</b> at 18:00, bring &amp; enjoy — €5</p>',
		));

		self::assertStringContainsString('SUMMARY:Gig\\, "Live"\\; tour\\\\night', $ics);
		self::assertStringContainsString('LOCATION:Halle\\n1\\; side', $ics);
		self::assertStringContainsString('DESCRIPTION:Doors open at 18:00\\, bring & enjoy — €5', $ics);
	}

	public function testLongLinesFoldWithoutSplittingUtf8(): void
	{
		$name = str_repeat('Böse ', 30); // multibyte characters past the fold point
		$ics = $this->exporter->export($this->post(
			new RemoteEventMetadata(
				name: $name,
				startsAt: new DateTimeImmutable('2026-12-01T18:00:00Z'),
			),
		));

		$physical = explode("\r\n", $ics);
		foreach ($physical as $line) {
			self::assertLessThanOrEqual(75, strlen($line), 'A folded line stays within 75 octets.');
		}

		// Unfolding restores the escaped content line.
		$unfolded = str_replace("\r\n ", '', $ics);
		self::assertStringContainsString('SUMMARY:' . $name, $unfolded);
	}

	public function testLastModifiedTracksTheAppliedEdit(): void
	{
		$post = new RemotePost(
			activityId: 'https://gancio.example/activities/1',
			objectId: 'https://gancio.example/events/1',
			actorId: 'https://gancio.example/actors/org',
			kind: RemotePostKind::Post,
			content: '',
			contentWarning: null,
			publishedAt: new DateTimeImmutable('2026-11-01T10:00:00Z'),
			updatedAt: new DateTimeImmutable('2026-11-10T09:30:00Z'),
			objectType: RemoteObjectType::Event,
			metadata: new RemoteObjectMetadata(
				event: new RemoteEventMetadata(
					name: 'Concert',
					startsAt: new DateTimeImmutable('2026-12-01T18:00:00Z'),
				),
			),
		);

		$ics = $this->exporter->export($post);

		self::assertStringContainsString("DTSTAMP:20261110T093000Z\r\n", $ics);
		self::assertStringContainsString("LAST-MODIFIED:20261110T093000Z\r\n", $ics);
	}

	public function testAPostWithoutAnEventIsRefused(): void
	{
		$this->expectException(RemoteEventException::class);
		$this->expectExceptionMessage('no exportable event');

		$this->exporter->export(new RemotePost(
			activityId: 'https://peer.example/activities/1',
			objectId: 'https://peer.example/notes/1',
			actorId: 'https://peer.example/actors/bob',
			kind: RemotePostKind::Post,
			content: 'just a note',
			contentWarning: null,
			publishedAt: new DateTimeImmutable('2026-11-01T10:00:00Z'),
		));
	}

	private function post(RemoteEventMetadata $event, string $content = ''): RemotePost
	{
		return new RemotePost(
			activityId: 'https://gancio.example/activities/1',
			objectId: 'https://gancio.example/events/1',
			actorId: 'https://gancio.example/actors/org',
			kind: RemotePostKind::Post,
			content: $content,
			contentWarning: null,
			publishedAt: new DateTimeImmutable('2026-11-01T10:00:00Z'),
			objectType: RemoteObjectType::Event,
			metadata: new RemoteObjectMetadata(event: $event),
		);
	}
}
