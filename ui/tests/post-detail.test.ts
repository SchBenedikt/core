/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils';
import {
	createAlohaUi,
	FakeHostBridge,
	PostDetail,
} from '../src/index.js';
import { capabilitiesResponse, errorResponse, post } from './support.js';

function mountDetail(bridge: FakeHostBridge, postId = 'one') {
	return mount(PostDetail, {
		props: { postId },
		global: { plugins: [createAlohaUi({ bridge })] },
	});
}

function repliesResponse(
	posts: ReturnType<typeof post>[],
	cursor: { hasMore?: boolean; nextBefore?: string | null; nextBeforeId?: string | null } = {},
) {
	const last = posts.at(-1);
	return {
		status: 200,
		headers: { 'content-type': 'application/json' },
		body: JSON.stringify({
			replies: posts,
			has_more: cursor.hasMore ?? false,
			next_before: cursor.nextBefore === undefined ? (last?.published_at ?? null) : cursor.nextBefore,
			next_before_id: cursor.nextBeforeId === undefined ? (last?.id ?? null) : cursor.nextBeforeId,
		}),
	};
}

function createdResponse() {
	return {
		status: 201,
		headers: { 'content-type': 'application/json', location: '/api/v1/posts/new' },
		body: JSON.stringify({ post: post('new') }),
	};
}

function postResponse(id: string) {
	return {
		status: 200,
		headers: { 'content-type': 'application/json' },
		body: JSON.stringify({ post: post(id) }),
	};
}

describe('PostDetail', () => {
	it('renders the loading state before the post response', async () => {
		let resolveResponse: ((response: ReturnType<typeof postResponse>) => void) | undefined;
		const pending = new Promise<ReturnType<typeof postResponse>>((resolve) => {
			resolveResponse = resolve;
		});
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/one': () => pending,
				'GET /api/v1/posts/one/replies': repliesResponse([]),
			},
		});

		const wrapper = mountDetail(bridge);

		expect(wrapper.findAll('[role="status"]').map((node) => node.text())).toContain('Loading post…');
		expect(wrapper.find('article').exists()).toBe(false);

		resolveResponse?.(postResponse('one'));
		await flushPromises();

		expect(wrapper.findAll('article')).toHaveLength(1);
		expect(wrapper.text()).toContain('Post one');
		expect(wrapper.get('[role="status"]').text()).toContain('No replies yet.');
		expect(bridge.calls.map((call) => call.path)).toEqual([
			'/api/v1/posts/one/replies',
			'/api/v1/posts/one',
		]);
	});

	it('surfaces a core error and recovers through retry', async () => {
		let fail = true;
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/one': () => fail
					? errorResponse(503, 'post_unavailable', 'The post is temporarily unavailable.')
					: postResponse('one'),
				'GET /api/v1/posts/one/replies': repliesResponse([]),
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		expect(wrapper.get('[role="alert"]').text()).toContain('temporarily unavailable');
		expect(wrapper.findAll('article')).toHaveLength(0);

		fail = false;
		await wrapper.get('button').trigger('click');
		await flushPromises();

		expect(wrapper.findAll('article')).toHaveLength(1);
		expect(wrapper.find('[role="alert"]').exists()).toBe(false);
		// Post + replies first, then both again on retry.
		expect(bridge.calls).toHaveLength(4);
	});

	it('keeps a 404 as a clear not-found alert', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/missing': errorResponse(404, 'not_found', 'Post not found.'),
			},
		});
		const wrapper = mountDetail(bridge, 'missing');
		await flushPromises();

		expect(wrapper.get('[role="alert"]').text()).toContain('Post not found.');
		expect(wrapper.find('article').exists()).toBe(false);
	});

	it('does not navigate or leak a token on 401', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/one': errorResponse(401, 'authentication_required', 'Authentication is required.'),
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		expect(wrapper.get('[role="alert"]').text()).toContain('Authentication is required.');
		expect(wrapper.text()).not.toContain('token');
		expect(bridge.navigations).toHaveLength(0);
	});

	it('validates an empty post id before asking the bridge', async () => {
		const bridge = new FakeHostBridge();
		const wrapper = mountDetail(bridge, '');
		await flushPromises();

		expect(wrapper.get('[role="alert"]').text()).toContain('A post id is required.');
		expect(bridge.calls).toHaveLength(0);
	});

	it('reloads when the post id changes and ignores a late previous response', async () => {
		const resolvers: Array<(response: ReturnType<typeof postResponse>) => void> = [];
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/one': () => new Promise((resolve) => {
					resolvers.push(resolve);
				}),
				'GET /api/v1/posts/two': () => new Promise((resolve) => {
					resolvers.push(resolve);
				}),
				'GET /api/v1/posts/one/replies': repliesResponse([]),
				'GET /api/v1/posts/two/replies': repliesResponse([]),
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		await wrapper.setProps({ postId: 'two' });
		await flushPromises();

		resolvers.at(-1)?.(postResponse('two'));
		await flushPromises();
		expect(wrapper.text()).toContain('Post two');

		resolvers[0]?.(postResponse('one'));
		await flushPromises();
		expect(wrapper.text()).toContain('Post two');
		expect(wrapper.text()).not.toContain('Post one');
		expect(bridge.calls.map((call) => call.path)).toEqual([
			'/api/v1/posts/one/replies',
			'/api/v1/posts/one',
			'/api/v1/posts/two/replies',
			'/api/v1/posts/two',
		]);
	});
	it('renders direct replies below the post', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/one': postResponse('one'),
				'GET /api/v1/posts/one/replies': repliesResponse([post('reply-1'), post('reply-2')]),
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		expect(wrapper.findAll('article')).toHaveLength(3);
		expect(wrapper.text()).toContain('Post reply-1');
		expect(wrapper.text()).toContain('Post reply-2');
		expect(wrapper.get('.aloha-post-detail__replies').text()).toContain('Replies');
	});

	it('keeps the post visible when replies fail and recovers through replies retry', async () => {
		let failReplies = true;
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/one': postResponse('one'),
				'GET /api/v1/posts/one/replies': () => failReplies
					? errorResponse(503, 'thread_unavailable', 'Replies are temporarily unavailable.')
					: repliesResponse([post('reply-1')]),
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		expect(wrapper.find('article').exists()).toBe(true);
		expect(wrapper.get('[role="alert"]').text()).toContain('temporarily unavailable');

		failReplies = false;
		await wrapper.get('.aloha-post-detail__replies button').trigger('click');
		await flushPromises();

		expect(wrapper.findAll('article')).toHaveLength(2);
		expect(wrapper.find('[role="alert"]').exists()).toBe(false);
	});

	it('loads more replies through the cursor', async () => {
		let calls = 0;
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/one': postResponse('one'),
				'GET /api/v1/posts/one/replies': () => {
					calls++;
					return calls === 1
						? repliesResponse([post('reply-1')], { hasMore: true, nextBefore: '2026-11-11T10:00:00Z', nextBeforeId: 'reply-1' })
						: repliesResponse([post('reply-2')]);
				},
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		expect(wrapper.findAll('article')).toHaveLength(2);
		await wrapper.get('.aloha-post-detail__more').trigger('click');
		await flushPromises();

		expect(wrapper.findAll('article')).toHaveLength(3);
		expect(wrapper.text()).toContain('Post reply-2');
		const paged = bridge.calls.filter((call) => call.path === '/api/v1/posts/one/replies');
		expect(paged).toHaveLength(2);
		expect(paged[1]?.query).toEqual({ limit: '20', before: '2026-11-11T10:00:00Z', before_id: 'reply-1' });
	});

	it('opens the reply composer from the detail view and reloads replies after posting', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse(),
				'GET /api/v1/posts/one': postResponse('one'),
				'GET /api/v1/posts/one/replies': repliesResponse([post('reply-1')]),
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		expect(wrapper.findAll('article')).toHaveLength(2);
		expect(wrapper.find('textarea').exists()).toBe(false);

		await wrapper.get('.aloha-post-detail__reply-toggle').trigger('click');
		await flushPromises();

		expect(wrapper.find('.aloha-composer__reply-context').exists()).toBe(true);
		await wrapper.get('textarea').setValue('My reply');
		await wrapper.get('.aloha-composer__form').trigger('submit');
		await flushPromises();

		expect(wrapper.find('textarea').exists()).toBe(false);
		const posts = bridge.calls.filter((call) => call.method === 'POST');
		expect(posts).toHaveLength(1);
		expect(posts[0]?.body).toMatchObject({ content: 'My reply', in_reply_to_id: 'one' });
		// Replies reload after the create (first page was fetched twice).
		const replyReads = bridge.calls.filter((call) => call.path === '/api/v1/posts/one/replies');
		expect(replyReads).toHaveLength(2);
	});

	it('cancelling the reply composer closes it without reloading replies', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse(),
				'GET /api/v1/posts/one': postResponse('one'),
				'GET /api/v1/posts/one/replies': repliesResponse([]),
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		await wrapper.get('.aloha-post-detail__reply-toggle').trigger('click');
		await flushPromises();
		await wrapper.get('.aloha-composer__reply-cancel').trigger('click');
		await flushPromises();

		expect(wrapper.find('textarea').exists()).toBe(false);
		expect(wrapper.find('.aloha-post-detail__reply-toggle').exists()).toBe(true);
		const replyReads = bridge.calls.filter((call) => call.path === '/api/v1/posts/one/replies');
		expect(replyReads).toHaveLength(1);
	});

	it('opens the quote composer from the detail view and posts a quote without reloading replies', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse(),
				'GET /api/v1/posts/one': postResponse('one'),
				'GET /api/v1/posts/one/replies': repliesResponse([post('reply-1')]),
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		await wrapper.get('.aloha-post-detail__quote-toggle').trigger('click');
		await flushPromises();
		expect(wrapper.find('.aloha-composer__quote-context').exists()).toBe(true);
		expect(wrapper.find('.aloha-composer__reply-context').exists()).toBe(false);

		await wrapper.get('textarea').setValue('My quote');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		const posts = bridge.calls.filter((call) => call.method === 'POST' && call.path === '/api/v1/posts');
		expect(posts).toHaveLength(1);
		expect(posts[0]?.body).toMatchObject({ content: 'My quote', quoted_post_id: 'one' });
		expect(posts[0]?.body).not.toHaveProperty('in_reply_to_id');
		expect(wrapper.find('textarea').exists()).toBe(false);
		expect(wrapper.find('.aloha-post-detail__quote-toggle').exists()).toBe(true);
		const replyReads = bridge.calls.filter((call) => call.path === '/api/v1/posts/one/replies');
		expect(replyReads).toHaveLength(1);
	});

	it('cancelling the quote composer closes it without posting', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse(),
				'GET /api/v1/posts/one': postResponse('one'),
				'GET /api/v1/posts/one/replies': repliesResponse([]),
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		await wrapper.get('.aloha-post-detail__quote-toggle').trigger('click');
		await flushPromises();
		await wrapper.get('.aloha-composer__quote-cancel').trigger('click');
		await flushPromises();

		expect(wrapper.find('textarea').exists()).toBe(false);
		expect(wrapper.find('.aloha-post-detail__quote-toggle').exists()).toBe(true);
		expect(bridge.calls.filter((call) => call.method === 'POST')).toHaveLength(0);
	});

	it('votes in the main post poll and reloads the detail', async () => {
		const pollPost = post('one', {
			poll: {
				options: [
					{ title: 'Yes', votes_count: 0 },
					{ title: 'No', votes_count: 0 },
				],
				multiple: false,
				hide_totals: false,
				expires_at: '2999-01-01T00:00:00Z',
				votes_count: 0,
				voters_count: 0,
			},
		});
		const bridge = new FakeHostBridge({
			user: { id: 'bob', handle: 'bob' },
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse(),
				'GET /api/v1/posts/one': {
					status: 200,
					headers: { 'content-type': 'application/json' },
					body: JSON.stringify({ post: pollPost }),
				},
				'GET /api/v1/posts/one/replies': repliesResponse([]),
				'POST /api/v1/posts/one/poll/votes': {
					status: 200,
					headers: { 'content-type': 'application/json' },
					body: JSON.stringify({
						poll: {
							...pollPost.poll,
							options: [
								{ title: 'Yes', votes_count: 1 },
								{ title: 'No', votes_count: 0 },
							],
							votes_count: 1,
							voters_count: 1,
							voted: true,
							own_votes: [0],
						},
					}),
				},
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		await wrapper.findAll('input[type="radio"]')[0]!.setValue(true);
		await wrapper.get('.aloha-post-card__poll-vote').trigger('click');
		await flushPromises();

		const votes = bridge.calls.filter((call) => call.path === '/api/v1/posts/one/poll/votes');
		expect(votes).toHaveLength(1);
		expect(votes[0]?.body).toEqual({ choices: [0] });
		const postReads = bridge.calls.filter((call) => call.path === '/api/v1/posts/one' && call.method === 'GET');
		expect(postReads.length).toBeGreaterThanOrEqual(2);
	});

	it('toggles favourite and bookmark on the main post through the card actions', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'bob', handle: 'bob' },
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse(),
				'GET /api/v1/posts/one': postResponse('one'),
				'GET /api/v1/posts/one/replies': repliesResponse([]),
				'POST /api/v1/posts/one/favourite': {
					status: 200,
					headers: { 'content-type': 'application/json' },
					body: JSON.stringify({ post: { ...post('one'), favourited: true } }),
				},
				'DELETE /api/v1/posts/one/favourite': {
					status: 200,
					headers: { 'content-type': 'application/json' },
					body: JSON.stringify({ post: { ...post('one'), favourited: false } }),
				},
				'POST /api/v1/posts/one/bookmark': {
					status: 200,
					headers: { 'content-type': 'application/json' },
					body: JSON.stringify({ post: { ...post('one'), bookmarked: true } }),
				},
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		const actionButtons = () => wrapper.findAll('.aloha-post-card__actions button');
		expect(actionButtons()[0]!.text()).toBe('Favourite');

		await actionButtons()[0]!.trigger('click');
		await flushPromises();
		expect(actionButtons()[0]!.text()).toBe('Favourited');

		await actionButtons()[0]!.trigger('click');
		await flushPromises();
		expect(actionButtons()[0]!.text()).toBe('Favourite');

		await actionButtons()[1]!.trigger('click');
		await flushPromises();
		expect(actionButtons()[1]!.text()).toBe('Bookmarked');

		expect(bridge.calls.filter((call) => call.method !== 'GET').map((call) => `${call.method} ${call.path}`)).toEqual([
			'POST /api/v1/posts/one/favourite',
			'DELETE /api/v1/posts/one/favourite',
			'POST /api/v1/posts/one/bookmark',
		]);
	});

	it('toggles a boost on the main post and reflects it locally', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'bob', handle: 'bob' },
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse(),
				'GET /api/v1/posts/one': postResponse('one'),
				'GET /api/v1/posts/one/replies': repliesResponse([]),
				'POST /api/v1/posts/one/boost': {
					status: 201,
					headers: { 'content-type': 'application/json' },
					body: JSON.stringify({
						boost: {
							id: 'boost-1',
							user_id: 'bob',
							post_id: 'one',
							created_at: '2026-11-11T10:00:00Z',
						},
					}),
				},
				'DELETE /api/v1/posts/one/boost': { status: 204, body: '' },
			},
		});
		const wrapper = mountDetail(bridge);
		await flushPromises();

		const boostButton = () => wrapper.findAll('.aloha-post-card__actions button')[2]!;
		expect(boostButton().text()).toBe('Boost');

		await boostButton().trigger('click');
		await flushPromises();
		expect(boostButton().text()).toBe('Boosted');
		expect(boostButton().attributes('aria-pressed')).toBe('true');

		await boostButton().trigger('click');
		await flushPromises();
		expect(boostButton().text()).toBe('Boost');

		expect(bridge.calls.filter((call) => call.method !== 'GET').map((call) => `${call.method} ${call.path}`)).toEqual([
			'POST /api/v1/posts/one/boost',
			'DELETE /api/v1/posts/one/boost',
		]);
	});

});
