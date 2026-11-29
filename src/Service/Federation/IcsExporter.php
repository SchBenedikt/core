<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemoteEventStatus;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use DateTimeZone;

use function html_entity_decode;
use function implode;
use function ord;
use function str_replace;
use function strip_tags;
use function strlen;
use function substr;

/**
 * Renders a stored remote Event as an iCalendar (RFC 5545) document.
 *
 * The export is deliberately a copy, not a subscription: the UID is the
 * remote object id so a calendar can deduplicate re-imports, and
 * LAST-MODIFIED tracks the peer's last applied edit. Times are emitted in
 * UTC (`Z`) or as `VALUE=DATE` for all-day events — never in a guessed
 * local timezone. Only metadata the peer published is written: the core
 * adds no location, organizer or attendee the source did not carry, so an
 * export can never imply an RSVP or leak a precise venue.
 */
final class IcsExporter
{
	private const UTC = 'UTC';

	private const LINE_LIMIT = 75;

	/**
	 * @throws RemoteEventException when the post carries no exportable event
	 */
	public function export(RemotePost $post): string
	{
		$event = $post->metadata?->event;
		if ($event === null) {
			throw new RemoteEventException(
				'event_not_exportable',
				'This remote post has no exportable event.',
			);
		}

		$stamp = $post->updatedAt ?? $post->publishedAt;
		$lines = [
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Aloha Social//Core//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:' . $post->objectId,
			'DTSTAMP:' . self::utc($stamp),
			'LAST-MODIFIED:' . self::utc($stamp),
		];

		if ($event->allDay) {
			$lines[] = 'DTSTART;VALUE=DATE:' . self::day($event->startsAt);
			// RFC 5545 DATE values end exclusively; a peer that gave no end
			// still means one calendar day.
			$lines[] = 'DTEND;VALUE=DATE:' . self::day(
				$event->endsAt ?? $event->startsAt->modify('+1 day'),
			);
		} else {
			$lines[] = 'DTSTART:' . self::utc($event->startsAt);
			if ($event->endsAt !== null) {
				$lines[] = 'DTEND:' . self::utc($event->endsAt);
			}
		}

		$lines[] = 'SUMMARY:' . self::escape($event->name);

		$location = $event->place?->summary() ?? $event->location;
		if ($location !== null) {
			$lines[] = 'LOCATION:' . self::escape($location);
		}

		$lines[] = 'URL:' . self::escape($event->participationUrl ?? $post->objectId);

		$status = self::status($event->status);
		if ($status !== null) {
			$lines[] = 'STATUS:' . $status;
		}

		$description = self::description($post->content);
		if ($description !== null) {
			$lines[] = 'DESCRIPTION:' . self::escape($description);
		}

		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';

		return implode("\r\n", array_map(self::fold(...), $lines)) . "\r\n";
	}

	private static function status(?RemoteEventStatus $status): ?string
	{
		return match ($status) {
			RemoteEventStatus::Confirmed => 'CONFIRMED',
			RemoteEventStatus::Tentative => 'TENTATIVE',
			RemoteEventStatus::Cancelled => 'CANCELLED',
			null => null,
		};
	}

	private static function utc(DateTimeImmutable $time): string
	{
		return Time::toSecondPrecision($time->setTimezone(new DateTimeZone(self::UTC)))
			->format('Ymd\\THis\\Z');
	}

	private static function day(DateTimeImmutable $time): string
	{
		return $time->setTimezone(new DateTimeZone(self::UTC))->format('Ymd');
	}

	/**
	 * The post body is HTML from the peer; the calendar gets the same plain
	 * text a card would show.
	 */
	private static function description(string $content): ?string
	{
		$text = trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

		return $text === '' ? null : $text;
	}

	/**
	 * RFC 5545 TEXT escaping: backslash first, then structural characters,
	 * and every newline flavour folded to the `\n` escape.
	 */
	private static function escape(string $value): string
	{
		return str_replace(
			['\\', "\r\n", "\r", "\n", ';', ','],
			['\\\\', '\\n', '\\n', '\\n', '\\;', '\\,'],
			$value,
		);
	}

	/**
	 * Content lines are folded to 75 octets with CRLF + space continuations,
	 * without splitting a multi-byte UTF-8 sequence.
	 */
	private static function fold(string $line): string
	{
		$parts = [];
		$limit = self::LINE_LIMIT;
		while (strlen($line) > $limit) {
			$cut = $limit;
			// A continuation byte (10xxxxxx) at the cut means the sequence
			// would split; back off to its lead byte instead.
			while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
				$cut--;
			}
			if ($cut === 0) {
				$cut = $limit;
			}

			$parts[] = substr($line, 0, $cut);
			$line = substr($line, $cut);
			// Continuation lines already carry one leading space.
			$limit = self::LINE_LIMIT - 1;
		}

		$parts[] = $line;

		return implode("\r\n ", $parts);
	}
}
