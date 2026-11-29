<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\HiddenDomain;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryHiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Moderation\AllowsAllModeration;
use AlohaSocial\Core\Domain\Moderation\InMemoryModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationAction;
use AlohaSocial\Core\Domain\Moderation\ModerationActionKind;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\FederatedTrendingService;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\MuteService;
use AlohaSocial\Core\Support\Time;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_filter;
use function array_values;
use function str_starts_with;

final class FederatedTrendingServiceTest extends TestCase
{
	private InMemoryPostRepository $posts;

	private InMemoryRemotePostRepository $remotePosts;

	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->posts = new InMemoryPostRepository();
		$this->remotePosts = new InMemoryRemotePostRepository();
		$this->clock = new FrozenClock(Time::parse('2026-11-14T12:00:00Z'));
	}

	public function testHashtagTrendsCombineLocalAndRemotePublicPosts(): void
	{
		$this->posts->insert($this->post('p1', 'alice', Visibility::Public, '2026-11-14T10:00:00Z', '#fediverse hello'));
		$this->remotePosts->insert($this->remote('a1', 'o1', 'https://remote.example/users/bob', '2026-11-14T11:00:00Z', '#fediverse hi'));

		$result = $this->service()->trends(null, 'hashtags', 20, 0, 604800);

		self::assertSame('hashtags', $result['kind']);
		self::assertSame(604800, $result['window_seconds']);
		self::assertSame(['local', 'remote'], $result['scope']['sources']);
		self::assertSame(1, $result['scope']['local_posts_scanned']);
		self::assertSame(1, $result['scope']['remote_posts_scanned']);
		self::assertFalse($result['scope']['truncated']['local']);
		self::assertFalse($result['scope']['truncated']['remote']);
		self::assertSame(2, $result['sample']['posts']);
		self::assertFalse($result['sample']['sufficient'], 'Two posts is below the sample floor.');

		self::assertSame([
			['hashtag' => 'fediverse', 'uses' => 2, 'accounts' => 2, 'domains' => 2, 'score' => 2],
		], $result['trends']);
	}

	public function testOnlyEnumerablePublicLiveUnsensitisedPostsContribute(): void
	{
		$tag = '#visible';
		$this->posts->insert($this->post('p1', 'alice', Visibility::Public, '2026-11-14T10:00:00Z', $tag));
		$this->posts->insert($this->post('p2', 'alice', Visibility::Unlisted, '2026-11-14T10:01:00Z', $tag));
		$this->posts->insert($this->post('p3', 'alice', Visibility::Followers, '2026-11-14T10:02:00Z', $tag));
		$this->posts->insert($this->post('p4', 'alice', Visibility::Direct, '2026-11-14T10:03:00Z', $tag));
		$this->posts->insert($this->post('p5', 'alice', Visibility::Public, '2026-11-14T10:04:00Z', $tag, warning: 'spoiler'));
		$this->posts->insert($this->post('p6', 'alice', Visibility::Public, '2026-11-10T10:00:00Z', $tag . ' outside the window'));
		$this->posts->insert($this->post('p7', 'alice', Visibility::Public, '2026-11-14T10:05:00Z', $tag . ' deleted'));
		$this->posts->softDelete('p7', Time::parse('2026-11-14T11:00:00Z'));

		// Followers-only and never-verified remote audiences fail closed.
		$this->remotePosts->insert($this->remote('a1', 'o1', 'https://remote.example/u/bob', '2026-11-14T10:06:00Z', $tag, audience: Visibility::Followers));
		$this->remotePosts->insert($this->remote('a2', 'o2', 'https://remote.example/u/bob', '2026-11-14T10:07:00Z', $tag, audience: null));
		$this->remotePosts->insert($this->remote('a3', 'o3', 'https://remote.example/u/bob', '2026-11-14T10:08:00Z', $tag, warning: 'nsfw'));
		$this->remotePosts->insert($this->remote('a4', 'o4', 'https://remote.example/u/bob', '2026-11-14T10:09:00Z', $tag, kind: RemotePostKind::Boost));
		$this->remotePosts->insert($this->remote('a5', 'o5', 'https://remote.example/u/bob', '2026-11-14T10:10:00Z', $tag));
		$this->remotePosts->softDeleteByActivityId('a5', 'https://remote.example/u/bob', Time::parse('2026-11-14T11:30:00Z'));

		$result = $this->service()->trends(null, 'hashtags', 20, 0, 86400);

		self::assertSame(
			[['hashtag' => 'visible', 'uses' => 1, 'accounts' => 1, 'domains' => 1, 'score' => 1]],
			$result['trends'],
		);
		self::assertSame(1, $result['sample']['posts']);
		// Sensitive posts were seen and dropped, which the scope reports.
		self::assertSame(2, $result['scope']['content_warnings_excluded']);
	}

	public function testSpamBurstRanksByDistinctActorsAndCapsDomainWeight(): void
	{
		// One local account spamming is one actor, not ten.
		for ($i = 0; $i < 10; $i++) {
			$this->posts->insert($this->post('spam' . $i, 'alice', Visibility::Public, '2026-11-14T09:00:00Z', '#spam again'));
		}
		// Five actors on one remote domain plus one elsewhere.
		for ($i = 1; $i <= 5; $i++) {
			$this->remotePosts->insert($this->remote(
				'crowd-a' . $i,
				'crowd-o' . $i,
				'https://crowd.example/u/' . $i,
				'2026-11-14T09:30:00Z',
				'#crowd hello',
			));
		}
		$this->remotePosts->insert($this->remote('other-a', 'other-o', 'https://other.example/u/1', '2026-11-14T09:31:00Z', '#crowd hi'));
		$this->posts->insert($this->post('solo', 'bob', Visibility::Public, '2026-11-14T09:32:00Z', '#solo hi'));

		$result = $this->service()->trends(null, 'hashtags', 20, 0, 86400);

		$byTag = [];
		foreach ($result['trends'] as $trend) {
			$byTag[$trend['hashtag']] = $trend;
		}

		// crowd.example contributes at most ACTORS_PER_DOMAIN_CAP actors to the
		// score even though it fields five of them.
		self::assertSame(4, $byTag['crowd']['score']);
		self::assertSame(6, $byTag['crowd']['accounts']);
		self::assertSame(2, $byTag['crowd']['domains']);
		self::assertSame(1, $byTag['spam']['accounts'], 'Ten posts by one actor count once.');
		self::assertSame(10, $byTag['spam']['uses']);

		self::assertSame(['crowd', 'spam', 'solo'], array_column($result['trends'], 'hashtag'));
	}

	public function testDuplicateRemoteDeliveriesAndBoostsDoNotInflate(): void
	{
		// The same object delivered under two activity ids counts once.
		$this->remotePosts->insert($this->remote('a1', 'o1', 'https://remote.example/u/bob', '2026-11-14T10:00:00Z', '#dup hello'));
		$this->remotePosts->insert($this->remote('a2', 'o1', 'https://remote.example/u/bob', '2026-11-14T10:05:00Z', '#dup hello'));
		// A boost of that object is engagement, not a second post.
		$this->remotePosts->insert($this->remote('b1', 'o1', 'https://remote.example/u/carol', '2026-11-14T10:10:00Z', '#dup boosted', kind: RemotePostKind::Boost));
		// A boost of a different object still must not appear at all.
		$this->remotePosts->insert($this->remote('b2', 'o2', 'https://remote.example/u/carol', '2026-11-14T10:11:00Z', '#boostonly hi', kind: RemotePostKind::Boost));

		$result = $this->service()->trends(null, 'hashtags', 20, 0, 86400);

		$byTag = [];
		foreach ($result['trends'] as $trend) {
			$byTag[$trend['hashtag']] = $trend;
		}

		self::assertSame(1, $byTag['dup']['uses']);
		self::assertSame(1, $byTag['dup']['accounts']);
		self::assertArrayNotHasKey('boostonly', $byTag);
	}

	public function testViewerBlocksMutesAndHiddenDomainsAreExcluded(): void
	{
		$blocked = 'https://remote.example/u/bad';
		$muted = 'https://remote.example/u/shy';
		$hidden = 'https://hidden.example/u/quiet';
		$this->remotePosts->insert($this->remote('a1', 'o1', $blocked, '2026-11-14T10:00:00Z', '#blockedtag hi'));
		$this->remotePosts->insert($this->remote('a2', 'o2', $muted, '2026-11-14T10:01:00Z', '#mutedtag hi'));
		$this->remotePosts->insert($this->remote('a3', 'o3', $hidden, '2026-11-14T10:02:00Z', '#hiddentag hi'));
		$this->remotePosts->insert($this->remote('a4', 'o4', 'https://remote.example/u/good', '2026-11-14T10:03:00Z', '#goodtag hi'));

		$blocks = new InMemoryBlockRepository();
		$blocks->insert(new Block('b1', 'carol', $blocked, Time::parse('2026-11-14T09:00:00Z')));
		$hiddenDomains = new InMemoryHiddenDomainRepository();
		$hiddenDomains->save(new HiddenDomain('carol', 'hidden.example', Time::parse('2026-11-14T09:00:00Z')));
		$mutes = new MuteService(new InMemoryMuteRepository(), $this->clock);
		$mutes->mute('carol', $muted);

		// The block list maps remote actor URLs back only for local accounts;
		// the raw actor id is what a remote post carries, so both are excluded.
		$service = new FederatedTrendingService(
			$this->posts,
			$this->remotePosts,
			$this->clock,
			new AllowsAllModeration(),
			$hiddenDomains,
			null,
			$mutes,
			$blocks,
		);

		$viewer = $service->trends('carol', 'hashtags', 20, 0, 86400);
		$anonymous = $service->trends(null, 'hashtags', 20, 0, 86400);

		$viewerTags = array_column($viewer['trends'], 'hashtag');
		$anonymousTags = array_column($anonymous['trends'], 'hashtag');

		self::assertSame(['goodtag'], $viewerTags);
		foreach (['blockedtag', 'mutedtag', 'hiddentag', 'goodtag'] as $tag) {
			self::assertContains($tag, $anonymousTags);
		}
	}

	public function testModerationPolicyExcludesRestrictedActorsAndDomains(): void
	{
		$actions = new InMemoryModerationActionRepository();
		$now = Time::parse('2026-11-14T09:00:00Z');
		$actions->insert(new ModerationAction(
			'm1',
			ModerationActionKind::SuspendActor,
			'https://remote.example/u/bad',
			null,
			'admin',
			null,
			$now,
		));
		$actions->insert(new ModerationAction(
			'm2',
			ModerationActionKind::BlockDomain,
			'spam.example',
			null,
			'admin',
			null,
			$now,
		));

		$this->posts->insert($this->post('p1', 'https://remote.example/u/bad', Visibility::Public, '2026-11-14T10:00:00Z', '#suspended hi'));
		$this->posts->insert($this->post('p2', 'https://spam.example/u/bot', Visibility::Public, '2026-11-14T10:01:00Z', '#domainblock hi'));
		$this->posts->insert($this->post('p3', 'bob', Visibility::Public, '2026-11-14T10:02:00Z', '#allowed hi'));

		$policy = new StoredModerationPolicy($actions);
		$service = new FederatedTrendingService($this->posts, $this->remotePosts, $this->clock, $policy);

		$result = $service->trends(null, 'hashtags', 20, 0, 86400);

		self::assertSame(['allowed'], array_column($result['trends'], 'hashtag'));
	}

	public function testLanguageFilterKeepsOnlyMatchingPrimarySubtag(): void
	{
		$this->posts->insert($this->post('p1', 'alice', Visibility::Public, '2026-11-14T10:00:00Z', '#ingles hello', language: 'en'));
		$this->posts->insert($this->post('p2', 'bob', Visibility::Public, '2026-11-14T10:01:00Z', '#portugues olá', language: 'pt-BR'));
		$this->posts->insert($this->post('p3', 'carol', Visibility::Public, '2026-11-14T10:02:00Z', '#sem tag'));
		$this->remotePosts->insert($this->remote(
			'a1', 'o1', 'https://remote.example/u/d', '2026-11-14T10:03:00Z', '#remoto hola',
			language: 'es',
		));

		$result = $this->service()->trends(null, 'hashtags', 20, 0, 86400, language: 'PT');

		self::assertSame(['portugues'], array_column($result['trends'], 'hashtag'));
	}

	public function testInvalidLanguageAndKindAreRejected(): void
	{
		$service = $this->service();

		$this->expectException(InvalidArgumentException::class);
		$service->trends(null, 'hashtags', 20, 0, 86400, language: 'not a language!');
	}

	public function testUnknownKindIsRejected(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->service()->trends(null, 'emojis', 20, 0, 86400);
	}

	public function testLinksKindRanksSharedUrlsAndHonoursLinkModeration(): void
	{
		$hot = 'https://example.com/hot';
		$blocked = 'https://spam.example/x';
		$this->posts->insert($this->post('p1', 'alice', Visibility::Public, '2026-11-14T10:00:00Z', 'see ' . $hot));
		$this->posts->insert($this->post('p2', 'bob', Visibility::Public, '2026-11-14T10:01:00Z', 'again ' . $hot));
		$this->posts->insert($this->post('p3', 'carol', Visibility::Public, '2026-11-14T10:02:00Z', 'spam ' . $blocked));
		$this->remotePosts->insert($this->remote('a1', 'o1', 'https://remote.example/u/d', '2026-11-14T10:03:00Z', 'remote ' . $hot));

		$actions = new InMemoryModerationActionRepository();
		$actions->insert(new ModerationAction(
			'm1',
			ModerationActionKind::BlockDomain,
			'spam.example',
			null,
			'admin',
			null,
			Time::parse('2026-11-14T09:00:00Z'),
		));

		$service = new FederatedTrendingService(
			$this->posts,
			$this->remotePosts,
			$this->clock,
			new StoredModerationPolicy($actions),
		);

		$result = $service->trends(null, 'links', 20, 0, 86400);

		self::assertSame([
			['url' => $hot, 'uses' => 3, 'accounts' => 3, 'domains' => 2, 'score' => 3],
		], $result['trends']);
	}

	public function testAccountsKindRanksByUsesAndCapsEntriesPerDomain(): void
	{
		// One remote domain fields more accounts than the per-domain cap.
		for ($i = 1; $i <= 6; $i++) {
			$this->remotePosts->insert($this->remote(
				'farm-a' . $i,
				'farm-o' . $i,
				'https://farm.example/u/' . $i,
				'2026-11-14T10:00:00Z',
				'farm post',
			));
		}
		$this->posts->insert($this->post('p1', 'alice', Visibility::Public, '2026-11-14T10:01:00Z', 'one'));
		$this->posts->insert($this->post('p2', 'alice', Visibility::Public, '2026-11-14T10:02:00Z', 'two'));
		$this->posts->insert($this->post('p3', 'bob', Visibility::Public, '2026-11-14T10:03:00Z', 'one'));

		$result = $this->service()->trends(null, 'accounts', 50, 0, 86400);

		$accounts = array_column($result['trends'], 'account');
		self::assertSame('alice', $accounts[0], 'Most posts first.');
		self::assertCount(7, $accounts, 'Six farm accounts are capped to five plus alice and bob.');
		$farm = array_values(array_filter($accounts, static fn (string $a): bool => str_starts_with($a, 'https://farm.example')));
		self::assertCount(FederatedTrendingService::MAX_ACCOUNT_ENTRIES_PER_DOMAIN, $farm);
	}

	public function testQueryFilterAndOffsetPageTheDeterministicRanking(): void
	{
		$this->posts->insert($this->post('p1', 'alice', Visibility::Public, '2026-11-14T10:00:00Z', '#alpha one #beta'));
		$this->posts->insert($this->post('p2', 'bob', Visibility::Public, '2026-11-14T10:01:00Z', '#beta two'));
		$this->posts->insert($this->post('p3', 'carol', Visibility::Public, '2026-11-14T10:02:00Z', '#gamma three'));

		$service = $this->service();
		$all = $service->trends(null, 'hashtags', 20, 0, 86400);
		// beta has two uses, alpha and gamma one each; ties break on the tag.
		self::assertSame(['beta', 'alpha', 'gamma'], array_column($all['trends'], 'hashtag'));

		$filtered = $service->trends(null, 'hashtags', 20, 0, 86400, query: 'AL');
		self::assertSame(['alpha'], array_column($filtered['trends'], 'hashtag'));

		$page = $service->trends(null, 'hashtags', 2, 1, 86400);
		self::assertSame(['alpha', 'gamma'], array_column($page['trends'], 'hashtag'));
	}

	public function testWindowExcludesOlderPosts(): void
	{
		$this->posts->insert($this->post('p1', 'alice', Visibility::Public, '2026-11-14T08:00:00Z', '#old hi'));
		$this->posts->insert($this->post('p2', 'bob', Visibility::Public, '2026-11-14T11:59:00Z', '#new hi'));

		$result = $this->service()->trends(null, 'hashtags', 20, 0, 3600);

		self::assertSame(['new'], array_column($result['trends'], 'hashtag'));
	}

	private function service(
		?ModerationPolicy $moderation = null,
		?HiddenDomainRepository $hiddenDomains = null,
		?LocalRelationshipService $relationships = null,
		?MuteService $mutes = null,
		?BlockRepository $blocks = null,
	): FederatedTrendingService {
		return new FederatedTrendingService(
			$this->posts,
			$this->remotePosts,
			$this->clock,
			$moderation,
			$hiddenDomains,
			$relationships,
			$mutes,
			$blocks,
		);
	}

	private function post(
		string $id,
		string $author,
		Visibility $visibility,
		string $publishedAt,
		string $content,
		?string $warning = null,
		?string $language = null,
	): Post {
		return new Post(
			$id,
			$author,
			$content,
			$visibility,
			Time::parse($publishedAt),
			$warning,
			null,
			[],
			null,
			[],
			null,
			language: $language,
		);
	}

	private function remote(
		string $activityId,
		string $objectId,
		string $actorId,
		string $publishedAt,
		string $content,
		RemotePostKind $kind = RemotePostKind::Post,
		?Visibility $audience = Visibility::Public,
		?string $warning = null,
		?string $language = null,
	): RemotePost {
		return new RemotePost(
			activityId: $activityId,
			objectId: $objectId,
			actorId: $actorId,
			kind: $kind,
			content: $content,
			contentWarning: $warning,
			publishedAt: Time::parse($publishedAt),
			objectAuthorId: $actorId,
			metadata: $language === null ? null : new RemoteObjectMetadata(language: $language),
			audience: $audience,
		);
	}
}
