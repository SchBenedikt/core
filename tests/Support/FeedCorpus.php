<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Federation\FollowState;
use AlohaSocial\Core\Domain\Federation\Mute;
use AlohaSocial\Core\Domain\Federation\PdoBlockRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Domain\Federation\PdoMuteRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\PdoAttachmentRepository;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Post\PdoBoostRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Timeline\PdoFollowedHashtagRepository;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;

use function array_keys;
use function array_slice;
use function array_values;
use function count;
use function min;
use function sprintf;

/**
 * A deterministic feed corpus for benchmarks and budget tests.
 *
 * The generator writes straight through the SQL repositories — the same
 * statements production reads hydrate from — so a seeded database exercises
 * the real indexes, joins and scan budgets instead of a hand-built fixture.
 * Every choice comes from {@see SeededRandom}: the same seed always produces
 * the same corpus, and the summary names the reader, tags and remote object
 * a benchmark should page through.
 *
 * The shape mirrors a small but realistic instance: a handful of local
 * authors, a pool of remote actors on a few domains, outgoing follows, local
 * and remote boosts, replies, attachments, mutes and blocks.
 */
final class FeedCorpus
{
	public const DEFAULT_SEED = 170;

	public const DEFAULT_LOCAL_POSTS = 1_200;

	public const DEFAULT_REMOTE_POSTS = 800;

	public const DEFAULT_REMOTE_ACTORS = 96;

	public const DEFAULT_FOLLOWS = 48;

	public const DEFAULT_LOCAL_BOOSTS = 120;

	private const TAGS = ['devops', 'photos', 'food', 'travel', 'tech'];

	private const REMOTE_DOMAINS = 8;

	/**
	 * @param array<string, mixed> $options
	 */
	public static function seed(Connection $db, ?SeededRandom $random = null, array $options = []): FeedCorpusSummary
	{
		$random ??= new SeededRandom(self::DEFAULT_SEED);
		$localActors = array_values($options['localActors'] ?? ['alice', 'bob', 'carol', 'dave']);
		$localPosts = max(0, (int) ($options['localPosts'] ?? self::DEFAULT_LOCAL_POSTS));
		$remotePosts = max(0, (int) ($options['remotePosts'] ?? self::DEFAULT_REMOTE_POSTS));
		$remoteActors = max(1, (int) ($options['remoteActors'] ?? self::DEFAULT_REMOTE_ACTORS));
		$follows = max(0, (int) ($options['follows'] ?? self::DEFAULT_FOLLOWS));
		$localBoosts = max(0, (int) ($options['localBoosts'] ?? self::DEFAULT_LOCAL_BOOSTS));
		$replyShare = (int) ($options['replyShare'] ?? 20);
		$remoteBoostShare = (int) ($options['remoteBoostShare'] ?? 15);
		$attachmentShare = (int) ($options['attachmentShare'] ?? (($options['mediaHeavy'] ?? false) ? 60 : 15));
		$reader = (string) ($options['reader'] ?? $localActors[0]);
		$base = Time::parse('2026-11-01T00:00:00Z');

		$posts = new PdoPostRepository($db);
		$remote = new PdoRemotePostRepository($db);
		$attachments = new PdoAttachmentRepository($db);
		$boosts = new PdoBoostRepository($db);
		$followsRepo = new PdoFollowingRepository($db);
		$mutes = new PdoMuteRepository($db);
		$blocks = new PdoBlockRepository($db);
		$followedTags = new PdoFollowedHashtagRepository($db);

		$actorIds = [];
		$actorDomains = [];
		for ($index = 0; $index < $remoteActors; ++$index) {
			$domain = $index % self::REMOTE_DOMAINS;
			$actorId = sprintf('https://r%d.example/users/a%d', $domain, $index);
			$actorIds[] = $actorId;
			$actorDomains[$actorId] = $domain;
		}

		// Outgoing follows: the reader follows a bounded slice of the remote
		// pool, which is what scopes the remote half of the home timeline.
		$followed = [];
		for ($index = 0; $index < min($follows, count($actorIds)); ++$index) {
			$actorId = $actorIds[$index];
			$followsRepo->insert(new FollowedActor(
				id: 'follow-' . $index,
				localUserId: $reader,
				actorId: $actorId,
				inboxUrl: $actorId . '/inbox',
				followedAt: $base->modify('-' . ($index + 1) . ' days'),
				state: FollowState::Accepted,
			));
			$followed[$actorId] = true;
		}

		// A few reader-side suppressions so the NOT EXISTS arms of the home
		// query do real work: two blocked remote actors, four muted ones and
		// one muted local author.
		foreach (array_slice($actorIds, -2) as $index => $actorId) {
			$blocks->insert(new Block(
				id: 'block-' . $index,
				localUserId: $reader,
				actorId: $actorId,
				blockedAt: $base,
			));
		}
		foreach (array_slice($actorIds, -6, 4) as $index => $actorId) {
			$mutes->save(new Mute(
				userId: $reader,
				actorId: $actorId,
				notifications: $index % 2 === 0,
				createdAt: $base,
			));
		}
		$mutes->save(new Mute(
			userId: $reader,
			actorId: (string) ($localActors[2] ?? 'carol'),
			notifications: false,
			createdAt: $base,
		));

		// The reader follows the first tags; every tag still appears in the
		// corpus so the followed-tags timeline has real matches.
		$followedTagNames = array_slice(self::TAGS, 0, 2);
		foreach ($followedTagNames as $index => $tag) {
			$followedTags->follow($reader, $tag, $base->modify('-' . ($index + 1) . ' days'));
		}

		$localPostIds = [];
		for ($index = 0; $index < $localPosts; ++$index) {
			$author = $localActors[$random->next(count($localActors))];
			$isReply = $localPostIds !== [] && $random->chance($replyShare);
			$hasTag = $random->chance(70);
			$tag = self::TAGS[$random->next(count(self::TAGS))];
			$content = sprintf(
				'Local post %d by %s%s%s',
				$index,
				$author,
				$hasTag ? ' #' . $tag : '',
				$random->chance(10) ? ' https://example.com/article/' . $index : '',
			);
			$attachmentIds = [];
			if ($random->chance($attachmentShare)) {
				$attachmentIds[] = self::attachment(
					$attachments,
					$author,
					$index,
					$base->modify('-' . $index . ' seconds'),
				);
			}

			$visibility = match (true) {
				$random->chance(8) => Visibility::Unlisted,
				$random->chance(4) => Visibility::Direct,
				default => Visibility::Public,
			};

			$post = new Post(
				id: 'local-' . $index,
				authorId: $author,
				content: $content,
				visibility: $visibility,
				publishedAt: $base->modify('-' . $index . ' seconds'),
				attachmentIds: $attachmentIds,
				inReplyToId: $isReply ? $localPostIds[$random->next(count($localPostIds))] : null,
				recipientIds: $visibility === Visibility::Direct ? [$reader] : [],
			);
			$posts->insert($post);
			$localPostIds[] = $post->id;
		}

		foreach (array_slice($localPostIds, 0, min($localBoosts, count($localPostIds))) as $index => $postId) {
			$booster = $localActors[$random->next(count($localActors))];
			$boosts->insert(new Boost(
				id: 'boost-' . $index,
				userId: $booster,
				postId: $postId,
				createdAt: $base->modify('-' . ($index * 7) . ' seconds'),
			));
		}

		$remoteObjectId = null;
		for ($index = 0; $index < $remotePosts; ++$index) {
			$actorId = $actorIds[$random->next(count($actorIds))];
			$domain = $actorDomains[$actorId];
			$objectId = sprintf('https://r%d.example/notes/%d', $domain, $index);
			$kind = $random->chance($remoteBoostShare) ? RemotePostKind::Boost : RemotePostKind::Post;
			$hasTag = $random->chance(60);
			$tag = self::TAGS[$random->next(count(self::TAGS))];

			$remote->insert(new RemotePost(
				activityId: sprintf('https://r%d.example/activities/%d', $domain, $index),
				objectId: $kind === RemotePostKind::Boost
					? sprintf('https://r%d.example/boosts/%d', $domain, $index)
					: $objectId,
				objectAuthorId: $kind === RemotePostKind::Boost ? $actorIds[$random->next(count($actorIds))] : $actorId,
				actorId: $actorId,
				kind: $kind,
				content: sprintf(
					'Remote post %d%s%s',
					$index,
					$hasTag ? ' #' . $tag : '',
					$random->chance(10) ? ' https://example.com/shared/' . $index : '',
				),
				contentWarning: $random->chance(5) ? 'spoiler ' . $index : null,
				publishedAt: $base->modify('-' . ($index * 3 + $random->next(3)) . ' seconds'),
				inReplyToId: $random->chance($replyShare) && $index > 0
					? sprintf('https://r%d.example/notes/%d', $domain, $random->next($index))
					: null,
			));

			// A readable detail page needs a followed, unblocked actor.
			if ($remoteObjectId === null && $kind === RemotePostKind::Post && isset($followed[$actorId])) {
				$remoteObjectId = $objectId;
			}
		}

		return new FeedCorpusSummary(
			reader: $reader,
			localActors: $localActors,
			remoteActors: $actorIds,
			followedActors: array_keys($followed),
			followedTags: $followedTagNames,
			localPosts: $localPosts,
			remotePosts: $remotePosts,
			localBoosts: min($localBoosts, count($localPostIds)),
			seed: $random->seed(),
			remotePostObjectId: $remoteObjectId,
		);
	}

	private static function attachment(
		PdoAttachmentRepository $attachments,
		string $ownerId,
		int $index,
		DateTimeImmutable $createdAt,
	): string {
		$id = 'att-' . $index;
		$attachments->insert(new Attachment(
			id: $id,
			ownerId: $ownerId,
			storageKey: 'seeded/' . $id . '.png',
			thumbnailKey: 'seeded/' . $id . '-thumb.png',
			mimeType: 'image/png',
			width: 800 + ($index % 7) * 40,
			height: 600 + ($index % 5) * 60,
			byteSize: 20_000 + $index,
			altText: $index % 3 === 0 ? 'Seeded image ' . $index : null,
			createdAt: $createdAt,
			sourceUrl: 'https://seeded.example/media/' . $id . '.png',
		));

		return $id;
	}
}

/**
 * What a seeded corpus contains, so a benchmark or test does not have to
 * re-derive actor ids, tags or a readable remote object.
 */
final readonly class FeedCorpusSummary
{
	/**
	 * @param list<string> $localActors
	 * @param list<string> $remoteActors
	 * @param list<string> $followedActors
	 * @param list<string> $followedTags
	 */
	public function __construct(
		public string $reader,
		public array $localActors,
		public array $remoteActors,
		public array $followedActors,
		public array $followedTags,
		public int $localPosts,
		public int $remotePosts,
		public int $localBoosts,
		public int $seed,
		public ?string $remotePostObjectId,
	) {
	}
}
