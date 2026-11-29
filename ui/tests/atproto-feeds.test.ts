/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { CoreApi, FakeHostBridge } from '../src/index.js';
import type { AtprotoFeedSubscription } from '../src/index.js';

const FEED = 'at://did:plc:alice.test/app.bsky.feed.generator/hot';

function subscription(overrides: Partial<AtprotoFeedSubscription> = {}): AtprotoFeedSubscription {
	return {
		uri: FEED,
		cid: 'bafy-generator',
		type: 'feed',
		name: "What's Hot",
		description: null,
		avatar: null,
		creator: 'alice.test',
		creator_did: 'did:plc:alice.test',
		account_did: 'did:plc:alice',
		pinned: false,
		created_at: '2026-11-11T10:00:00Z',
		...overrides,
	};
}

function json(body: unknown, status = 200) {
	return {
		status,
		headers: { 'content-type': 'application/json' },
		body: JSON.stringify(body),
	};
}

describe('CoreApi atproto feeds', () => {
	it('subscribes with the feed URI and pin flag', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/atproto/feeds': json({ feed: subscription({ pinned: true }) }, 201),
			},
		});
		const api = new CoreApi(bridge);

		const saved = await api.subscribeAtprotoFeed(FEED, { pinned: true });

		expect(saved.uri).toBe(FEED);
		expect(bridge.calls[0]).toEqual({
			method: 'POST',
			path: '/api/v1/atproto/feeds',
			body: { feed: FEED, pinned: true },
		});
	});

	it('rejects a non-at URI before asking the bridge', async () => {
		const bridge = new FakeHostBridge();

		await expect(new CoreApi(bridge).subscribeAtprotoFeed('https://example.com')).rejects.toMatchObject({
			status: 400,
			code: 'invalid_feed',
		});
		expect(bridge.calls).toHaveLength(0);
	});

	it('lists subscriptions and scopes them by account DID', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/atproto/feeds': json({ feeds: [subscription()] }),
			},
		});
		const api = new CoreApi(bridge);

		const feeds = await api.atprotoFeeds('did:plc:alice');

		expect(feeds).toHaveLength(1);
		expect(bridge.calls[0]).toEqual({
			method: 'GET',
			path: '/api/v1/atproto/feeds',
			query: { account_did: 'did:plc:alice' },
		});
	});

	it('unsubscribes through the query string', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'DELETE /api/v1/atproto/feeds': json({}),
			},
		});
		const api = new CoreApi(bridge);

		await api.unsubscribeAtprotoFeed(FEED);

		expect(bridge.calls[0]).toEqual({
			method: 'DELETE',
			path: '/api/v1/atproto/feeds',
			query: { uri: FEED },
		});
	});

	it('pages a feed timeline with the AppView cursor', async () => {
		const item = {
			uri: 'at://did:plc:bob.test/app.bsky.feed.post/abc',
			cid: 'bafy-post',
			author: { did: 'did:plc:bob.test', handle: 'bob.test', display_name: 'Bob' },
			text: 'hello',
			created_at: '2026-11-11T09:00:00Z',
			indexed_at: null,
			reply_count: 0,
			repost_count: 0,
			like_count: 1,
			embed: null,
			labels: [],
		};
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/atproto/feeds/timeline': json({ feed: [item], cursor: 'next' }),
			},
		});
		const api = new CoreApi(bridge);

		const page = await api.atprotoFeedTimeline(FEED, { limit: 99, cursor: 'page-1' });

		expect(page.cursor).toBe('next');
		expect(page.feed[0]?.author.did).toBe('did:plc:bob.test');
		expect(bridge.calls[0]?.query).toEqual({
			feed: FEED,
			limit: '40',
			cursor: 'page-1',
		});
	});

	it('reads suggested feeds and resolves one generator', async () => {
		const generator = {
			uri: FEED,
			cid: 'bafy-generator',
			did: 'did:plc:alice.test',
			handle: 'alice.test',
			display_name: "What's Hot",
			description: null,
			avatar: null,
			created_at: null,
			like_count: 0,
		};
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/atproto/feeds/suggested': json({ feeds: [generator] }),
				'GET /api/v1/atproto/feed-generators': json({ feed: generator }),
			},
		});
		const api = new CoreApi(bridge);

		const suggested = await api.atprotoSuggestedFeeds();
		const resolved = await api.atprotoFeedGenerator(FEED);

		expect(suggested[0]?.uri).toBe(FEED);
		expect(resolved.display_name).toBe("What's Hot");
		expect(bridge.calls[1]).toEqual({
			method: 'GET',
			path: '/api/v1/atproto/feed-generators',
			query: { uri: FEED },
		});
	});
});
