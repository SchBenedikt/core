<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support\ApiContract;

use AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteThreadRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEventMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteEventStatus;
use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\RemoteActors;

/**
 * The canonical request sequences behind the contract fixtures.
 *
 * Every scenario runs against a freshly seeded application, so steps may
 * build on each other's state through `{{capture}}` tokens. Steps are plain
 * data so the same list drives fixture generation and the replay test.
 */
final class Scenarios
{
	private const JSON = ['Content-Type' => 'application/json'];

	/**
	 * @return array<string, array{steps: list<array<string, mixed>>, app?: callable(): \AlohaSocial\Core\Application}>
	 */
	public static function all(): array
	{
		return [
			'instance' => ['steps' => self::instance()],
			'posts' => ['steps' => self::posts()],
			'accounts' => ['steps' => self::accounts()],
			'timelines' => ['steps' => self::timelines()],
			'interactions' => ['steps' => self::interactions()],
			'notifications' => ['steps' => self::notifications()],
			'search' => ['steps' => self::search()],
			'scheduled-posts' => ['steps' => self::scheduledPosts()],
			'collections' => ['steps' => self::collections()],
			'lists-and-markers' => ['steps' => self::listsAndMarkers()],
			'conversations' => ['steps' => self::conversations()],
			'account-data' => ['steps' => self::accountData()],
			'remote-posts' => [
				'app' => self::remotePostsApp(...),
				'steps' => self::remotePosts(),
			],
			'mastodon-client' => [
				'app' => self::mastodonClientApp(...),
				'steps' => self::mastodonClient(),
			],
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function instance(): array
	{
		return [
			self::step('health.liveness', 'GET', '/healthz'),
			self::step('instance.anonymous', 'GET', '/api/v1/instance'),
			self::step('instance.authenticated', 'GET', '/api/v1/instance', user: 'alice'),
			self::step('verify_credentials.anonymous', 'GET', '/api/v1/accounts/verify_credentials'),
			self::step('verify_credentials.local', 'GET', '/api/v1/accounts/verify_credentials', user: 'alice', scopes: ['read:accounts']),
			self::step('verify_credentials.unknown', 'GET', '/api/v1/accounts/verify_credentials', user: 'ghost', scopes: ['read:accounts']),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function posts(): array
	{
		return [
			// Writes and their validation boundary.
			self::step('posts.create.anonymous', 'POST', '/api/v1/posts', body: ['content' => 'no auth']),
			self::step('posts.create.empty', 'POST', '/api/v1/posts', user: 'alice', body: ['content' => '   ']),
			self::step('posts.create.bad_visibility', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'bad audience',
				'visibility' => 'everyone',
			]),
			self::step('posts.create.public', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'Hello federation',
				'visibility' => 'public',
				'language' => 'en',
			], capture: ['post_public' => 'post.id']),
			self::step('posts.create.unlisted', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'Unlisted notes',
				'visibility' => 'unlisted',
			], capture: ['post_unlisted' => 'post.id']),
			self::step('posts.create.followers', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'For followers only',
				'visibility' => 'followers',
			], capture: ['post_followers' => 'post.id']),
			self::step('posts.create.direct', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'Just for bob',
				'visibility' => 'direct',
				'recipient_ids' => ['bob'],
			], capture: ['post_direct' => 'post.id']),
			self::step('posts.create.direct_without_recipients', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'nobody',
				'visibility' => 'direct',
			]),
			self::step('posts.create.reply', 'POST', '/api/v1/posts', user: 'bob', body: [
				'content' => 'A reply',
				'in_reply_to_id' => '{{post_public}}',
			], capture: ['post_reply' => 'post.id']),
			self::step('posts.create.quote', 'POST', '/api/v1/posts', user: 'bob', body: [
				'content' => 'Quoting alice',
				'quoted_post_id' => '{{post_public}}',
			], capture: ['post_quote' => 'post.id']),
			self::step('posts.create.reply_to_unknown', 'POST', '/api/v1/posts', user: 'bob', body: [
				'content' => 'orphan',
				'in_reply_to_id' => 'does-not-exist',
			]),

			// Reads.
			self::step('posts.get', 'GET', '/api/v1/posts/{{post_public}}'),
			self::step('posts.get.anonymous', 'GET', '/api/v1/posts/{{post_public}}'),
			self::step('posts.get.direct.recipient', 'GET', '/api/v1/posts/{{post_direct}}', user: 'bob'),
			self::step('posts.get.direct.outsider', 'GET', '/api/v1/posts/{{post_direct}}', user: 'carol'),
			self::step('posts.get.unknown', 'GET', '/api/v1/posts/does-not-exist'),
			self::step('posts.replies', 'GET', '/api/v1/posts/{{post_public}}/replies', user: 'alice'),
			self::step('posts.history', 'GET', '/api/v1/posts/{{post_public}}/history', user: 'alice'),
			self::step('posts.source', 'GET', '/api/v1/posts/{{post_public}}/source', user: 'alice'),
			self::step('posts.source.other_author', 'GET', '/api/v1/posts/{{post_public}}/source', user: 'bob'),
			self::step('posts.delivery', 'GET', '/api/v1/posts/{{post_public}}/delivery', user: 'alice'),

			// Edit with the optimistic revision.
			self::step('posts.update', 'PATCH', '/api/v1/posts/{{post_public}}', user: 'alice', body: [
				'content' => 'Hello federation, edited',
				'revision' => 1,
			]),
			self::step('posts.update.stale_revision', 'PATCH', '/api/v1/posts/{{post_public}}', user: 'alice', body: [
				'content' => 'stale',
				'revision' => 1,
			]),
			self::step('posts.update.other_author', 'PATCH', '/api/v1/posts/{{post_public}}', user: 'bob', body: [
				'content' => 'not mine',
				'revision' => 2,
			]),
			self::step('posts.history.after_edit', 'GET', '/api/v1/posts/{{post_public}}/history', user: 'alice'),

			// Archive lifecycle.
			self::step('posts.archive', 'POST', '/api/v1/posts/{{post_unlisted}}/archive', user: 'alice'),
			self::step('posts.archived.list', 'GET', '/api/v1/posts/archived', user: 'alice'),
			self::step('posts.unarchive', 'DELETE', '/api/v1/posts/{{post_unlisted}}/archive', user: 'alice'),
			self::step('posts.archive.other_author', 'POST', '/api/v1/posts/{{post_public}}/archive', user: 'bob'),

			// Delete and its aftermath.
			self::step('posts.delete.other_author', 'DELETE', '/api/v1/posts/{{post_public}}', user: 'bob'),
			self::step('posts.delete.direct', 'DELETE', '/api/v1/posts/{{post_direct}}', user: 'alice'),
			self::step('posts.get.deleted', 'GET', '/api/v1/posts/{{post_direct}}', user: 'bob'),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function accounts(): array
	{
		return [
			self::step('accounts.verify_credentials', 'GET', '/api/v1/accounts/verify_credentials', user: 'alice', scopes: ['read:accounts']),
			self::step('accounts.show.anonymous', 'GET', '/api/v1/accounts/bob'),
			self::step('accounts.show.viewer', 'GET', '/api/v1/accounts/bob', user: 'alice'),
			self::step('accounts.show.self', 'GET', '/api/v1/accounts/alice', user: 'alice'),
			self::step('accounts.show.unknown', 'GET', '/api/v1/accounts/ghost'),
			self::step('accounts.statuses', 'GET', '/api/v1/accounts/bob/statuses', user: 'alice'),
			self::step('accounts.followers', 'GET', '/api/v1/accounts/bob/followers'),
			self::step('accounts.following', 'GET', '/api/v1/accounts/alice/following', user: 'alice'),
			self::step('accounts.relationships', 'GET', '/api/v1/accounts/relationships', user: 'alice', query: [
				'id' => ['bob', 'carol'],
			], scopes: ['read:follows']),
			self::step('accounts.lookup', 'GET', '/api/v1/accounts/lookup', user: 'alice', query: ['acct' => 'bob'], scopes: ['read:accounts']),

			// Follow lifecycle: idempotent write, then read-back.
			self::step('accounts.follow', 'POST', '/api/v1/accounts/bob/follow', user: 'alice'),
			self::step('accounts.follow.repeat', 'POST', '/api/v1/accounts/bob/follow', user: 'alice'),
			self::step('accounts.show.after_follow', 'GET', '/api/v1/accounts/bob', user: 'alice'),
			self::step('accounts.followers.after', 'GET', '/api/v1/accounts/bob/followers'),
			self::step('accounts.follow.self', 'POST', '/api/v1/accounts/alice/follow', user: 'alice'),
			self::step('accounts.follow.unknown', 'POST', '/api/v1/accounts/ghost/follow', user: 'alice'),
			self::step('accounts.follow.anonymous', 'POST', '/api/v1/accounts/bob/follow'),
			self::step('accounts.unfollow', 'DELETE', '/api/v1/accounts/bob/follow', user: 'alice'),
			self::step('accounts.unfollow.repeat', 'DELETE', '/api/v1/accounts/bob/follow', user: 'alice'),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function timelines(): array
	{
		return [
			self::step('posts.seed.bob_public', 'POST', '/api/v1/posts', user: 'bob', body: [
				'content' => 'bob says #hello',
				'visibility' => 'public',
			], capture: ['bob_post' => 'post.id']),
			self::step('posts.seed.alice_unlisted', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'alice unlisted #hello',
				'visibility' => 'unlisted',
			], capture: ['alice_post' => 'post.id']),
			self::step('posts.seed.alice_followers', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'alice followers #secret',
				'visibility' => 'followers',
			], capture: ['alice_followers_post' => 'post.id']),
			self::step('posts.seed.bob_direct', 'POST', '/api/v1/posts', user: 'bob', body: [
				'content' => 'bob to alice',
				'visibility' => 'direct',
				'recipient_ids' => ['alice'],
			], capture: ['bob_direct_post' => 'post.id']),

			self::step('accounts.follow', 'POST', '/api/v1/accounts/bob/follow', user: 'alice'),

			self::step('timelines.home.anonymous', 'GET', '/api/v1/timelines/home'),
			self::step('timelines.home.alice', 'GET', '/api/v1/timelines/home', user: 'alice'),
			self::step('timelines.home.bob', 'GET', '/api/v1/timelines/home', user: 'bob'),
			self::step('timelines.public.anonymous', 'GET', '/api/v1/timelines/public'),
			self::step('timelines.public.limit', 'GET', '/api/v1/timelines/public', query: ['limit' => '1']),
			self::step('timelines.tag', 'GET', '/api/v1/timelines/tag/hello'),
			self::step('timelines.tag.unknown', 'GET', '/api/v1/timelines/tag/nosuchtag'),
			self::step('timelines.direct.anonymous', 'GET', '/api/v1/timelines/direct'),
			self::step('timelines.direct.alice', 'GET', '/api/v1/timelines/direct', user: 'alice'),
			self::step('timelines.direct.carol', 'GET', '/api/v1/timelines/direct', user: 'carol'),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function interactions(): array
	{
		return [
			self::step('posts.seed.bob', 'POST', '/api/v1/posts', user: 'bob', body: [
				'content' => 'interaction target',
				'visibility' => 'public',
			], capture: ['target' => 'post.id']),

			// Favourites (compat shape mounted on the neutral prefix).
			self::step('favourites.create', 'POST', '/api/v1/statuses/{{target}}/favourite', user: 'alice', scopes: ['write:favourites']),
			self::step('favourites.create.repeat', 'POST', '/api/v1/statuses/{{target}}/favourite', user: 'alice', scopes: ['write:favourites']),
			self::step('favourites.destroy', 'POST', '/api/v1/statuses/{{target}}/unfavourite', user: 'alice', scopes: ['write:favourites']),
			self::step('favourites.destroy.repeat', 'POST', '/api/v1/statuses/{{target}}/unfavourite', user: 'alice', scopes: ['write:favourites']),

			// Boosts.
			self::step('boosts.create', 'POST', '/api/v1/posts/{{target}}/boost', user: 'alice'),
			self::step('boosts.create.repeat', 'POST', '/api/v1/posts/{{target}}/boost', user: 'alice'),
			self::step('boosts.list', 'GET', '/api/v1/posts/{{target}}', user: 'alice'),
			self::step('boosts.destroy', 'DELETE', '/api/v1/posts/{{target}}/boost', user: 'alice'),
			self::step('boosts.destroy.repeat', 'DELETE', '/api/v1/posts/{{target}}/boost', user: 'alice'),

			// Bookmarks.
			self::step('bookmarks.create', 'POST', '/api/v1/statuses/{{target}}/bookmark', user: 'alice', scopes: ['write:bookmarks']),
			self::step('bookmarks.list', 'GET', '/api/v1/bookmarks', user: 'alice', scopes: ['read:bookmarks']),
			self::step('bookmarks.destroy', 'POST', '/api/v1/statuses/{{target}}/unbookmark', user: 'alice', scopes: ['write:bookmarks']),

			// Account mutes (compat shape).
			self::step('mutes.create', 'POST', '/api/v1/accounts/carol/mute', user: 'alice', scopes: ['write:mutes']),
			self::step('mutes.list', 'GET', '/api/v1/mutes', user: 'alice', scopes: ['read:mutes']),
			self::step('mutes.destroy', 'POST', '/api/v1/accounts/carol/unmute', user: 'alice', scopes: ['write:mutes']),

			// Blocks target a remote actor URL; resolution stays local when the
			// actor document cannot be fetched.
			self::step('blocks.create', 'POST', '/api/v1/blocks', user: 'alice', body: ['actor' => 'https://remote.example/users/carol'], capture: ['block' => 'block.id']),
			self::step('blocks.create.repeat', 'POST', '/api/v1/blocks', user: 'alice', body: ['actor' => 'https://remote.example/users/carol']),
			self::step('blocks.create.local_actor', 'POST', '/api/v1/blocks', user: 'alice', body: ['actor' => 'bob']),
			self::step('blocks.list', 'GET', '/api/v1/blocks', user: 'alice'),
			self::step('blocks.destroy.other_author', 'DELETE', '/api/v1/blocks/{{block}}', user: 'bob'),
			self::step('blocks.destroy', 'DELETE', '/api/v1/blocks/{{block}}', user: 'alice'),
			self::step('blocks.destroy.repeat', 'DELETE', '/api/v1/blocks/{{block}}', user: 'alice'),

			// Keyword filters.
			self::step('filters.create', 'POST', '/api/v1/filters', user: 'alice', body: [
				'name' => 'hide spoilers',
				'action' => 'hide',
				'contexts' => ['home', 'notifications'],
				'keywords' => [['text' => 'spoiler', 'whole_word' => true]],
			], capture: ['filter' => 'filter.id']),
			self::step('filters.list', 'GET', '/api/v1/filters', user: 'alice'),
			self::step('filters.get', 'GET', '/api/v1/filters/{{filter}}', user: 'alice'),
			self::step('filters.update', 'PATCH', '/api/v1/filters/{{filter}}', user: 'alice', body: [
				'name' => 'hide spoilers v2',
				'action' => 'warn',
				'contexts' => ['home'],
				'keywords' => [['text' => 'spoiler', 'whole_word' => false]],
			]),
			self::step('filters.delete', 'DELETE', '/api/v1/filters/{{filter}}', user: 'alice'),
			self::step('filters.delete.repeat', 'DELETE', '/api/v1/filters/{{filter}}', user: 'alice'),

			// Profile pins.
			self::step('pins.empty', 'GET', '/api/v1/pins', user: 'alice'),
			self::step('pins.create', 'PUT', '/api/v1/pins/{{target}}', user: 'bob'),
			self::step('pins.create.other_author_post', 'PUT', '/api/v1/pins/{{target}}', user: 'alice'),
			self::step('pins.list', 'GET', '/api/v1/pins', user: 'bob'),
			self::step('pins.delete', 'DELETE', '/api/v1/pins/{{target}}', user: 'bob'),

			// Domain hides.
			self::step('domain_hides.create', 'POST', '/api/v1/domain_hides', user: 'alice', body: [
				'domain' => 'example.org',
			]),
			self::step('domain_hides.list', 'GET', '/api/v1/domain_hides', user: 'alice'),
			self::step('domain_hides.delete', 'DELETE', '/api/v1/domain_hides/example.org', user: 'alice'),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function notifications(): array
	{
		return [
			self::step('posts.seed', 'POST', '/api/v1/posts', user: 'bob', body: [
				'content' => 'notify me',
				'visibility' => 'public',
			], capture: ['post' => 'post.id']),
			self::step('accounts.follow', 'POST', '/api/v1/accounts/bob/follow', user: 'alice'),
			self::step('posts.reply', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'a reply',
				'in_reply_to_id' => '{{post}}',
			]),

			self::step('notifications.anonymous', 'GET', '/api/v1/notifications'),
			self::step('notifications.bob', 'GET', '/api/v1/notifications', user: 'bob'),
			self::step('notifications.unread_count', 'GET', '/api/v1/notifications/unread_count', user: 'bob'),
			self::step('notifications.requests', 'GET', '/api/v1/notifications/requests', user: 'bob'),
			self::step('notifications.policy.get', 'GET', '/api/v1/notifications/policy', user: 'bob'),
			self::step('notifications.policy.update', 'PATCH', '/api/v1/notifications/policy', user: 'bob', body: [
				'policy' => 'all',
			]),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function search(): array
	{
		return [
			self::step('posts.seed', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'searchable #federation post',
				'visibility' => 'public',
			], capture: ['post' => 'post.id']),

			self::step('search.anonymous', 'GET', '/api/v1/search', query: ['q' => 'federation']),
			self::step('search.accounts', 'GET', '/api/v1/search', query: ['q' => 'bob', 'type' => 'accounts']),
			self::step('search.tags', 'GET', '/api/v1/search', query: ['q' => 'federation', 'type' => 'hashtags']),
			self::step('search.statuses', 'GET', '/api/v1/search', query: ['q' => 'federation', 'type' => 'statuses']),
			self::step('search.bad_type', 'GET', '/api/v1/search', query: ['q' => 'x', 'type' => 'tags']),
			self::step('search.empty', 'GET', '/api/v1/search', query: ['q' => '']),
			self::step('search.authenticated', 'GET', '/api/v1/search', user: 'bob', query: ['q' => 'alice']),

			self::step('trends', 'GET', '/api/v1/trends'),
			self::step('trends.tags', 'GET', '/api/v1/trends/tags'),
			self::step('trends.links', 'GET', '/api/v1/trends/links'),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function scheduledPosts(): array
	{
		return [
			self::step('scheduled.create.anonymous', 'POST', '/api/v1/scheduled-posts', body: [
				'content' => 'later',
				'scheduled_at' => '2026-11-12T10:00:00Z',
			]),
			self::step('scheduled.create.past', 'POST', '/api/v1/scheduled-posts', user: 'alice', body: [
				'content' => 'too late',
				'scheduled_at' => '2020-01-01T00:00:00Z',
			]),
			self::step('scheduled.create', 'POST', '/api/v1/scheduled-posts', user: 'alice', body: [
				'content' => 'scheduled hello',
				'scheduled_at' => '2026-11-12T10:00:00Z',
				'visibility' => 'public',
				'language' => 'en',
			], capture: ['scheduled' => 'scheduled_post.id']),
			self::step('scheduled.list', 'GET', '/api/v1/scheduled-posts', user: 'alice'),
			self::step('scheduled.get', 'GET', '/api/v1/scheduled-posts/{{scheduled}}', user: 'alice'),
			self::step('scheduled.get.other_author', 'GET', '/api/v1/scheduled-posts/{{scheduled}}', user: 'bob'),
			self::step('scheduled.update', 'PATCH', '/api/v1/scheduled-posts/{{scheduled}}', user: 'alice', body: [
				'content' => 'scheduled hello v2',
				'scheduled_at' => '2026-11-13T10:00:00Z',
			]),
			self::step('scheduled.delete', 'DELETE', '/api/v1/scheduled-posts/{{scheduled}}', user: 'alice'),
			self::step('scheduled.delete.repeat', 'DELETE', '/api/v1/scheduled-posts/{{scheduled}}', user: 'alice'),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function collections(): array
	{
		return [
			self::step('posts.seed', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'collection item',
				'visibility' => 'public',
			], capture: ['post' => 'post.id']),

			self::step('collections.create.anonymous', 'POST', '/api/v1/collections', body: ['name' => 'x']),
			self::step('collections.create', 'POST', '/api/v1/collections', user: 'alice', body: [
				'title' => ' favourites mirror ',
				'description' => 'picked posts',
			], capture: ['collection' => 'collection.id']),
			self::step('collections.list', 'GET', '/api/v1/collections', user: 'alice'),
			self::step('collections.get', 'GET', '/api/v1/collections/{{collection}}', user: 'alice'),
			self::step('collections.get.other_author', 'GET', '/api/v1/collections/{{collection}}', user: 'bob'),
			self::step('collections.items.add', 'POST', '/api/v1/collections/{{collection}}/items', user: 'alice', body: [
				'post_id' => '{{post}}',
			]),
			self::step('collections.items.add.repeat', 'POST', '/api/v1/collections/{{collection}}/items', user: 'alice', body: [
				'post_id' => '{{post}}',
			]),
			self::step('collections.get.after_add', 'GET', '/api/v1/collections/{{collection}}', user: 'alice'),
			self::step('collections.update', 'PATCH', '/api/v1/collections/{{collection}}', user: 'alice', body: [
				'title' => 'renamed',
			]),
			self::step('collections.items.delete', 'DELETE', '/api/v1/collections/{{collection}}/items/{{post}}', user: 'alice'),
			self::step('collections.delete', 'DELETE', '/api/v1/collections/{{collection}}', user: 'alice'),
			self::step('collections.delete.repeat', 'DELETE', '/api/v1/collections/{{collection}}', user: 'alice'),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function listsAndMarkers(): array
	{
		return [
			self::step('posts.seed', 'POST', '/api/v1/posts', user: 'bob', body: [
				'content' => 'list member post',
				'visibility' => 'public',
			], capture: ['post' => 'post.id']),

			// Mastodon-shaped lists mounted on the neutral prefix.
			self::step('lists.create.anonymous', 'POST', '/api/v1/lists', body: ['title' => 'x'], scopes: ['write:lists']),
			self::step('lists.create', 'POST', '/api/v1/lists', user: 'alice', body: [
				'title' => 'close friends',
			], capture: ['list' => 'id'], scopes: ['write:lists']),
			self::step('lists.list', 'GET', '/api/v1/lists', user: 'alice', scopes: ['read:lists']),
			self::step('lists.show', 'GET', '/api/v1/lists/{{list}}', user: 'alice', scopes: ['read:lists']),
			self::step('lists.accounts.add', 'POST', '/api/v1/lists/{{list}}/accounts', user: 'alice', body: [
				'account_ids' => ['bob'],
			], scopes: ['write:lists']),
			self::step('lists.accounts.list', 'GET', '/api/v1/lists/{{list}}/accounts', user: 'alice', scopes: ['read:lists']),
			self::step('timelines.list', 'GET', '/api/v1/timelines/list/{{list}}', user: 'alice', scopes: ['read:lists']),
			self::step('lists.accounts.remove', 'DELETE', '/api/v1/lists/{{list}}/accounts', user: 'alice', body: [
				'account_ids' => ['bob'],
			], scopes: ['write:lists']),
			self::step('lists.update', 'PUT', '/api/v1/lists/{{list}}', user: 'alice', body: [
				'title' => 'close friends v2',
			], scopes: ['write:lists']),
			self::step('lists.delete', 'DELETE', '/api/v1/lists/{{list}}', user: 'alice', scopes: ['write:lists']),

			// Feed markers.
			self::step('markers.show.empty', 'GET', '/api/v1/markers/home', user: 'alice'),
			self::step('markers.update', 'PUT', '/api/v1/markers/home', user: 'alice', body: [
				'anchor_post_id' => '{{post}}',
				'anchor_at' => '2026-11-11T10:00:00Z',
			]),
			self::step('markers.show', 'GET', '/api/v1/markers/home', user: 'alice'),
			self::step('markers.list', 'GET', '/api/v1/markers', user: 'alice'),
			self::step('markers.reset', 'PUT', '/api/v1/markers/home', user: 'alice', body: ['reset' => true]),
			self::step('markers.show.after_reset', 'GET', '/api/v1/markers/home', user: 'alice'),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function conversations(): array
	{
		return [
			self::step('posts.direct', 'POST', '/api/v1/posts', user: 'alice', body: [
				'content' => 'hey bob',
				'visibility' => 'direct',
				'recipient_ids' => ['bob'],
			], capture: ['dm' => 'post.id']),
			self::step('posts.direct.reply', 'POST', '/api/v1/posts', user: 'bob', body: [
				'content' => 'hey alice',
				'visibility' => 'direct',
				'recipient_ids' => ['alice'],
				'in_reply_to_id' => '{{dm}}',
			]),

			self::step('conversations.anonymous', 'GET', '/api/v1/conversations'),
			self::step('conversations.alice', 'GET', '/api/v1/conversations', user: 'alice'),
			self::step('conversations.unread_count', 'GET', '/api/v1/conversations/unread_count', user: 'alice'),
			self::step('conversations.bob', 'GET', '/api/v1/conversations', user: 'bob'),
			self::step('conversations.carol', 'GET', '/api/v1/conversations', user: 'carol'),
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function accountData(): array
	{
		return [
			self::step('account.export.anonymous', 'GET', '/api/v1/account/export'),
			self::step('account.export', 'GET', '/api/v1/account/export', user: 'alice'),
			self::step('account.deletion.status', 'GET', '/api/v1/account/deletion', user: 'alice'),
			self::step('account.data.delete.anonymous', 'DELETE', '/api/v1/account/data'),
			self::step('recommendations.preferences.get', 'GET', '/api/v1/recommendations/preferences', user: 'alice'),
			self::step('recommendations.preferences.update', 'PATCH', '/api/v1/recommendations/preferences', user: 'alice', body: [
				'enabled' => false,
			]),
			self::step('recommendations.get', 'GET', '/api/v1/recommendations', user: 'alice'),
			self::step('recommendations.export', 'GET', '/api/v1/recommendations/export', user: 'alice'),
			self::step('recommendations.data.delete', 'DELETE', '/api/v1/recommendations/data', user: 'alice'),
		];
	}

	/**
	 * Remote posts need stored federation state, so this scenario wires its
	 * own application with a seeded remote post and actor fetcher.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function remotePosts(): array
	{
		return [
			self::step('remote.get.anonymous', 'GET', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1'),
			self::step('remote.get.local', 'GET', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1', user: 'alice'),
			self::step('remote.get.unknown', 'GET', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2Fmissing', user: 'alice'),
			self::step('remote.thread', 'GET', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F2/thread', user: 'alice'),
			self::step('remote.calendar.note', 'GET', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1/calendar', user: 'alice'),
			self::step('remote.calendar.event', 'GET', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fevents%2F1/calendar', user: 'alice'),
			self::step('remote.calendar.event.anonymous', 'GET', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fevents%2F1/calendar'),
			self::step('remote.likes', 'GET', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1/likes', user: 'alice'),
			self::step('remote.boosts', 'GET', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1/boosts', user: 'alice'),
			self::step('remote.quotes', 'GET', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1/quotes', user: 'alice'),
			self::step('remote.like.anonymous', 'POST', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1/like'),
			self::step('remote.like', 'POST', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1/like', user: 'alice'),
			self::step('remote.like.repeat', 'POST', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1/like', user: 'alice'),
			self::step('remote.unlike', 'DELETE', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1/like', user: 'alice'),
			self::step('remote.react', 'POST', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1/reactions', user: 'alice', body: [
				'emoji' => '🎉',
			]),
			self::step('remote.unreact', 'DELETE', '/api/v1/remote-posts/https%3A%2F%2Fremote.example%2Fnotes%2F1/reactions/%F0%9F%8E%89', user: 'alice'),

			// The Mastodon compatibility surface reads the same cached
			// remote rows for a remote actor's account timeline.
			self::step('remote.mastodon_account_statuses', 'GET', '/api/mastodon/v1/accounts/https%3A%2F%2Fremote.example%2Fusers%2Fcarol/statuses', user: 'alice'),
			self::step('remote.mastodon_account_statuses.page', 'GET', '/api/mastodon/v1/accounts/https%3A%2F%2Fremote.example%2Fusers%2Fcarol/statuses', user: 'alice', query: ['limit' => '1']),
		];
	}

	/**
	 * The Mastodon compatibility surface, exercised the way a Mastodon client
	 * walks it: instance metadata, credential verification, compose, status
	 * reads, timeline paging, social graph, notifications and discovery.
	 * The surface is already enabled in the canonical application.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function mastodonClient(): array
	{
		$prefix = '/api/mastodon/v1';

		return [
			self::step('mastodon.instance', 'GET', $prefix . '/instance'),
			self::step('mastodon.custom_emojis', 'GET', $prefix . '/custom_emojis'),
			self::step('mastodon.verify_credentials.anonymous', 'GET', $prefix . '/accounts/verify_credentials'),
			self::step('mastodon.verify_credentials', 'GET', $prefix . '/accounts/verify_credentials', user: 'alice', scopes: ['read:accounts']),
			self::step('mastodon.verify_credentials.wrong_scope', 'GET', $prefix . '/accounts/verify_credentials', user: 'alice', scopes: ['read:statuses']),

			// Compose with the client's retry key, then read the status back.
			self::step('mastodon.statuses.create.anonymous', 'POST', $prefix . '/statuses', body: ['status' => 'no auth']),
			self::step('mastodon.statuses.create.empty', 'POST', $prefix . '/statuses', user: 'bob', scopes: ['write:statuses'], body: ['status' => '   ', 'visibility' => 'public']),
			self::step('mastodon.statuses.create', 'POST', $prefix . '/statuses', user: 'bob', scopes: ['write:statuses'], body: [
				'status' => 'contract post #hello',
				'visibility' => 'public',
				'language' => 'en',
			], capture: ['status' => 'id']),
			self::step('mastodon.statuses.create.retry', 'POST', $prefix . '/statuses', user: 'bob', scopes: ['write:statuses'], body: [
				'status' => 'contract post #hello',
				'visibility' => 'public',
				'language' => 'en',
			]),
			self::step('mastodon.statuses.show', 'GET', $prefix . '/statuses/{{status}}'),
			self::step('mastodon.statuses.context', 'GET', $prefix . '/statuses/{{status}}/context'),
			self::step('mastodon.timelines.public', 'GET', $prefix . '/timelines/public'),
			self::step('mastodon.timelines.public.page', 'GET', $prefix . '/timelines/public', query: ['limit' => '1']),
			self::step('mastodon.timelines.tag', 'GET', $prefix . '/timelines/tag/hello'),
			self::step('mastodon.trends.tags', 'GET', $prefix . '/trends/tags'),

			// Social graph: follow, relationships, lookup and search.
			self::step('mastodon.accounts.follow', 'POST', $prefix . '/accounts/bob/follow', user: 'alice', scopes: ['write:follows']),
			self::step('mastodon.accounts.relationships', 'GET', $prefix . '/accounts/relationships', user: 'alice', query: ['id' => ['bob']], scopes: ['read:follows']),
			self::step('mastodon.accounts.lookup', 'GET', $prefix . '/accounts/lookup', user: 'alice', query: ['acct' => 'bob'], scopes: ['read:accounts']),
			self::step('mastodon.search', 'GET', $prefix . '/search', user: 'alice', query: ['q' => 'hello', 'type' => 'statuses'], scopes: ['read:search']),
			self::step('mastodon.accounts.statuses', 'GET', $prefix . '/accounts/bob/statuses'),

			// Status actions feed the author's notification poll.
			self::step('mastodon.statuses.favourite', 'POST', $prefix . '/statuses/{{status}}/favourite', user: 'alice', scopes: ['write:favourites']),
			self::step('mastodon.statuses.favourite.repeat', 'POST', $prefix . '/statuses/{{status}}/favourite', user: 'alice', scopes: ['write:favourites']),
			self::step('mastodon.notifications', 'GET', $prefix . '/notifications', user: 'bob', scopes: ['read:notifications']),
			self::step('mastodon.notifications.unread_count', 'GET', $prefix . '/notifications/unread_count', user: 'bob', scopes: ['read:notifications']),
			self::step('mastodon.timelines.home', 'GET', $prefix . '/timelines/home', user: 'alice', scopes: ['read:statuses']),

			// Account blocks: validation boundary, idempotent write, list, unblock.
			self::step('mastodon.accounts.block.anonymous', 'POST', $prefix . '/accounts/carol/block'),
			self::step('mastodon.accounts.block.self', 'POST', $prefix . '/accounts/alice/block', user: 'alice', scopes: ['write:blocks']),
			self::step('mastodon.accounts.block', 'POST', $prefix . '/accounts/carol/block', user: 'alice', scopes: ['write:blocks']),
			self::step('mastodon.accounts.block.repeat', 'POST', $prefix . '/accounts/carol/block', user: 'alice', scopes: ['write:blocks']),
			self::step('mastodon.blocks.anonymous', 'GET', $prefix . '/blocks'),
			self::step('mastodon.blocks', 'GET', $prefix . '/blocks', user: 'alice', scopes: ['read:blocks']),
			self::step('mastodon.accounts.unblock', 'POST', $prefix . '/accounts/carol/unblock', user: 'alice', scopes: ['write:blocks']),
			self::step('mastodon.accounts.unblock.repeat', 'POST', $prefix . '/accounts/carol/unblock', user: 'alice', scopes: ['write:blocks']),
			self::step('mastodon.blocks.after_unblock', 'GET', $prefix . '/blocks', user: 'alice', scopes: ['read:blocks']),

			// Credential updates persist through the host profile writer;
			// the canonical app wires the in-memory provider for it.
			self::step('mastodon.accounts.update_credentials.anonymous', 'PUT', $prefix . '/accounts/update_credentials', body: ['display_name' => 'x']),
			self::step('mastodon.accounts.update_credentials.bad_type', 'PUT', $prefix . '/accounts/update_credentials', user: 'alice', scopes: ['write:accounts'], body: ['display_name' => 42]),
			self::step('mastodon.accounts.update_credentials', 'PUT', $prefix . '/accounts/update_credentials', user: 'alice', scopes: ['write:accounts'], body: [
				'display_name' => 'Alice Contract',
				'note' => '<p>hello <b>there</b></p>',
			]),
			self::step('mastodon.verify_credentials.after_update', 'GET', $prefix . '/accounts/verify_credentials', user: 'alice', scopes: ['read:accounts']),
		];
	}

	/**
	 * Extra `Application::inMemory()` ports for the Mastodon scenario: the
	 * profile writer `update_credentials` persists through. An empty provider
	 * reads exactly like the unconfigured default until the first write.
	 *
	 * @return array<string, mixed>
	 */
	private static function mastodonClientApp(): array
	{
		return [
			'localProfiles' => new InMemoryLocalActorProfileProvider(),
		];
	}

	/**
	 * Extra `Application::inMemory()` ports for the remote-posts scenario.
	 *
	 * @return array<string, mixed>
	 */
	private static function remotePostsApp(): array
	{
		$remotePosts = new InMemoryRemotePostRepository();
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/1',
			objectId: 'https://remote.example/notes/1',
			actorId: 'https://remote.example/users/carol',
			kind: RemotePostKind::Post,
			content: 'a remote public post',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:00:00Z'),
			audience: Visibility::Public,
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/2',
			objectId: 'https://remote.example/notes/2',
			actorId: 'https://remote.example/users/carol',
			kind: RemotePostKind::Post,
			content: 'a remote reply',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:05:00Z'),
			inReplyToId: 'https://remote.example/notes/1',
			audience: Visibility::Public,
		));
		$remotePosts->insert(new RemotePost(
			activityId: 'https://remote.example/activities/3',
			objectId: 'https://remote.example/events/1',
			actorId: 'https://remote.example/users/carol',
			kind: RemotePostKind::Post,
			content: '',
			contentWarning: null,
			publishedAt: Time::parse('2026-11-11T09:10:00Z'),
			objectType: RemoteObjectType::Event,
			metadata: new RemoteObjectMetadata(
				title: 'Launch party',
				event: new RemoteEventMetadata(
					name: 'Launch party',
					startsAt: Time::parse('2026-12-01T18:00:00Z'),
					endsAt: Time::parse('2026-12-01T20:00:00Z'),
					location: 'Town hall',
					status: RemoteEventStatus::Confirmed,
				),
			),
			audience: Visibility::Public,
		));

		return [
			'httpClient' => new FakeHttpClient(),
			'remotePostRepository' => $remotePosts,
			'remoteThreadRepository' => new InMemoryRemoteThreadRepository(),
			'remoteActors' => new InMemoryRemoteActorFetcher([
				'https://remote.example/users/carol' => RemoteActors::actor(
					'https://remote.example/users/carol',
					'https://remote.example/users/carol/inbox',
				),
			]),
		];
	}

	/**
	 * @param array<string, mixed> $request
	 * @param array<string, mixed>|null $body
	 * @param array<string, string> $capture
	 * @return array<string, mixed>
	 */
	private static function step(
		string $name,
		string $method,
		string $path,
		?array $query = null,
		?string $user = null,
		?array $body = null,
		array $capture = [],
		array $scopes = [],
	): array {
		$request = ['method' => $method, 'path' => $path];
		if ($query !== null) {
			$request['query'] = $query;
		}
		if ($user !== null) {
			$request['user'] = $user;
		}
		if ($body !== null) {
			$request['headers'] = self::JSON;
			$request['body'] = $body;
		}
		if ($scopes !== []) {
			$request['scopes'] = $scopes;
		}

		$step = ['name' => $name, 'request' => $request];
		if ($capture !== []) {
			$step['capture'] = $capture;
		}

		return $step;
	}
}
