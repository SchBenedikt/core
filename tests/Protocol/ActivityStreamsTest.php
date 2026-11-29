<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Protocol;

use AlohaSocial\Core\Protocol\ActivityPub\ActivityStreams;
use PHPUnit\Framework\TestCase;

/**
 * The bounded JSON-LD vocabulary normalization the inbox applies before any
 * activity handling. Every accepted form here is one real peers emit; anything
 * outside the fixed vocabulary stays unresolved and fails closed downstream.
 */
final class ActivityStreamsTest extends TestCase
{
	public function testBareTypeNamesResolveToThemselves(): void
	{
		self::assertSame('Note', ActivityStreams::typeName('Note'));
		self::assertSame('Create', ActivityStreams::typeName('Create'));
	}

	public function testCompactAsPrefixResolvesToTheLocalName(): void
	{
		self::assertSame('Note', ActivityStreams::typeName('as:Note'));
		self::assertSame('Public', ActivityStreams::typeName('as:Public'));
	}

	public function testMastodonNamespacePrefixResolvesForEmoji(): void
	{
		self::assertSame('Emoji', ActivityStreams::typeName('toot:Emoji'));
	}

	public function testActivityStreamsIrisResolveToTheLocalName(): void
	{
		self::assertSame(
			'Note',
			ActivityStreams::typeName('https://www.w3.org/ns/activitystreams#Note'),
		);
		self::assertSame(
			'Announce',
			ActivityStreams::typeName('http://www.w3.org/ns/activitystreams#Announce'),
		);
		self::assertSame(
			'Video',
			ActivityStreams::typeName('http://activitystreams.org/ns/activitystreams#Video'),
		);
	}

	public function testForeignIrisAndUnknownPrefixesDoNotResolve(): void
	{
		// A type IRI outside the ActivityStreams namespaces is not a type we
		// know; it must not be silently truncated into a known name.
		self::assertSame(
			'https://example.com/ns#Follow',
			ActivityStreams::typeName('https://example.com/ns#Follow'),
		);
		self::assertSame('schema:Article', ActivityStreams::typeName('schema:Article'));
	}

	public function testTypeListsYieldEveryCandidateInOrder(): void
	{
		self::assertSame(
			['Article', 'Video', 'Note'],
			ActivityStreams::typeNames(['Article', 'as:Video', 'https://www.w3.org/ns/activitystreams#Note']),
		);
	}

	public function testNonStringAndEmptyTypesHaveNoNames(): void
	{
		self::assertSame([], ActivityStreams::typeNames(null));
		self::assertSame([], ActivityStreams::typeNames(42));
		self::assertSame([], ActivityStreams::typeNames([]));
		self::assertSame([], ActivityStreams::typeNames(['', '  ']));
	}

	public function testActivityTypePicksTheFirstSupportedCandidate(): void
	{
		self::assertSame('Create', ActivityStreams::activityType('Create'));
		self::assertSame('Create', ActivityStreams::activityType('as:Create'));
		self::assertSame(
			'Announce',
			ActivityStreams::activityType('https://www.w3.org/ns/activitystreams#Announce'),
		);
		self::assertSame('Create', ActivityStreams::activityType(['Unknown', 'Create']));
		self::assertSame('Like', ActivityStreams::activityType(['Like', 'Create']));
	}

	public function testActivityTypeRefusesObjectTypesAndUnknownTypes(): void
	{
		self::assertNull(ActivityStreams::activityType('Note'));
		self::assertNull(ActivityStreams::activityType('Question'));
		self::assertNull(ActivityStreams::activityType('https://example.com/ns#Follow'));
		self::assertNull(ActivityStreams::activityType(null));
		self::assertNull(ActivityStreams::activityType([]));
	}

	public function testReferenceReadsStringsAndIdObjects(): void
	{
		self::assertSame('https://x.test/a', ActivityStreams::reference(' https://x.test/a '));
		self::assertSame('https://x.test/a', ActivityStreams::reference(['id' => 'https://x.test/a']));
		self::assertSame('https://x.test/a', ActivityStreams::reference(['@id' => 'https://x.test/a']));
		self::assertSame(
			'https://x.test/a',
			ActivityStreams::reference(['type' => 'Person', 'id' => 'https://x.test/a']),
		);
	}

	public function testReferenceRejectsEmptyAndListValues(): void
	{
		self::assertNull(ActivityStreams::reference(null));
		self::assertNull(ActivityStreams::reference(''));
		self::assertNull(ActivityStreams::reference('   '));
		self::assertNull(ActivityStreams::reference([]));
		self::assertNull(ActivityStreams::reference(['id' => '']));
		self::assertNull(ActivityStreams::reference(7));
	}

	public function testPublicAliasesResolve(): void
	{
		self::assertTrue(ActivityStreams::isPublic(ActivityStreams::PUBLIC));
		self::assertTrue(ActivityStreams::isPublic('as:Public'));
		self::assertTrue(ActivityStreams::isPublic('Public'));
		self::assertTrue(ActivityStreams::isPublic('http://www.w3.org/ns/activitystreams#Public'));
		self::assertTrue(ActivityStreams::isPublic('http://activitystreams.org/ns/activitystreams#Public'));
		self::assertTrue(ActivityStreams::isPublic(['id' => 'as:Public']));
		self::assertTrue(ActivityStreams::isPublic(['as:Public', 'https://x.test/users/a']));
	}

	public function testForeignPublicIrisAndOrdinaryRecipientsAreNotPublic(): void
	{
		self::assertFalse(ActivityStreams::isPublic('https://example.com/ns#Public'));
		self::assertFalse(ActivityStreams::isPublic('https://x.test/users/a/followers'));
		self::assertFalse(ActivityStreams::isPublic(null));
		self::assertFalse(ActivityStreams::isPublic([]));
	}

	public function testRecipientCanonicalizesPublicAndKeepsOtherIds(): void
	{
		self::assertSame(ActivityStreams::PUBLIC, ActivityStreams::recipient('as:Public'));
		self::assertSame(ActivityStreams::PUBLIC, ActivityStreams::recipient(['id' => 'Public']));
		self::assertSame('https://x.test/users/a', ActivityStreams::recipient('https://x.test/users/a'));
		self::assertSame('https://x.test/users/a', ActivityStreams::recipient(['id' => 'https://x.test/users/a']));
		self::assertNull(ActivityStreams::recipient(null));
		self::assertNull(ActivityStreams::recipient(['type' => 'Collection']));
	}
}
