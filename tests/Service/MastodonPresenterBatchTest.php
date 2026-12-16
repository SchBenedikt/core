<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaProcessingState;
use AlohaSocial\Core\Domain\LinkCard\InMemoryLinkCardRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkCard;
use AlohaSocial\Core\Domain\Media\RemoteMediaSource;
use AlohaSocial\Core\Domain\Emoji\CustomEmoji;
use AlohaSocial\Core\Domain\Emoji\EmojiCatalog;
use AlohaSocial\Core\Domain\Emoji\InMemoryEmojiCatalog;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Domain\Federation\BatchLocalActorProfiles;
use AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\QuoteState;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\LinkCard\LinkCardService;
use AlohaSocial\Core\Service\Mastodon\MastodonPresenter;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use AlohaSocial\Core\Platform\Image\GdImageProcessor;
use PHPUnit\Framework\TestCase;

/**
 * statuses() must present a page's media, parents, accounts and pins in
 * bounded batches instead of re-resolving them per entry through the
 * singular projection. The attachment counter pins the media half: three
 * posts with one attachment each cost at most the page-level lookups of
 * MediaService::presentPosts(), never one findMany per post.
 */
final class MastodonPresenterBatchTest extends TestCase
{
	public function testStatusesPreloadsPageAttachmentsParentsAccountsAndPins(): void
	{
		$clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$config = new ArrayConfig([
			InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://social.example',
				'instance.name' => 'Aloha Social',
			],
		]);
		$inner = new InMemoryAttachmentRepository();
		$attachments = new CountingAttachmentRepository($inner);
		$posts = new InMemoryPostRepository();
		$media = new MediaService(
			attachments: $attachments,
			posts: $posts,
			blobs: new InMemoryBlobStore(),
			images: new GdImageProcessor(),
			config: $config,
			clock: $clock,
			ids: new RandomIdGenerator(),
		);
		$presenter = new MastodonPresenter(
			new InstanceInfo($config),
			new ActivityFactory($config),
			media: $media,
			posts: $posts,
		);

		$now = Time::parse('2026-11-11T10:00:00Z');
		$page = [];
		foreach (['p1', 'p2', 'p3'] as $index => $postId) {
			$inner->insert(new Attachment(
				id: 'att-' . ($index + 1),
				ownerId: $index === 2 ? 'bob' : 'alice',
				storageKey: 'media/att-' . ($index + 1) . '/original.png',
				thumbnailKey: 'media/att-' . ($index + 1) . '/thumbnail.png',
				mimeType: 'image/png',
				width: 1,
				height: 1,
				byteSize: 8,
				altText: null,
				createdAt: $now,
			));
			$post = new Post(
				id: $postId,
				authorId: $index === 2 ? 'bob' : 'alice',
				content: 'post ' . $postId,
				visibility: Visibility::Public,
				publishedAt: $now,
				attachmentIds: ['att-' . ($index + 1)],
				inReplyToId: $index === 2 ? 'p1' : null,
			);
			$posts->insert($post);
			$page[] = $post;
		}

		$attachments->resetCounts();
		$statuses = $presenter->statuses($page);

		self::assertCount(3, $statuses);
		foreach ($statuses as $index => $status) {
			self::assertCount(1, $status['media_attachments'], 'post ' . $page[$index]->id . ' keeps its attachment');
			self::assertSame('att-' . ($index + 1), $status['media_attachments'][0]['id']);
		}
		self::assertSame('alice', $statuses[2]['in_reply_to_account_id'], 'the reply parent author resolves from the batched preload');
		self::assertSame(0, $attachments->findCalls, 'statuses() must not resolve attachments one by one');
		self::assertGreaterThanOrEqual(1, $attachments->findManyCalls, 'statuses() must batch-load the page attachments');
		self::assertLessThanOrEqual(2, $attachments->findManyCalls, 'statuses() must not pay one attachment lookup per post (presentPosts batches cards + media)');
	}

	/**
	 * @return array{presenter: MastodonPresenter, attachments: CountingAttachmentRepository, inner: InMemoryAttachmentRepository, posts: InMemoryPostRepository, cards: InMemoryLinkCardRepository}
	 */
	private function batchWorld(): array
	{
		$clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$config = new ArrayConfig([
			InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://social.example',
				'instance.name' => 'Aloha Social',
			],
		]);
		$inner = new InMemoryAttachmentRepository();
		$attachments = new CountingAttachmentRepository($inner);
		$posts = new InMemoryPostRepository();
		$cards = new InMemoryLinkCardRepository();
		$linkCards = new LinkCardService(
			$cards,
			new InMemoryJobQueue($clock, new SequenceIdGenerator()),
			$config,
		);
		$media = new MediaService(
			attachments: $attachments,
			posts: $posts,
			blobs: new InMemoryBlobStore(),
			images: new GdImageProcessor(),
			config: $config,
			clock: $clock,
			ids: new RandomIdGenerator(),
			linkCards: $linkCards,
		);
		$presenter = new MastodonPresenter(
			new InstanceInfo($config),
			new ActivityFactory($config),
			media: $media,
			posts: $posts,
			linkCards: $linkCards,
		);

		return [
			'presenter' => $presenter,
			'attachments' => $attachments,
			'inner' => $inner,
			'posts' => $posts,
			'cards' => $cards,
		];
	}

	private function attachment(string $id, string $ownerId, DateTimeImmutable $now): Attachment
	{
		return new Attachment(
			id: $id,
			ownerId: $ownerId,
			storageKey: 'media/' . $id . '/original.png',
			thumbnailKey: 'media/' . $id . '/thumbnail.png',
			mimeType: 'image/png',
			width: 1,
			height: 1,
			byteSize: 8,
			altText: null,
			createdAt: $now,
		);
	}

	public function testStatusesLoadsLinkCardImagesInBatch(): void
	{
		['presenter' => $presenter, 'attachments' => $attachments, 'inner' => $inner, 'posts' => $posts, 'cards' => $cards] = $this->batchWorld();
		$now = Time::parse('2026-11-11T10:00:00Z');
		$inner->insert($this->attachment('card-att', 'alice', $now));
		$cards->put(new LinkCard(
			postId: 'p1',
			revision: 1,
			url: 'https://example.com/a',
			fetchedAt: $now,
			title: 'A title',
			imageAttachmentId: 'card-att',
		));
		$post = new Post(
			id: 'p1',
			authorId: 'alice',
			content: 'see https://example.com/a',
			visibility: Visibility::Public,
			publishedAt: $now,
		);
		$posts->insert($post);

		$attachments->resetCounts();
		$statuses = $presenter->statuses([$post]);

		self::assertCount(1, $statuses);
		self::assertNotNull($statuses[0]['card']['image'] ?? null, 'the card image must come from the batched preload');
		self::assertSame(0, $attachments->findCalls, 'statuses() must not resolve card images one by one');
	}

	public function testQuoteCycleTerminatesAtTheDepthBound(): void
	{
		['presenter' => $presenter, 'posts' => $posts] = $this->batchWorld();
		$now = Time::parse('2026-11-11T10:00:00Z');
		$config = new ArrayConfig([
			InstanceInfo::CONFIG_APP => ['instance.url' => 'https://social.example'],
		]);
		$activities = new ActivityFactory($config);
		$a = new Post(
			id: 'pa',
			authorId: 'alice',
			content: 'a quotes b',
			visibility: Visibility::Public,
			publishedAt: $now,
			quotedObjectId: $activities->noteIdFor('pb'),
			quoteState: QuoteState::Accepted,
		);
		$b = new Post(
			id: 'pb',
			authorId: 'bob',
			content: 'b quotes a',
			visibility: Visibility::Public,
			publishedAt: $now,
			quotedObjectId: $activities->noteIdFor('pa'),
			quoteState: QuoteState::Accepted,
		);
		$posts->insert($a);
		$posts->insert($b);

		// Without the depth bound this recurses forever (a quotes b quotes
		// a ...); the presentation must stop at the same bound the remote
		// quote path uses.
		$statuses = $presenter->statuses([$a]);
		self::assertCount(1, $statuses);
		$level1 = $statuses[0]['quote']['quoted_status'] ?? null;
		self::assertNotNull($level1, 'the first quote level embeds');
		$level2 = $level1['quote']['quoted_status'] ?? null;
		self::assertNotNull($level2, 'the second quote level embeds');
		self::assertNull($level2['quote'], 'nesting stops at the depth bound so cycles terminate');

		$singular = $presenter->status($a);
		self::assertNull($singular['quote']['quoted_status']['quote']['quoted_status']['quote']);
	}

	public function testStatusesProjectsMentionAccountsOncePerUser(): void
	{
		$profiles = new CountingProfileProvider(new InMemoryLocalActorProfileProvider());
		$clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$config = new ArrayConfig([
			InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://social.example',
				'instance.name' => 'Aloha Social',
			],
		]);
		$posts = new InMemoryPostRepository();
		$presenter = new MastodonPresenter(
			new InstanceInfo($config),
			new ActivityFactory($config),
			posts: $posts,
			profiles: $profiles,
		);
		$now = Time::parse('2026-11-11T10:00:00Z');
		$page = [];
		foreach ([['bob', 'carol'], ['bob', 'carol'], ['bob']] as $index => $recipients) {
			$post = new Post(
				id: 'pm' . $index,
				authorId: 'alice',
				content: 'direct note',
				visibility: Visibility::Direct,
				publishedAt: $now,
				recipientIds: $recipients,
			);
			$posts->insert($post);
			$page[] = $post;
		}

		$profiles->resetCounts();
		$statuses = $presenter->statuses($page);

		self::assertSame('bob', $statuses[0]['mentions'][0]['id']);
		self::assertSame('carol', $statuses[0]['mentions'][1]['id']);
		self::assertSame('bob', $statuses[2]['mentions'][0]['id']);
		// Authors and mention recipients resolve once per unique user:
		// alice (author) + bob + carol, instead of per status/mention.
		self::assertSame(3, $profiles->calls);
	}

	public function testRemoteStatusesProjectsAccountsOncePerUniqueActor(): void
	{
		$profiles = new CountingProfileProvider(new InMemoryLocalActorProfileProvider());
		$config = new ArrayConfig([
			InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://social.example',
				'instance.name' => 'Aloha Social',
			],
		]);
		$presenter = new MastodonPresenter(
			new InstanceInfo($config),
			new ActivityFactory($config),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
			profiles: $profiles,
		);
		$now = Time::parse('2026-11-11T10:00:00Z');
		$mention = '<a href="https://social.example/@bob" class="mention">@bob</a>';
		$page = [];
		for ($index = 0; $index < 3; ++$index) {
			$page[] = new RemotePost(
				activityId: 'https://remote.example/activities/r' . $index,
				objectId: 'https://remote.example/notes/r' . $index,
				actorId: 'https://remote.example/users/alice-remote',
				kind: RemotePostKind::Post,
				content: 'hello ' . $mention,
				contentWarning: null,
				publishedAt: $now,
				objectAuthorId: 'alice',
				audience: Visibility::Public,
			);
		}

		$profiles->resetCounts();
		$statuses = array_values($presenter->remoteStatuses($page));

		self::assertCount(3, $statuses);
		self::assertSame('alice', $statuses[0]['account']['id']);
		self::assertSame('bob', $statuses[0]['mentions'][0]['id']);
		self::assertSame('bob', $statuses[2]['mentions'][0]['id']);
		// One author projection + one mention projection for the page,
		// instead of one per status and per mention occurrence.
		self::assertSame(2, $profiles->calls);
	}

	public function testStatusesLoadsEmojiCatalogOncePerPage(): void
	{
		$catalog = new CountingEmojiCatalog(new InMemoryEmojiCatalog());
		$catalog->inner()->put(new CustomEmoji('wave', null, true, 'att-1'));
		$config = new ArrayConfig([
			InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://social.example',
				'instance.name' => 'Aloha Social',
			],
		]);
		$posts = new InMemoryPostRepository();
		$presenter = new MastodonPresenter(
			new InstanceInfo($config),
			new ActivityFactory($config),
			posts: $posts,
			emojis: new \AlohaSocial\Core\Service\EmojiService($config, $catalog),
		);
		$now = Time::parse('2026-11-11T10:00:00Z');
		$page = [];
		for ($index = 0; $index < 3; ++$index) {
			$post = new Post(
				id: 'pe' . $index,
				authorId: 'alice',
				content: 'wave :wave: twice :wave:',
				visibility: Visibility::Public,
				publishedAt: $now,
			);
			$posts->insert($post);
			$page[] = $post;
		}

		$catalog->resetCounts();
		$statuses = $presenter->statuses($page);

		self::assertSame('wave', $statuses[0]['emojis'][0]['shortcode']);
		self::assertSame(0, $catalog->findCalls, 'statuses() must not probe the emoji catalog per token');
		self::assertSame(1, $catalog->allCalls, 'statuses() must load the emoji catalog once for the page');
	}

	public function testStatusesLoadsProfilesInOneBatchWhenProviderSupportsIt(): void
	{
		$inner = new InMemoryLocalActorProfileProvider();
		$now = Time::parse('2026-11-11T10:00:00Z');
		$inner->put(new LocalActorProfile(
			userId: 'alice',
			displayName: 'Alice A.',
			summary: '',
			avatarUrl: null,
			headerUrl: null,
			attachmentUrls: [],
			fields: [],
			locked: false,
			hideCollections: false,
			updatedAt: $now,
			createdAt: $now,
		));
		$profiles = new CountingBatchProfileProvider($inner);
		$config = new ArrayConfig([
			InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://social.example',
				'instance.name' => 'Aloha Social',
			],
		]);
		$posts = new InMemoryPostRepository();
		$presenter = new MastodonPresenter(
			new InstanceInfo($config),
			new ActivityFactory($config),
			posts: $posts,
			profiles: $profiles,
		);
		$page = [];
		foreach ([['p1', 'alice'], ['p2', 'alice'], ['p3', 'bob']] as [$postId, $authorId]) {
			$post = new Post(
				id: $postId,
				authorId: $authorId,
				content: 'post ' . $postId,
				visibility: Visibility::Public,
				publishedAt: $now,
			);
			$posts->insert($post);
			$page[] = $post;
		}

		$profiles->resetCounts();
		$statuses = $presenter->statuses($page);

		self::assertSame('Alice A.', $statuses[0]['account']['display_name']);
		self::assertSame('bob', $statuses[2]['account']['display_name']);
		self::assertSame(0, $profiles->profileCalls, 'statuses() must not resolve profiles per author when the provider batches');
		self::assertSame(1, $profiles->batchCalls, 'statuses() must load the page profiles in one batch');
	}

	public function testBoostStatusesMatchesSingularBoostStatus(): void
	{
		['presenter' => $presenter, 'posts' => $posts] = $this->batchWorld();
		$now = Time::parse('2026-11-11T10:00:00Z');
		$post = new Post(
			id: 'p1',
			authorId: 'alice',
			content: 'boost me',
			visibility: Visibility::Public,
			publishedAt: $now,
		);
		$posts->insert($post);
		$boost = new Boost('boost-1', 'bob', 'p1', $now);

		$batched = $presenter->boostStatuses([[$boost, $post]], 'carol');

		self::assertSame(
			$presenter->boostStatus($boost, $post, 'carol'),
			$batched['boost-1'] ?? null,
			'the batched boost projection must equal the singular one',
		);
	}
}

/** @internal Delegating attachment repository that counts singular vs batch lookups. */
final class CountingAttachmentRepository implements AttachmentRepository
{
	public int $findCalls = 0;

	public int $findManyCalls = 0;

	public function __construct(private readonly InMemoryAttachmentRepository $inner)
	{
	}

	public function resetCounts(): void
	{
		$this->findCalls = 0;
		$this->findManyCalls = 0;
	}

	public function insert(Attachment $attachment): void
	{
		$this->inner->insert($attachment);
	}

	public function find(string $id): ?Attachment
	{
		++$this->findCalls;

		return $this->inner->find($id);
	}

	public function updateAltText(string $id, ?string $altText): void
	{
		$this->inner->updateAltText($id, $altText);
	}

	public function updateFocus(string $id, ?float $focusX, ?float $focusY): void
	{
		$this->inner->updateFocus($id, $focusX, $focusY);
	}

	public function updateProcessing(string $id, MediaProcessingState $state, ?string $error, int $attempts): void
	{
		$this->inner->updateProcessing($id, $state, $error, $attempts);
	}

	public function updateThumbnailKey(string $id, string $thumbnailKey): void
	{
		$this->inner->updateThumbnailKey($id, $thumbnailKey);
	}

	public function updateCaptions(string $id, ?string $captionsKey, ?string $captionLanguage): void
	{
		$this->inner->updateCaptions($id, $captionsKey, $captionLanguage);
	}

	public function videoBytesForOwner(string $ownerId): int
	{
		return $this->inner->videoBytesForOwner($ownerId);
	}

	public function findBySourceUrl(string $sourceUrl): ?Attachment
	{
		return $this->inner->findBySourceUrl($sourceUrl);
	}

	public function update(Attachment $attachment): void
	{
		$this->inner->update($attachment);
	}

	public function recordRemoteSource(string $sourceUrl, ?string $etag, ?string $lastModified, string $fingerprint): void
	{
		$this->inner->recordRemoteSource($sourceUrl, $etag, $lastModified, $fingerprint);
	}

	public function remoteSourceFor(string $sourceUrl): ?RemoteMediaSource
	{
		return $this->inner->remoteSourceFor($sourceUrl);
	}

	public function delete(string $id): void
	{
		$this->inner->delete($id);
	}

	public function unattachedBefore(DateTimeImmutable $before, int $limit): array
	{
		return $this->inner->unattachedBefore($before, $limit);
	}

	public function countUnattachedBefore(DateTimeImmutable $before): int
	{
		return $this->inner->countUnattachedBefore($before);
	}

	public function deleteIfUnattached(string $id): bool
	{
		return $this->inner->deleteIfUnattached($id);
	}

	public function count(): int
	{
		return $this->inner->count();
	}

	public function findMany(array $ids): array
	{
		++$this->findManyCalls;

		return $this->inner->findMany($ids);
	}
}

/** @internal Profile provider that counts account projections. */
final class CountingProfileProvider implements LocalActorProfileProvider
{
	public int $calls = 0;

	public function __construct(private readonly InMemoryLocalActorProfileProvider $inner)
	{
	}

	public function resetCounts(): void
	{
		$this->calls = 0;
	}

	public function profile(string $userId): ?LocalActorProfile
	{
		++$this->calls;

		return $this->inner->profile($userId);
	}
}

/** @internal Batch-capable profile provider that counts singular vs batch profile reads. */
final class CountingBatchProfileProvider implements LocalActorProfileProvider, BatchLocalActorProfiles
{
	public int $profileCalls = 0;

	public int $batchCalls = 0;

	public function __construct(private readonly InMemoryLocalActorProfileProvider $inner)
	{
	}

	public function resetCounts(): void
	{
		$this->profileCalls = 0;
		$this->batchCalls = 0;
	}

	public function profile(string $userId): ?LocalActorProfile
	{
		++$this->profileCalls;

		return $this->inner->profile($userId);
	}

	public function profilesForUsers(array $userIds): array
	{
		++$this->batchCalls;

		return $this->inner->profilesForUsers($userIds);
	}
}

/** @internal Emoji catalog that counts singular finds vs whole-catalog loads. */
final class CountingEmojiCatalog implements EmojiCatalog
{
	public int $findCalls = 0;

	public int $allCalls = 0;

	public function __construct(private readonly InMemoryEmojiCatalog $inner)
	{
	}

	public function inner(): InMemoryEmojiCatalog
	{
		return $this->inner;
	}

	public function resetCounts(): void
	{
		$this->findCalls = 0;
		$this->allCalls = 0;
	}

	public function all(): array
	{
		++$this->allCalls;

		return $this->inner->all();
	}

	public function find(string $shortcode): ?CustomEmoji
	{
		++$this->findCalls;

		return $this->inner->find($shortcode);
	}
}
