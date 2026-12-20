<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Protocol;

use AlohaSocial\Core\Domain\Emoji\CustomEmoji;
use AlohaSocial\Core\Domain\Emoji\InMemoryEmojiCatalog;
use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\RemotePoll;
use AlohaSocial\Core\Domain\Federation\RemotePollOption;
use AlohaSocial\Core\Domain\Media\AttachmentPresenter;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Service\EmojiService;
use AlohaSocial\Core\Support\Time;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActivityFactoryTest extends TestCase
{
	private ActivityFactory $factory;

	protected function setUp(): void
	{
		$this->factory = new ActivityFactory(new ArrayConfig([
			'social' => ['instance.url' => 'https://social.example/'],
		]));
	}

	public function testDerivesActorAndKeyIds(): void
	{
		self::assertSame('https://social.example', $this->factory->baseUrl());
		self::assertSame('https://social.example/@alice', $this->factory->actorId('alice'));
		self::assertSame('https://social.example/@alice#main-key', $this->factory->keyId('alice'));
		self::assertSame('https://social.example/@alice/followers', $this->factory->followersId('alice'));
	}

	public function testEncodesAnAccountIdInTheActorUrl(): void
	{
		self::assertSame('https://social.example/@a%2Fb', $this->factory->actorId('a/b'));
	}

	public function testNoteIdsAreStable(): void
	{
		$post = $this->post('p1', Visibility::Public);

		self::assertSame($this->factory->noteId($post), $this->factory->noteId($post));
		self::assertSame('https://social.example/api/v1/posts/p1', $this->factory->noteId($post));
	}

	#[DataProvider('audiences')]
	public function testMapsVisibilityOntoAudience(Visibility $visibility, array $to, array $cc): void
	{
		$activity = $this->factory->createNote($this->post('p1', $visibility));

		self::assertSame($to, $activity['to']);
		self::assertSame($cc, $activity['cc']);
		self::assertSame($to, $activity['object']['to']);
		self::assertSame($cc, $activity['object']['cc']);
	}

	/**
	 * @return iterable<string, array{Visibility, list<string>, list<string>}>
	 */
	public static function audiences(): iterable
	{
		$followers = 'https://social.example/@alice/followers';
		$public = ActivityFactory::PUBLIC_COLLECTION;

		yield 'public' => [Visibility::Public, [$public], [$followers]];
		yield 'unlisted' => [Visibility::Unlisted, [$followers], [$public]];
		yield 'followers' => [Visibility::Followers, [$followers], []];
		yield 'direct' => [Visibility::Direct, [], []];
	}

	public function testBuildsACreateWithANote(): void
	{
		$activity = $this->factory->createNote($this->post('p1', Visibility::Public));

		self::assertSame(ActivityFactory::CONTEXT, $activity['@context']);
		self::assertSame('Create', $activity['type']);
		self::assertSame('https://social.example/@alice', $activity['actor']);
		self::assertSame('https://social.example/api/v1/posts/p1/activity', $activity['id']);
		self::assertSame('2026-11-11T10:00:00Z', $activity['published']);
		self::assertSame('Note', $activity['object']['type']);
		self::assertSame('https://social.example/api/v1/posts/p1', $activity['object']['id']);
		self::assertSame('hello', $activity['object']['content']);
		self::assertSame('text/plain', $activity['object']['mediaType']);
		self::assertFalse($activity['object']['sensitive']);
		self::assertArrayNotHasKey('summary', $activity['object']);
		self::assertArrayNotHasKey('attachment', $activity['object']);
	}

	public function testTheNoteCarriesThePresentedAttachments(): void
	{
		$presenter = new class implements AttachmentPresenter {
			public function presentActivityAttachments(Post $post): array
			{
				return [[
					'type' => 'Image',
					'url' => 'https://social.example/api/v1/media/a1',
					'mediaType' => 'image/png',
				]];
			}

			public function presentActivityVideo(Post $post): ?array
			{
				return null;
			}
		};

		$factory = new ActivityFactory(
			new ArrayConfig(['social' => ['instance.url' => 'https://social.example']]),
			$presenter,
		);

		$activity = $factory->createNote($this->post('p1', Visibility::Public));

		self::assertSame([[
			'type' => 'Image',
			'url' => 'https://social.example/api/v1/media/a1',
			'mediaType' => 'image/png',
		]], $activity['object']['attachment']);
	}

	public function testTheNoteAdvertisesOnlyVerifiedCatalogEmoji(): void
	{
		$catalog = new InMemoryEmojiCatalog();
		$catalog->put(new CustomEmoji('wave', null, true, 'att-1'));
		// A picker-hidden emoji still federates: visibility gates pickers,
		// not rendering.
		$catalog->put(new CustomEmoji('secret', null, false, 'att-2'));

		$factory = new ActivityFactory(
			new ArrayConfig(['social' => ['instance.url' => 'https://social.example']]),
			emojis: new EmojiService(
				new ArrayConfig(['social' => ['instance.url' => 'https://social.example']]),
				$catalog,
			),
		);

		$post = new Post(
			'p1',
			'alice',
			'hi :wave: :secret: :unknown: :wave@remote.example:',
			Visibility::Public,
			Time::parse('2026-11-11T10:00:00Z'),
		);

		$activity = $factory->createNote($post);

		self::assertSame([
			[
				'type' => 'Emoji',
				'name' => ':wave:',
				'icon' => ['type' => 'Image', 'url' => 'https://social.example/api/v1/emoji/wave'],
			],
			[
				'type' => 'Emoji',
				'name' => ':secret:',
				'icon' => ['type' => 'Image', 'url' => 'https://social.example/api/v1/emoji/secret'],
			],
		], $activity['object']['tag']);
	}

	public function testAContentWarningBecomesSensitiveAndSummary(): void
	{
		$activity = $this->factory->createNote($this->post('p1', Visibility::Public, 'spoilers'));

		self::assertTrue($activity['object']['sensitive']);
		self::assertSame('spoilers', $activity['object']['summary']);
	}

	public function testTheNoteCarriesItsLanguageMap(): void
	{
		$activity = $this->factory->createNote($this->post('p1', Visibility::Public, language: 'de'));

		self::assertSame(['de' => 'hello'], $activity['object']['contentMap']);
	}

	public function testBuildsADeleteWithATombstone(): void
	{
		$post = $this->post('p1', Visibility::Public);

		$activity = $this->factory->deleteNote($post, Time::parse('2026-11-11T11:00:00Z'));

		self::assertSame('Delete', $activity['type']);
		self::assertSame('https://social.example/api/v1/posts/p1/delete', $activity['id']);
		self::assertSame('Tombstone', $activity['object']['type']);
		self::assertSame('https://social.example/api/v1/posts/p1', $activity['object']['id']);
		self::assertSame('2026-11-11T11:00:00Z', $activity['published']);
	}

	public function testDirectAudienceNamesTheLocalRecipients(): void
	{
		$activity = $this->factory->createNote($this->post(
			'p1',
			Visibility::Direct,
			recipientIds: ['bob', 'carol'],
		));

		self::assertSame([
			'https://social.example/@bob',
			'https://social.example/@carol',
		], $activity['to']);
		self::assertSame([], $activity['cc']);
		self::assertSame($activity['to'], $activity['object']['to']);
	}

	public function testAReplyCarriesTheParentPostId(): void
	{
		$activity = $this->factory->createNote($this->post(
			'p1',
			Visibility::Public,
			inReplyToId: 'parent',
		));

		self::assertSame('https://social.example/api/v1/posts/parent', $activity['object']['inReplyTo']);
	}

	public function testBlockAndUndoUseTheActorAsObject(): void
	{
		$block = new Block(
			'b1',
			'alice',
			'https://remote.example/users/bob',
			Time::parse('2026-11-11T10:00:00Z'),
		);

		$activity = $this->factory->blockActor($block);
		self::assertSame('Block', $activity['type']);
		self::assertSame('https://social.example/@alice', $activity['actor']);
		self::assertSame('https://remote.example/users/bob', $activity['object']);
		self::assertSame(['https://remote.example/users/bob'], $activity['to']);
		self::assertSame('https://social.example/api/v1/blocks/b1/block', $activity['id']);

		$undo = $this->factory->undoBlock($block);
		self::assertSame('Undo', $undo['type']);
		self::assertSame($activity, $undo['object']);
		self::assertSame('https://social.example/api/v1/blocks/b1/block/undo', $undo['id']);
	}

	public function testTheVideoVariantKeepsTheNoteIdentity(): void
	{
		$factory = new ActivityFactory(
			new ArrayConfig(['social' => ['instance.url' => 'https://social.example']]),
			$this->videoPresenter(),
		);
		$post = $this->post('p1', Visibility::Public);

		$note = $factory->createNote($post);
		$video = $factory->createNote($post, true);

		// The object id, the activity id and the audience are identical: a
		// peer must never see two different objects for one post.
		self::assertSame($note['id'], $video['id']);
		self::assertSame($note['object']['id'], $video['object']['id']);
		self::assertSame($note['to'], $video['to']);
		self::assertSame($note['cc'], $video['cc']);
		self::assertSame($note['object']['attributedTo'], $video['object']['attributedTo']);
		self::assertSame($note['object']['content'], $video['object']['content']);
		self::assertSame($note['object']['attachment'], $video['object']['attachment']);

		$object = $video['object'];
		self::assertSame('Video', $object['type']);
		self::assertSame('text/markdown', $object['mediaType']);
		self::assertSame('hello', $object['name']);
		self::assertSame('PT30S', $object['duration']);
		self::assertSame('2026-11-11T10:00:00Z', $object['updated']);
		self::assertSame(0, $object['views']);
		self::assertSame(1, $object['state']);
		self::assertFalse($object['waitTranscoding']);
		self::assertTrue($object['downloadEnabled']);
		self::assertFalse($object['isLiveBroadcast']);
		self::assertMatchesRegularExpression(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			$object['uuid'],
		);
		self::assertSame([[
			'type' => 'Image',
			'mediaType' => 'image/jpeg',
			'url' => 'https://social.example/api/v1/media/m1/thumbnail',
			'width' => 320,
			'height' => 180,
		]], $object['icon']);
		self::assertSame([
			[
				'type' => 'Link',
				'mediaType' => 'text/html',
				'href' => 'https://social.example/api/v1/posts/p1',
			],
			[
				'type' => 'Link',
				'mediaType' => 'video/mp4',
				'href' => 'https://social.example/api/v1/media/m1',
				'width' => 1280,
				'height' => 720,
				'size' => 4096,
			],
		], $object['url']);
	}

	public function testTheUpdateNoteCarriesTheUpdatedTimestampForPeers(): void
	{
		$post = $this->post('p1', Visibility::Public);
		$at = Time::parse('2026-11-11T11:00:00Z');

		$activity = $this->factory->updateNote($post, $at);

		self::assertSame('2026-11-11T11:00:00Z', $activity['published']);
		self::assertSame('2026-11-11T11:00:00Z', $activity['object']['updated']);
		self::assertArrayNotHasKey('updated', $this->factory->createNote($post)['object']);
	}

	public function testTheVideoUuidIsStableAcrossBuilds(): void
	{
		$factory = new ActivityFactory(
			new ArrayConfig(['social' => ['instance.url' => 'https://social.example']]),
			$this->videoPresenter(),
		);
		$post = $this->post('p1', Visibility::Public);

		$first = $factory->createNote($post, true)['object']['uuid'];
		$second = $factory->updateNote(
			$post,
			Time::parse('2026-11-11T11:00:00Z'),
			true,
		)['object']['uuid'];

		self::assertSame($first, $second);
	}

	public function testTheVideoVariantFallsBackToTheNoteWhenThePostCannotMakeOne(): void
	{
		$presenter = new class implements AttachmentPresenter {
			public function presentActivityAttachments(Post $post): array
			{
				return [];
			}

			public function presentActivityVideo(Post $post): ?array
			{
				return null;
			}
		};
		$factory = new ActivityFactory(
			new ArrayConfig(['social' => ['instance.url' => 'https://social.example']]),
			$presenter,
		);

		$activity = $factory->createNote($this->post('p1', Visibility::Public), true);

		self::assertSame('Note', $activity['object']['type']);
		self::assertSame('text/plain', $activity['object']['mediaType']);
		self::assertArrayNotHasKey('uuid', $activity['object']);
	}

	public function testTheVideoNameFallsBackToTheAltText(): void
	{
		$factory = new ActivityFactory(
			new ArrayConfig(['social' => ['instance.url' => 'https://social.example']]),
			$this->videoPresenter(),
		);
		$post = new Post(
			'p1',
			'alice',
			"\n\n",
			Visibility::Public,
			Time::parse('2026-11-11T10:00:00Z'),
		);

		$object = $factory->createNote($post, true)['object'];

		self::assertSame('A cat', $object['name']);
	}

	public function testAPollPostIsDeliveredAsAQuestion(): void
	{
		$poll = new \AlohaSocial\Core\Domain\Post\Poll(
			options: [
				new \AlohaSocial\Core\Domain\Post\PollOption('Yes', 3),
				new \AlohaSocial\Core\Domain\Post\PollOption('No', 1),
			],
			multiple: false,
			hideTotals: false,
			expiresAt: Time::parse('2026-11-11T11:00:00Z'),
			votesCount: 4,
			votersCount: 3,
		);
		$post = $this->post('p1', Visibility::Public, poll: $poll);

		$activity = $this->factory->createNote($post);

		self::assertSame('Question', $activity['object']['type']);
		self::assertSame('2026-11-11T11:00:00Z', $activity['object']['endTime']);
		self::assertSame(3, $activity['object']['votersCount']);
		self::assertSame([
			['type' => 'Note', 'name' => 'Yes', 'replies' => ['type' => 'Collection', 'totalItems' => 3]],
			['type' => 'Note', 'name' => 'No', 'replies' => ['type' => 'Collection', 'totalItems' => 1]],
		], $activity['object']['oneOf']);
		self::assertArrayNotHasKey('anyOf', $activity['object']);
	}

	public function testAMultipleChoicePollUsesAnyOf(): void
	{
		$poll = new \AlohaSocial\Core\Domain\Post\Poll(
			options: [
				new \AlohaSocial\Core\Domain\Post\PollOption('Tea'),
				new \AlohaSocial\Core\Domain\Post\PollOption('Coffee'),
			],
			multiple: true,
			hideTotals: false,
			expiresAt: Time::parse('2026-11-11T11:00:00Z'),
		);
		$post = $this->post('p1', Visibility::Public, poll: $poll);

		$object = $this->factory->createNote($post)['object'];

		self::assertSame('Question', $object['type']);
		self::assertArrayHasKey('anyOf', $object);
		self::assertArrayNotHasKey('oneOf', $object);
	}

	public function testAPollVoteForAnUnknownOptionIsRefused(): void
	{
		$poll = new RemotePoll(
			objectId: 'https://remote.example/questions/1',
			actorId: 'https://remote.example/users/bob',
			activityId: 'https://remote.example/activities/1',
			title: 'Pick one',
			options: [new RemotePollOption('Yes'), new RemotePollOption('No')],
			multiple: false,
			endsAt: null,
			closedAt: null,
			votersCount: 0,
			updatedAt: Time::parse('2026-11-11T10:00:00Z'),
		);

		$this->expectException(InvalidArgumentException::class);
		$this->factory->pollVote('alice', $poll, 9, Time::parse('2026-11-11T10:00:00Z'));
	}

	public function testRefusesWithoutAnInstanceUrl(): void
	{
		$factory = new ActivityFactory(new ArrayConfig());

		$this->expectException(ConfigurationException::class);

		$factory->actorId('alice');
	}

	public function testRefusesAnInstanceUrlThatIsNotHttp(): void
	{
		$factory = new ActivityFactory(new ArrayConfig([
			'social' => ['instance.url' => 'ftp://social.example'],
		]));

		$this->expectException(ConfigurationException::class);

		$factory->baseUrl();
	}

	private function videoPresenter(): AttachmentPresenter
	{
		return new class implements AttachmentPresenter {
			public function presentActivityAttachments(Post $post): array
			{
				return [[
					'type' => 'Document',
					'mediaType' => 'video/mp4',
					'url' => 'https://social.example/api/v1/media/m1',
				]];
			}

			public function presentActivityVideo(Post $post): ?array
			{
				return [
					'media_type' => 'video/mp4',
					'url' => 'https://social.example/api/v1/media/m1',
					'width' => 1280,
					'height' => 720,
					'size' => 4096,
					'duration_seconds' => 30,
					'icon' => [
						'type' => 'Image',
						'mediaType' => 'image/jpeg',
						'url' => 'https://social.example/api/v1/media/m1/thumbnail',
						'width' => 320,
						'height' => 180,
					],
					'alt' => 'A cat',
				];
			}
		};
	}

	private function post(
		string $id,
		Visibility $visibility,
		?string $contentWarning = null,
		array $recipientIds = [],
		?string $inReplyToId = null,
		?string $language = null,
		?\AlohaSocial\Core\Domain\Post\Poll $poll = null,
	): Post {
		return new Post(
			$id,
			'alice',
			'hello',
			$visibility,
			Time::parse('2026-11-11T10:00:00Z'),
			$contentWarning,
			null,
			[],
			$poll,
			$recipientIds,
			$inReplyToId,
			language: $language,
		);
	}
}
