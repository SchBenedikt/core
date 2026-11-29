<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InboxRejectedException;
use AlohaSocial\Core\Domain\Federation\RemoteEventStatus;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\Federation\RemotePostFactory;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

use function array_merge;

/**
 * Typed remote objects at the ingestion boundary.
 *
 * The factory is the single place inbox delivery and outbox backfill agree on
 * content, timestamps and metadata, so these cases pin what a Gancio,
 * Mobilizon, PeerTube or Mastodon object turns into before storage.
 */
final class RemotePostFactoryTest extends TestCase
{
	private const ACTOR = 'https://peer.example/users/bob';

	private RemotePostFactory $factory;

	protected function setUp(): void
	{
		$this->factory = new RemotePostFactory(new FrozenClock(Time::parse('2026-11-11T12:00:00Z')));
	}

	public function testPrivateAndUnaddressedCreatesAreRejected(): void
	{
		$private = $this->create([
			'id' => 'https://peer.example/notes/private',
			'type' => 'Note',
			'content' => 'private',
			'attributedTo' => self::ACTOR,
		]);
		$private['object']['to'] = ['https://local.example/users/alice'];
		unset($private['to']);
		try {
			$this->factory->fromCreate(self::ACTOR, $private);
			self::fail('A direct message must not become a timeline post.');
		} catch (InboxRejectedException $exception) {
			self::assertSame('unsupported_audience', $exception->reason);
		}

		$unaddressed = $this->create([
			'id' => 'https://peer.example/notes/unaddressed',
			'type' => 'Note',
			'content' => 'unaddressed',
			'attributedTo' => self::ACTOR,
		]);
		unset($unaddressed['to']);
		try {
			$this->factory->fromCreate(self::ACTOR, $unaddressed);
			self::fail('An unaddressed post must not become timeline data.');
		} catch (InboxRejectedException $exception) {
			self::assertSame('unsupported_audience', $exception->reason);
		}
	}

	public function testFollowersOnlyCreateIsAccepted(): void
	{
		$post = $this->create([
			'id' => 'https://peer.example/notes/followers',
			'type' => 'Note',
			'content' => 'followers only',
			'attributedTo' => self::ACTOR,
		]);
		$post['object']['to'] = ['https://peer.example/collections/friends'];

		self::assertSame(
			'followers only',
			$this->factory->fromCreate(self::ACTOR, $post, 'https://peer.example/collections/friends')->content,
		);
	}

	public function testACreateAddressedToAnotherActorsCollectionIsRejected(): void
	{
		// The advertised followers URL is only honoured on the actor's own
		// server: naming a foreign collection must not turn a post addressed
		// to it into this actor's followers audience.
		$post = $this->create([
			'id' => 'https://peer.example/notes/borrowed',
			'type' => 'Note',
			'content' => 'borrowed audience',
			'attributedTo' => self::ACTOR,
		]);
		$post['object']['to'] = ['https://other.example/users/victim/followers'];

		try {
			$this->factory->fromCreate(
				self::ACTOR,
				$post,
				'https://other.example/users/victim/followers',
			);
			self::fail('A foreign followers collection must not be honoured.');
		} catch (InboxRejectedException $exception) {
			self::assertSame('unsupported_audience', $exception->reason);
		}
	}

	public function testAnAnnounceOfItsOwnPostHonoursTheAdvertisedCollection(): void
	{
		// A nonstandard but actor-owned followers URL is the verified audience
		// for the actor's own Announce, exactly as for its Create.
		$post = $this->factory->fromAnnounce(self::ACTOR, [
			'id' => 'https://peer.example/announces/followers',
			'type' => 'Announce',
			'to' => ['https://peer.example/collections/friends'],
			'object' => [
				'id' => 'https://peer.example/notes/followers',
				'type' => 'Note',
				'content' => 'followers only',
				'attributedTo' => self::ACTOR,
				'to' => ['https://peer.example/collections/friends'],
			],
			'published' => '2026-11-11T11:00:00Z',
		], null, 'https://peer.example/collections/friends');

		self::assertSame(Visibility::Followers, $post->audience);
	}

	public function testAnAnnounceOfItsOwnPostKeepsTheConventionalCollectionFallback(): void
	{
		// The actor's own `{actor}/followers` URL is a self-claim on the
		// actor's own server: without an advertised collection it remains
		// the fallback, exactly as for a Create. Only third-party authors
		// fail closed, because their collection was never verified.
		$post = $this->factory->fromAnnounce(self::ACTOR, [
			'id' => 'https://peer.example/announces/fallback',
			'type' => 'Announce',
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => [
				'id' => 'https://peer.example/notes/fallback',
				'type' => 'Note',
				'content' => 'followers only',
				'attributedTo' => self::ACTOR,
				'to' => [self::ACTOR . '/followers'],
			],
			'published' => '2026-11-11T11:00:00Z',
		]);

		self::assertSame(Visibility::Followers, $post->audience);
	}

	public function testAnArticleKeepsItsTitleWithAnEmptyBody(): void
	{
		$post = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/articles/1',
			'type' => 'Article',
			'name' => 'A long read',
			'content' => '',
			'published' => '2026-11-11T10:00:00Z',
			'attributedTo' => self::ACTOR,
		]));

		self::assertSame(RemoteObjectType::Article, $post->objectType);
		self::assertSame('', $post->content);
		self::assertSame('A long read', $post->metadata?->title);
		self::assertNull($post->metadata?->event);
	}

	public function testATitleIsStoredAsPlainText(): void
	{
		$post = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/pages/1',
			'type' => 'Page',
			'name' => '<b>Hello</b> &amp; welcome',
			'content' => 'Body',
			'attributedTo' => self::ACTOR,
		]));

		self::assertSame('Hello & welcome', $post->metadata?->title);
	}

	public function testAGancioEventKeepsItsScheduleLocationAndStatus(): void
	{
		$post = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://gancio.example/events/1',
			'type' => 'Event',
			'name' => 'Concert',
			'startTime' => '2026-12-01T18:00:00Z',
			'endTime' => '2026-12-01T20:00:00Z',
			'location' => ['type' => 'Place', 'name' => 'Town <i>hall</i>'],
			'eventStatus' => 'cancelled',
			'attributedTo' => self::ACTOR,
		], 'https://gancio.example/activities/1'));

		self::assertSame(RemoteObjectType::Event, $post->objectType);
		self::assertSame('Concert', $post->metadata?->event?->name);
		self::assertSame('Town hall', $post->metadata?->event?->location);
		self::assertSame(RemoteEventStatus::Cancelled, $post->metadata?->event?->status);
		self::assertSame('2026-12-01T18:00:00Z', Time::format($post->metadata->event->startsAt));
		self::assertNull($post->deletedAt, 'A cancelled event is not a Delete.');

		$presented = $post->toArray();
		self::assertSame('event', $presented['object_type']);
		self::assertSame('Concert', $presented['metadata']['event']['name']);
		self::assertSame('cancelled', $presented['metadata']['event']['status']);
		self::assertSame('Town hall', $presented['metadata']['event']['place']['name']);
		self::assertNull($presented['metadata']['event']['place']['address']);
		self::assertNull($presented['metadata']['event']['place']['latitude']);
	}

	public function testAPlaceObjectKeepsItsPublishedAddressAndCoordinates(): void
	{
		$post = $this->eventWith([
			'location' => [
				'type' => 'Place',
				'name' => 'Town <i>hall</i>',
				'address' => [
					'type' => 'PostalAddress',
					'streetAddress' => '1 Main St',
					'addressLocality' => 'Springfield',
					'addressCountry' => 'US',
				],
				'latitude' => 52.52,
				'longitude' => 13.405,
			],
		]);

		$place = $post->metadata?->event?->place;
		self::assertSame('Town hall', $post->metadata?->event?->location);
		self::assertSame('Town hall', $place?->name);
		self::assertSame('1 Main St, Springfield, US', $place?->address);
		self::assertSame(52.52, $place?->latitude);
		self::assertSame(13.405, $place?->longitude);
		self::assertSame('Town hall, 1 Main St, Springfield, US', $place?->summary());
	}

	public function testAGeoCoordinatesObjectSuppliesThePlacePosition(): void
	{
		$post = $this->eventWith([
			'location' => [
				'type' => 'Place',
				'name' => 'Park',
				'geo' => ['type' => 'GeoCoordinates', 'latitude' => '48.2', 'longitude' => 11.6],
			],
		]);

		self::assertSame(48.2, $post->metadata?->event?->place?->latitude);
		self::assertSame(11.6, $post->metadata?->event?->place?->longitude);
	}

	public function testAnOutOfRangeCoordinateDropsTheWholePair(): void
	{
		$post = $this->eventWith([
			'location' => [
				'type' => 'Place',
				'name' => 'Nowhere',
				'latitude' => 999.0,
				'longitude' => 0.0,
			],
		]);

		$place = $post->metadata?->event?->place;
		self::assertSame('Nowhere', $place?->name);
		self::assertNull($place?->latitude);
		self::assertNull($place?->longitude);
	}

	public function testABareLocationNameHasNoStructuredPlaceFields(): void
	{
		$post = $this->eventWith(['location' => 'Community garden']);

		$place = $post->metadata?->event?->place;
		self::assertSame('Community garden', $post->metadata?->event?->location);
		self::assertSame('Community garden', $place?->name);
		self::assertNull($place?->address);
		self::assertNull($place?->latitude);
		self::assertNull($place?->longitude);
	}

	public function testAPlaceWithoutANameIsIgnored(): void
	{
		$post = $this->eventWith([
			'location' => [
				'type' => 'Place',
				'address' => '1 Main St',
				'latitude' => 52.52,
				'longitude' => 13.405,
			],
		]);

		self::assertNull($post->metadata?->event?->location);
		self::assertNull($post->metadata?->event?->place);
	}

	public function testAnUpdateRefreshesThePublishedPlace(): void
	{
		$target = $this->eventWith([
			'location' => 'Old hall',
		]);

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://gancio.example/updates/2',
			'type' => 'Update',
			'object' => [
				'id' => 'https://gancio.example/events/1',
				'type' => 'Event',
				'name' => 'Concert',
				'content' => '',
				'startTime' => '2026-12-01T18:00:00Z',
				'location' => [
					'type' => 'Place',
					'name' => 'New arena',
					'address' => '5 Arena Way',
				],
				'updated' => '2026-11-20T09:00:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertSame('New arena', $updated->metadata?->event?->place?->name);
		self::assertSame('5 Arena Way', $updated->metadata?->event?->place?->address);
	}

	public function testARetitledEventKeepsItsPlaceAndAllDayFlag(): void
	{
		$target = $this->eventWith([
			'name' => 'Old name',
			'startTime' => '2026-06-01',
			'location' => [
				'type' => 'Place',
				'name' => 'Town hall',
				'latitude' => 52.52,
				'longitude' => 13.405,
			],
		]);

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://gancio.example/updates/3',
			'type' => 'Update',
			'object' => [
				'id' => 'https://gancio.example/events/1',
				'type' => 'Event',
				'name' => 'Renamed fair',
				'content' => '',
				'updated' => '2026-11-20T09:00:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		$event = $updated->metadata?->event;
		self::assertSame('Renamed fair', $event?->name);
		self::assertTrue($event?->allDay);
		self::assertSame('Town hall', $event?->place?->name);
		self::assertSame(52.52, $event?->place?->latitude);
	}

	public function testAnUnknownEventStatusIsIgnored(): void
	{
		$post = $this->eventWith(['eventStatus' => 'postponed-by-peer']);

		self::assertNull($post->metadata?->event?->status);
	}

	public function testAMobilizonParticipationUrlStaysASeparateValidatedLink(): void
	{
		$post = $this->eventWith([
			'externalParticipationUrl' => 'https://mobilizon.example/events/1/participate',
		]);

		self::assertSame(
			'https://mobilizon.example/events/1/participate',
			$post->metadata?->event?->participationUrl,
		);
		self::assertSame('https://gancio.example/events/1', $post->objectId);
	}

	public function testAnUnsafeParticipationUrlIsRefused(): void
	{
		$this->expectException(InboxRejectedException::class);

		$this->eventWith(['externalParticipationUrl' => 'javascript:alert(1)']);
	}

	public function testAnInvalidEventDateIsRefused(): void
	{
		$this->expectException(InboxRejectedException::class);

		$this->eventWith(['startTime' => 'next tuesday']);
	}

	public function testAnEventCannotEndBeforeItStarts(): void
	{
		$this->expectException(InboxRejectedException::class);

		$this->eventWith(['endTime' => '2026-12-01T17:00:00Z']);
	}

	public function testAMediaOnlyVideoKeepsDurationSourcesAndThumbnail(): void
	{
		$post = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peertube.example/videos/1',
			'type' => 'Video',
			'content' => '',
			'duration' => 'PT1M30S',
			'icon' => ['type' => 'Image', 'url' => 'https://peertube.example/thumb.jpg'],
			'url' => [
				['type' => 'Link', 'mediaType' => 'video/mp4', 'href' => 'https://peertube.example/v.mp4'],
				['type' => 'Link', 'mediaType' => 'video/webm', 'href' => 'https://peertube.example/v.webm'],
			],
			'attributedTo' => self::ACTOR,
		]));

		self::assertSame(RemoteObjectType::Video, $post->objectType);
		self::assertSame('', $post->content);
		self::assertSame(90, $post->metadata?->media?->durationSeconds);
		self::assertSame('https://peertube.example/thumb.jpg', $post->metadata?->media?->thumbnailUrl);
		self::assertSame([
			'video/mp4' => 'https://peertube.example/v.mp4',
			'video/webm' => 'https://peertube.example/v.webm',
		], $post->metadata?->media?->sources);
	}

	public function testAMalformedDurationIsDroppedRatherThanRefusingTheObject(): void
	{
		$post = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/audio/1',
			'type' => 'Audio',
			'duration' => 'ninety seconds',
			'url' => 'https://peer.example/a.mp3',
			'attributedTo' => self::ACTOR,
		]));

		self::assertSame(RemoteObjectType::Audio, $post->objectType);
		self::assertNull($post->metadata?->media?->durationSeconds);
		self::assertSame(['source0' => 'https://peer.example/a.mp3'], $post->metadata?->media?->sources);
	}

	public function testAnObjectWithoutContentOrMetadataIsStillRefused(): void
	{
		$this->expectException(InboxRejectedException::class);

		$this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/empty',
			'type' => 'Note',
			'attributedTo' => self::ACTOR,
		]));
	}

	public function testAnIriTypeAndATypeListResolveToTheSameKind(): void
	{
		self::assertSame(
			RemoteObjectType::Question,
			RemoteObjectType::fromActivityType(['https://www.w3.org/ns/activitystreams#Question']),
		);
		self::assertSame(RemoteObjectType::Video, RemoteObjectType::fromActivityType('Video'));
		self::assertNull(RemoteObjectType::fromActivityType('Thing'));
	}

	public function testAnUnknownExplicitTypeFallsBackToANote(): void
	{
		$post = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/things/1',
			'type' => 'Thing',
			'content' => 'Still readable',
			'attributedTo' => self::ACTOR,
		]));

		self::assertSame(RemoteObjectType::Note, $post->objectType);
		self::assertNull($post->metadata);
	}

	public function testAnAnnounceOfAnArticleCarriesTheEmbeddedMetadata(): void
	{
		$post = $this->factory->fromAnnounce(self::ACTOR, [
			'id' => 'https://peer.example/announces/1',
			'type' => 'Announce',
			'object' => [
				'id' => 'https://peer.example/articles/1',
				'type' => 'Article',
				'name' => 'Shared read',
				'content' => 'Body',
				'attributedTo' => 'https://peer.example/users/carol',
			],
			'published' => '2026-11-11T11:00:00Z',
		]);

		self::assertSame(RemotePostKind::Boost, $post->kind);
		self::assertSame(RemoteObjectType::Article, $post->objectType);
		self::assertSame('Shared read', $post->metadata?->title);
	}

	public function testAPublicAnnounceCannotUpgradeARestrictedEmbeddedObject(): void
	{
		$post = $this->factory->fromAnnounce(self::ACTOR, [
			'id' => 'https://peer.example/announces/restricted',
			'type' => 'Announce',
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => [
				'id' => 'https://peer.example/notes/followers-only',
				'type' => 'Note',
				'content' => 'followers only',
				'attributedTo' => 'https://peer.example/users/carol',
				'to' => ['https://peer.example/users/carol/followers'],
			],
			'published' => '2026-11-11T11:00:00Z',
		]);

		// The embedded object is addressed to its author's followers, but
		// that collection was never verified: only the announcer's own actor
		// document is known on this path. The conventional
		// `{author}/followers` guess must not upgrade the claim, so the
		// audience stays unknown rather than followers-visible.
		self::assertNull($post->audience);
	}

	public function testAnEmbeddedObjectAddressedToStrangersStaysUnknown(): void
	{
		$post = $this->factory->fromAnnounce(self::ACTOR, [
			'id' => 'https://peer.example/announces/strangers',
			'type' => 'Announce',
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => [
				'id' => 'https://peer.example/notes/strangers',
				'type' => 'Note',
				'content' => 'limited',
				'attributedTo' => 'https://peer.example/users/carol',
				'to' => ['https://peer.example/users/dave'],
			],
			'published' => '2026-11-11T11:00:00Z',
		]);

		self::assertNull($post->audience);
	}

	public function testAPublicEmbeddedObjectKeepsTheVerifiedPublicAudience(): void
	{
		$post = $this->factory->fromAnnounce(self::ACTOR, [
			'id' => 'https://peer.example/announces/public',
			'type' => 'Announce',
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => [
				'id' => 'https://peer.example/notes/public',
				'type' => 'Note',
				'content' => 'public',
				'attributedTo' => 'https://peer.example/users/carol',
				'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			],
			'published' => '2026-11-11T11:00:00Z',
		]);

		self::assertSame(Visibility::Public, $post->audience);
	}

	public function testAnAnnounceWithoutAnEmbeddedObjectFallsBackToTheTarget(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/videos/1',
			'type' => 'Video',
			'duration' => 'PT30S',
			'url' => 'https://peer.example/v.mp4',
			'attributedTo' => self::ACTOR,
		]));

		$post = $this->factory->fromAnnounce('https://other.example/users/dave', [
			'id' => 'https://other.example/announces/1',
			'type' => 'Announce',
			'object' => 'https://peer.example/videos/1',
			'published' => '2026-11-11T11:00:00Z',
		], $target);

		self::assertSame(RemoteObjectType::Video, $post->objectType);
		self::assertSame(30, $post->metadata?->media?->durationSeconds);
	}

	public function testAVerifiedTargetOutranksTheEmbeddedAnnounceCopy(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/1',
			'type' => 'Note',
			'content' => 'canonical content',
			'attributedTo' => self::ACTOR,
		]));

		$post = $this->factory->fromAnnounce('https://other.example/users/dave', [
			'id' => 'https://other.example/announces/1',
			'type' => 'Announce',
			'object' => [
				'id' => 'https://peer.example/notes/1',
				'type' => 'Note',
				'content' => 'forged embedded copy',
				'attributedTo' => 'https://other.example/users/dave',
			],
			'published' => '2026-11-11T11:00:00Z',
		], $target);

		// The stored canonical row is the reconciled truth: a boost snapshot
		// never prefers the announcer's embedded claims over it.
		self::assertSame('canonical content', $post->content);
		self::assertSame(self::ACTOR, $post->objectAuthorId);
	}

	public function testAnUpdateKeepsTheStoredTypeAndMetadata(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/articles/1',
			'type' => 'Article',
			'name' => 'Original',
			'content' => 'Before',
			'attributedTo' => self::ACTOR,
		]));

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/articles/1',
				'type' => 'Article',
				'name' => 'Original',
				'content' => 'After',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertSame('After', $updated->content);
		self::assertSame(RemoteObjectType::Article, $updated->objectType);
		self::assertSame('Original', $updated->metadata?->title);
		self::assertSame('2026-11-11T11:30:00Z', Time::format($updated->updatedAt));
	}

	public function testAnUpdateThatNarrowsTheAudienceIsApplied(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/1',
			'type' => 'Note',
			'content' => 'Before',
			'attributedTo' => self::ACTOR,
		]));
		self::assertSame(Visibility::Public, $target->audience);

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/notes/1',
				'type' => 'Note',
				'content' => 'After',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
				'to' => ['https://peer.example/users/bob/followers'],
			],
		]);

		self::assertSame(Visibility::Followers, $updated->audience);
	}

	public function testAnUpdateAddressedToSpecificPeopleNarrowsToDirect(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/1',
			'type' => 'Note',
			'content' => 'Before',
			'attributedTo' => self::ACTOR,
		]));

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/notes/1',
				'type' => 'Note',
				'content' => 'After',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
				'to' => ['https://peer.example/users/carol'],
			],
		]);

		self::assertSame(Visibility::Direct, $updated->audience);
	}

	public function testAnUpdateWithoutRecipientsKeepsTheStoredAudience(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/1',
			'type' => 'Note',
			'content' => 'Before',
			'attributedTo' => self::ACTOR,
		]));

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/notes/1',
				'type' => 'Note',
				'content' => 'After',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertSame(Visibility::Public, $updated->audience);
	}

	public function testAnUpdateThatWouldWidenTheAudienceIsRefused(): void
	{
		$create = $this->create([
			'id' => 'https://peer.example/notes/1',
			'type' => 'Note',
			'content' => 'Before',
			'attributedTo' => self::ACTOR,
		]);
		$create['to'] = ['https://peer.example/users/bob/followers'];
		$target = $this->factory->fromCreate(self::ACTOR, $create);
		self::assertSame(Visibility::Followers, $target->audience);

		try {
			$this->factory->fromUpdate($target, [
				'id' => 'https://peer.example/updates/1',
				'type' => 'Update',
				'object' => [
					'id' => 'https://peer.example/notes/1',
					'type' => 'Note',
					'content' => 'After',
					'updated' => '2026-11-11T11:30:00Z',
					'attributedTo' => self::ACTOR,
					'to' => ['https://www.w3.org/ns/activitystreams#Public'],
				],
			]);
			self::fail('A widening update must not be applied.');
		} catch (InboxRejectedException $exception) {
			self::assertSame('unsupported_audience', $exception->reason);
		}
	}
	public function testAnAllDayEventKeepsItsCalendarDate(): void
	{
		$post = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://gancio.example/events/fair',
			'type' => 'Event',
			'name' => 'Street fair',
			'startTime' => '2026-06-01',
			'endTime' => '2026-06-03',
			'attributedTo' => self::ACTOR,
		]));

		self::assertTrue($post->metadata?->event?->allDay);
		self::assertSame('2026-06-01T00:00:00Z', Time::format($post->metadata->event->startsAt));
		self::assertSame('2026-06-03T00:00:00Z', Time::format($post->metadata->event->endsAt));
	}

	public function testAnImpossibleCalendarDateIsRefused(): void
	{
		$this->expectException(InboxRejectedException::class);

		$this->eventWith(['startTime' => '2026-02-30']);
	}

	public function testAnUpdateRefreshesEventMetadata(): void
	{
		$target = $this->eventWith([]);

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://gancio.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://gancio.example/events/1',
				'type' => 'Event',
				'name' => 'Concert',
				'content' => 'Moved indoors',
				'startTime' => '2026-12-02T19:00:00Z',
				'eventStatus' => 'cancelled',
				'updated' => '2026-11-20T09:00:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertSame('2026-12-02T19:00:00Z', Time::format($updated->metadata?->event?->startsAt));
		self::assertSame(RemoteEventStatus::Cancelled, $updated->metadata?->event?->status);
	}

	public function testAnUpdateAppliesTheRevisedMetadata(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/articles/1',
			'type' => 'Article',
			'name' => 'Original title',
			'content' => 'Body',
			'summary' => 'Old warning',
			'attributedTo' => self::ACTOR,
		]));

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/articles/1',
				'type' => 'Article',
				'name' => 'Retitled',
				'content' => 'Body',
				'summary' => 'New warning',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertSame('Retitled', $updated->metadata?->title);
		self::assertSame('New warning', $updated->contentWarning);
	}

	public function testAnUpdateKeepsTheFieldsItDoesNotMention(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/articles/1',
			'type' => 'Article',
			'name' => 'Original title',
			'content' => 'Body',
			'summary' => 'Warning',
			'attributedTo' => self::ACTOR,
		]));

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/articles/1',
				'type' => 'Article',
				'content' => 'Edited body',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertSame('Edited body', $updated->content);
		self::assertSame('Original title', $updated->metadata?->title);
		self::assertSame('Warning', $updated->contentWarning);
	}

	public function testAnUpdateClearsTheFieldsItEmpties(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/articles/1',
			'type' => 'Article',
			'name' => 'Original title',
			'content' => 'Body',
			'summary' => 'Warning',
			'attributedTo' => self::ACTOR,
		]));

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/articles/1',
				'type' => 'Article',
				'name' => '',
				'content' => 'Body',
				'summary' => '',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertNull($updated->metadata, 'An emptied title leaves no metadata behind.');
		self::assertNull($updated->contentWarning);
	}

	public function testAMediaOnlyUpdateIsAcceptedAndReplacesTheSources(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peertube.example/videos/1',
			'type' => 'Video',
			'duration' => 'PT1M30S',
			'url' => 'https://peertube.example/v.mp4',
			'attributedTo' => self::ACTOR,
		]));
		self::assertSame('', $target->content);

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peertube.example/videos/1',
				'type' => 'Video',
				'duration' => 'PT2M',
				'url' => [
					['type' => 'Link', 'mediaType' => 'video/webm', 'href' => 'https://peertube.example/v.webm'],
				],
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertSame(RemoteObjectType::Video, $updated->objectType);
		self::assertSame('', $updated->content);
		self::assertSame(120, $updated->metadata?->media?->durationSeconds);
		self::assertSame(['video/webm' => 'https://peertube.example/v.webm'], $updated->metadata?->media?->sources);
	}

	public function testAnUpdateThatRemovesTheMediaListClearsTheSources(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peertube.example/videos/1',
			'type' => 'Video',
			'url' => 'https://peertube.example/v.mp4',
			'attributedTo' => self::ACTOR,
		]));

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peertube.example/videos/1',
				'type' => 'Video',
				'url' => [],
				'content' => 'Watch here',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertNull($updated->metadata, 'Emptying the source list clears the media metadata.');
	}

	public function testAnUpdateWithNothingToRenderIsStillRefused(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/1',
			'type' => 'Note',
			'content' => 'Body',
			'attributedTo' => self::ACTOR,
		]));

		$this->expectException(InboxRejectedException::class);

		// The revision empties the body and claims no metadata: nothing is
		// left to render, so the edit is refused like an empty Create.
		$this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/1',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/notes/1',
				'type' => 'Note',
				'content' => '',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);
	}

	public function testAPendingUpdateKeepsTheFullRevision(): void
	{
		$pending = $this->factory->pendingUpdate(self::ACTOR, [
			'id' => 'https://peer.example/updates/early',
			'type' => 'Update',
			'published' => '2026-11-11T10:05:00Z',
			'object' => [
				'id' => 'https://peer.example/articles/9',
				'type' => 'Article',
				'name' => 'Held title',
				'content' => 'Held body',
				'summary' => 'Held warning',
				'updated' => '2026-11-11T10:05:00Z',
				'attributedTo' => self::ACTOR,
			],
		], Time::parse('2026-11-11T12:00:00Z'));

		self::assertSame('Held body', $pending->content);
		self::assertSame('Held warning', $pending->contentWarning);
		self::assertNotNull($pending->revision);
		self::assertSame('Held title', $pending->revision['name'] ?? null);
	}

	public function testAPendingMediaOnlyUpdateIsAccepted(): void
	{
		$pending = $this->factory->pendingUpdate(self::ACTOR, [
			'id' => 'https://peer.example/updates/early',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peertube.example/videos/9',
				'type' => 'Video',
				'duration' => 'PT30S',
				'url' => 'https://peertube.example/v.mp4',
				'updated' => '2026-11-11T10:05:00Z',
				'attributedTo' => self::ACTOR,
			],
		], Time::parse('2026-11-11T12:00:00Z'));

		self::assertSame('', $pending->content);
		self::assertNotNull($pending->revision);
	}

	public function testACreateKeepsVerifiedEmojiTagsAndItsContentLanguage(): void
	{
		$post = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/emoji',
			'type' => 'Note',
			'content' => '<p>Hello :blobcat:</p>',
			'contentMap' => [
				'en' => '<p>Hello :blobcat:</p>',
				'ja' => '<p>こんにちは</p>',
			],
			'tag' => [
				[
					'type' => 'Emoji',
					'name' => ':blobcat:',
					'icon' => ['type' => 'Image', 'url' => 'https://cdn.example/blobcat.png'],
				],
				// A bare name and a plain-string icon verify the same way.
				[
					'type' => 'Emoji',
					'name' => 'wave',
					'icon' => 'https://cdn.example/wave.png',
				],
				// An http icon is not a verified emoji source and is dropped.
				[
					'type' => 'Emoji',
					'name' => ':insecure:',
					'icon' => ['url' => 'http://insecure.example/x.png'],
				],
				['type' => 'Hashtag', 'name' => 'wave'],
			],
			// Misskey-style emoji map: shortcode => icon URL.
			'emoji' => [
				':party:' => 'https://cdn.example/party.png',
				'not a shortcode' => 'https://cdn.example/nope.png',
			],
			'attributedTo' => self::ACTOR,
		]));

		self::assertSame('en', $post->metadata?->language);
		self::assertSame([
			['shortcode' => 'blobcat', 'url' => 'https://cdn.example/blobcat.png'],
			['shortcode' => 'wave', 'url' => 'https://cdn.example/wave.png'],
			['shortcode' => 'party', 'url' => 'https://cdn.example/party.png'],
		], $post->metadata?->emojis);
	}

	public function testAnAmbiguousOrUnmatchedContentMapLeavesTheLanguageUnknown(): void
	{
		// Two languages claim the identical stored text: which one the
		// origin meant is unverifiable, so the language stays unknown.
		$ambiguous = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/ambiguous',
			'type' => 'Note',
			'content' => 'same text',
			'contentMap' => ['en' => 'same text', 'de' => 'same text'],
			'attributedTo' => self::ACTOR,
		]));
		self::assertNull($ambiguous->metadata?->language);

		// The stored content matches no translation entry at all.
		$unmatched = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/unmatched',
			'type' => 'Note',
			'content' => 'edited after the map',
			'contentMap' => ['en' => 'original text'],
			'attributedTo' => self::ACTOR,
		]));
		self::assertNull($unmatched->metadata?->language);
	}

	public function testAnUpdateReplacesEmojiAndLanguageOnlyWhenItClaimsThem(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/evolving',
			'type' => 'Note',
			'content' => '<p>Hello :blobcat:</p>',
			'contentMap' => ['en' => '<p>Hello :blobcat:</p>'],
			'tag' => [
				[
					'type' => 'Emoji',
					'name' => ':blobcat:',
					'icon' => ['url' => 'https://cdn.example/blobcat.png'],
				],
			],
			'attributedTo' => self::ACTOR,
		]));
		self::assertSame('en', $target->metadata?->language);

		// New content without a contentMap cannot prove a language, so the
		// stored claim is cleared rather than kept stale.
		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/evolving',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/notes/evolving',
				'type' => 'Note',
				'content' => '<p>Hello again</p>',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertNull($updated->metadata?->language);
		// The tag field was not claimed, so the stored emoji list survives.
		self::assertSame([
			['shortcode' => 'blobcat', 'url' => 'https://cdn.example/blobcat.png'],
		], $updated->metadata?->emojis);

		// A claimed tag list replaces the stored one wholesale.
		$updated = $this->factory->fromUpdate($updated, [
			'id' => 'https://peer.example/updates/evolving-2',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/notes/evolving',
				'type' => 'Note',
				'content' => '<p>Hello :wave:</p>',
				'contentMap' => ['de' => '<p>Hello :wave:</p>'],
				'tag' => [
					[
						'type' => 'Emoji',
						'name' => ':wave:',
						'icon' => ['url' => 'https://cdn.example/wave.png'],
					],
				],
				'updated' => '2026-11-11T11:45:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		self::assertSame('de', $updated->metadata?->language);
		self::assertSame([
			['shortcode' => 'wave', 'url' => 'https://cdn.example/wave.png'],
		], $updated->metadata?->emojis);
	}

	public function testACreateKeepsTheInteractionPolicyReplyClause(): void
	{
		$post = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/gated',
			'type' => 'Note',
			'content' => 'followers only replies',
			'attributedTo' => self::ACTOR,
			'interactionPolicy' => [
				'canReply' => [
					'automaticApproval' => ['https://peer.example/users/bob/followers'],
					'manualApproval' => ['https://peer.example/users/carol'],
				],
			],
		]));

		self::assertNotNull($post->replyPolicy);
		self::assertSame(['https://peer.example/users/bob/followers'], $post->replyPolicy->automaticApproval);
		self::assertSame(['https://peer.example/users/carol'], $post->replyPolicy->manualApproval);

		// No clause at all is no policy: the post stays replyable.
		$open = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/open',
			'type' => 'Note',
			'content' => 'anyone replies',
			'attributedTo' => self::ACTOR,
		]));
		self::assertNull($open->replyPolicy);
	}

	public function testAnAnnounceKeepsTheEmbeddedReplyPolicy(): void
	{
		$post = $this->factory->fromAnnounce(self::ACTOR, [
			'id' => 'https://peer.example/announces/gated',
			'type' => 'Announce',
			'actor' => self::ACTOR,
			'object' => [
				'id' => 'https://peer.example/notes/gated-embedded',
				'type' => 'Note',
				'content' => 'embedded gated',
				'attributedTo' => self::ACTOR,
				'interactionPolicy' => [
					'canReply' => ['automaticApproval' => ['https://peer.example/users/bob']],
				],
			],
			'published' => '2026-11-11T11:00:00Z',
		]);

		self::assertNotNull($post->replyPolicy);
		self::assertSame(['https://peer.example/users/bob'], $post->replyPolicy->automaticApproval);
	}

	public function testAnUpdateKeepsTheStoredPolicyWhenTheRevisionOmitsIt(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/gated-revised',
			'type' => 'Note',
			'content' => 'before',
			'attributedTo' => self::ACTOR,
			'interactionPolicy' => [
				'canReply' => ['automaticApproval' => ['https://peer.example/users/bob']],
			],
		]));

		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/gated-revised',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/notes/gated-revised',
				'type' => 'Note',
				'content' => 'after',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);

		// The revision said nothing about replies, so the stored restriction
		// must survive: an update is not proof the policy went away.
		self::assertNotNull($updated->replyPolicy);
		self::assertSame(['https://peer.example/users/bob'], $updated->replyPolicy->automaticApproval);
	}

	public function testACreateUnionsBodyAndDeclaredHashtags(): void
	{
		$post = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/tagged',
			'type' => 'Note',
			'content' => '<p>launch day #News</p>',
			'tag' => [
				['type' => 'Hashtag', 'name' => '#Tech'],
				['type' => 'Hashtag', 'name' => 'dev'],
				// Emoji and Mention entries are not hashtags.
				['type' => 'Emoji', 'name' => ':wave:', 'icon' => ['url' => 'https://cdn.example/wave.png']],
				['type' => 'Mention', 'name' => '@bob'],
			],
			'attributedTo' => self::ACTOR,
		]));

		self::assertSame(['news', 'tech', 'dev'], $post->hashtags);
	}

	public function testAnUpdateWithoutATagFieldKeepsTheDeclaredTags(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/tagged-edit',
			'type' => 'Note',
			'content' => '<p>hello #old</p>',
			'tag' => [['type' => 'Hashtag', 'name' => '#aptag']],
			'attributedTo' => self::ACTOR,
		]));
		self::assertSame(['old', 'aptag'], $target->hashtags);

		// No `tag` field: the AP-derived tags of the stored set survive and
		// the new body is scanned for its own markers.
		$updated = $this->factory->fromUpdate($target, [
			'id' => 'https://peer.example/updates/tagged-edit',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/notes/tagged-edit',
				'type' => 'Note',
				'content' => '<p>edited #new</p>',
				'updated' => '2026-11-11T11:30:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);
		self::assertSame(['new', 'aptag'], $updated->hashtags);

		// A claimed `tag` list replaces the declared set wholesale.
		$updated = $this->factory->fromUpdate($updated, [
			'id' => 'https://peer.example/updates/tagged-edit-2',
			'type' => 'Update',
			'object' => [
				'id' => 'https://peer.example/notes/tagged-edit',
				'type' => 'Note',
				'content' => '<p>edited #newer</p>',
				'tag' => [['type' => 'Hashtag', 'name' => '#fresh']],
				'updated' => '2026-11-11T11:45:00Z',
				'attributedTo' => self::ACTOR,
			],
		]);
		self::assertSame(['newer', 'fresh'], $updated->hashtags);
	}

	public function testARevisionBodyKeepsTheStoredDeclaredHashtags(): void
	{
		$target = $this->factory->fromCreate(self::ACTOR, $this->create([
			'id' => 'https://peer.example/notes/tagged-revision',
			'type' => 'Note',
			'content' => '<p>hello #old</p>',
			'tag' => [['type' => 'Hashtag', 'name' => '#aptag']],
			'attributedTo' => self::ACTOR,
		]));

		self::assertSame(
			['fresh', 'aptag'],
			$this->factory->revisionHashtags($target, 'edited #fresh'),
		);
	}

	public function testAGoToSocialCreateFixtureKeepsItsInteractionPolicy(): void
	{
		// The captured GoToSocial document carries `interactionPolicy` on the
		// Note: replies from the author's followers pass automatically, anyone
		// else needs manual approval.
		$activity = json_decode(
			(string) file_get_contents(__DIR__ . '/../../Fixtures/gotosocial-create.json'),
			true,
			64,
			JSON_THROW_ON_ERROR,
		);

		$post = $this->factory->fromCreate('https://gotosocial.example/users/erin', $activity);

		self::assertSame(RemotePostKind::Post, $post->kind);
		self::assertSame(Visibility::Public, $post->audience);
		self::assertNotNull($post->replyPolicy);
		self::assertSame(
			['https://gotosocial.example/users/erin/followers'],
			$post->replyPolicy->automaticApproval,
		);
		self::assertSame(
			['https://gotosocial.example/users/frank'],
			$post->replyPolicy->manualApproval,
		);
	}

	/**
	 * @param array<string, mixed> $object
	 *
	 * @return array<string, mixed>
	 */
	private function create(array $object, ?string $activityId = null): array
	{
		return [
			'id' => $activityId ?? 'https://peer.example/activities/1',
			'type' => 'Create',
			'actor' => self::ACTOR,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => $object,
		];
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	private function eventWith(array $extra): RemotePost
	{
		return $this->factory->fromCreate(self::ACTOR, $this->create(array_merge([
			'id' => 'https://gancio.example/events/1',
			'type' => 'Event',
			'name' => 'Concert',
			'startTime' => '2026-12-01T18:00:00Z',
			'attributedTo' => self::ACTOR,
		], $extra), 'https://gancio.example/activities/1'));
	}
}
