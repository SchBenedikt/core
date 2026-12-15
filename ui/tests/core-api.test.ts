/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import {
	CoreApi,
	FakeHostBridge,
	UiApiError,
	UiTransportError,
	normalizeTimelineLimit,
} from '../src/index.js';
import {
	account,
	accountResponse,
	errorResponse,
	notification,
	notificationPageResponse,
	post,
	relationship,
	relationshipResponse,
	timelineResponse,
} from './support.js';

describe('CoreApi', () => {
	it('reads the public timeline with a bounded limit and cursor', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/timelines/public': timelineResponse([post('one')]),
			},
		});
		const api = new CoreApi(bridge);

		const posts = await api.publicTimeline({ limit: 99, before: '2026-11-11T10:00:00Z' });

		expect(posts).toHaveLength(1);
		expect(bridge.calls[0]).toEqual({
			method: 'GET',
			path: '/api/v1/timelines/public',
			query: { limit: '40', before: '2026-11-11T10:00:00Z' },
		});
	});

	it('reads a hashtag timeline with the same bounded options', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/timelines/tag/devops': timelineResponse([post('tagged')]),
			},
		});
		const api = new CoreApi(bridge);

		const posts = await api.hashtagTimeline('#devops', { limit: 99 });

		expect(posts.map((item) => item.id)).toEqual(['tagged']);
		expect(bridge.calls[0]).toEqual({
			method: 'GET',
			path: '/api/v1/timelines/tag/devops',
			query: { limit: '40' },
		});
	});

	it('rejects an empty hashtag before asking the bridge', async () => {
		const bridge = new FakeHostBridge();

		await expect(new CoreApi(bridge).hashtagTimeline('#')).rejects.toMatchObject({
			status: 400,
			code: 'invalid_tag',
		});
		expect(bridge.calls).toHaveLength(0);
	});

	it('encodes a post id as one path segment', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/a%2Fb': { status: 200, body: JSON.stringify({ post: post('a/b') }) },
			},
		});
		const api = new CoreApi(bridge);

		await expect(api.getPost('a/b')).resolves.toMatchObject({ id: 'a/b' });
		expect(bridge.calls[0]?.path).toBe('/api/v1/posts/a%2Fb');
	});

	it('preserves the core error code, message and fields', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/timelines/public': {
					status: 422,
					body: JSON.stringify({
						error: {
							code: 'validation_failed',
							message: 'The request is not valid.',
							fields: { before: 'before must be a timestamp.' },
						},
					}),
				},
			},
		});

		try {
			await new CoreApi(bridge).publicTimeline();
			expect.fail('The request should have failed.');
		} catch (error) {
			expect(error).toBeInstanceOf(UiApiError);
			expect(error).toMatchObject({
				status: 422,
				code: 'validation_failed',
				message: 'The request is not valid.',
				fields: { before: 'before must be a timestamp.' },
			});
		}
	});

	it('handles a non-JSON error without leaking the raw body', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/timelines/public': { status: 503, body: 'upstream secret' },
			},
		});

		try {
			await new CoreApi(bridge).publicTimeline();
			expect.fail('The request should have failed.');
		} catch (error) {
			expect(error).toBeInstanceOf(UiApiError);
			expect((error as UiApiError).code).toBe('http_error');
			expect((error as Error).message).not.toContain('upstream secret');
		}
	});

	it('rejects malformed successful JSON', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/timelines/public': { status: 200, body: '<html>' },
			},
		});

		await expect(new CoreApi(bridge).publicTimeline()).rejects.toMatchObject({
			status: 502,
			code: 'invalid_response',
		});
	});

	it('wraps a bridge transport failure in a UI error', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/timelines/public': () => {
					throw new Error('connection refused');
				},
			},
		});

		try {
			await new CoreApi(bridge).publicTimeline();
			expect.fail('The request should have failed.');
		} catch (error) {
			expect(error).toBeInstanceOf(UiTransportError);
			expect((error as Error).message).not.toContain('connection refused');
		}
	});

	it('rejects an empty post id before asking the bridge', async () => {
		const bridge = new FakeHostBridge();

		await expect(new CoreApi(bridge).getPost('')).rejects.toMatchObject({
			status: 400,
			code: 'invalid_post_id',
		});
		expect(bridge.calls).toHaveLength(0);
	});

	it('normalizes limits at both edges', () => {
		expect(normalizeTimelineLimit(undefined)).toBe(20);
		expect(normalizeTimelineLimit(Number.NaN)).toBe(20);
		expect(normalizeTimelineLimit(0)).toBe(1);
		expect(normalizeTimelineLimit(41)).toBe(40);
	});

	it('rejects a 401 without putting the response body in the message', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/one': errorResponse(401, 'authentication_required', 'Authentication is required.'),
			},
		});

		try {
			await new CoreApi(bridge).getPost('one');
			expect.fail('The request should have failed.');
		} catch (error) {
			expect(error).toMatchObject({ status: 401, code: 'authentication_required' });
			expect((error as Error).message).not.toContain('token');
		}
	});

	it('surfaces a 429 rate-limit refusal with its stable code', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/timelines/public': errorResponse(429, 'rate_limited', 'Too many requests.'),
			},
		});

		await expect(new CoreApi(bridge).publicTimeline()).rejects.toMatchObject({
			status: 429,
			code: 'rate_limited',
			message: 'Too many requests.',
		});
	});

	it('keeps a missing post as a 404 error', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/posts/missing': errorResponse(404, 'not_found', 'Post not found.'),
			},
		});

		await expect(new CoreApi(bridge).getPost('missing')).rejects.toMatchObject({
			status: 404,
			code: 'not_found',
		});
	});
});

describe('CoreApi local interactions', () => {
	it('encodes an account id and parses the viewer relationship', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/accounts/a%2Fb': accountResponse(account('a/b', {
					followers_count: 7,
					relationship: relationship({ following: true, followed_by: true }),
				})),
			},
		});

		const result = await new CoreApi(bridge).getAccount('a/b');

		expect(result).toMatchObject({
			id: 'a/b',
			followers_count: 7,
			relationship: { following: true, followed_by: true },
		});
		expect(bridge.calls[0]?.path).toBe('/api/v1/accounts/a%2Fb');
	});

	it('follows and unfollows through the local relationship route', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/accounts/bob/follow': relationshipResponse(relationship({ following: true })),
				'DELETE /api/v1/accounts/bob/follow': relationshipResponse(relationship({ following: false })),
			},
		});
		const api = new CoreApi(bridge);

		expect(await api.followAccount('bob')).toMatchObject({ following: true });
		expect(await api.unfollowAccount('bob')).toMatchObject({ following: false });
		expect(bridge.calls.map((call) => call.method)).toEqual(['POST', 'DELETE']);
	});

	it('reads a notification page with the normalized limit and cursor', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/notifications?before=n1&limit=40': notificationPageResponse(
					[notification('n2')],
					4,
				),
			},
		});

		const page = await new CoreApi(bridge).notifications({ limit: 99, before: 'n1' });

		expect(page.notifications).toHaveLength(1);
		expect(page.unreadCount).toBe(4);
		expect(bridge.calls[0]?.query).toEqual({ limit: '40', before: 'n1' });
	});

	it('dismisses, clears and counts notifications', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/notifications/n1/dismiss': { status: 200, body: '{"dismissed":true}' },
				'POST /api/v1/notifications/clear': { status: 200, body: '{"cleared":3}' },
				'GET /api/v1/notifications/unread_count': { status: 200, body: '{"count":3}' },
			},
		});
		const api = new CoreApi(bridge);

		await api.dismissNotification('n1');
		expect(await api.clearNotifications()).toBe(3);
		expect(await api.notificationUnreadCount()).toBe(3);
		expect(bridge.calls.map((call) => call.path)).toEqual([
			'/api/v1/notifications/n1/dismiss',
			'/api/v1/notifications/clear',
			'/api/v1/notifications/unread_count',
		]);
	});

	it('creates a post and omits an empty warning', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts': { status: 201, body: JSON.stringify({ post: post('new') }) },
			},
		});

		const result = await new CoreApi(bridge).createPost({
			content: ' Hello ',
			visibility: 'unlisted',
			contentWarning: '   ',
		});

		expect(result.id).toBe('new');
		expect(bridge.calls[0]?.body).toEqual({
			content: ' Hello ',
			visibility: 'unlisted',
		});
	});

	it('sends a reply target and a content warning', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts': { status: 201, body: JSON.stringify({ post: post('new') }) },
			},
		});

		await new CoreApi(bridge).createPost({
			content: 'Reply',
			contentWarning: 'spoilers',
			inReplyToId: 'parent',
		});

		expect(bridge.calls[0]?.body).toEqual({
			content: 'Reply',
			visibility: 'public',
			content_warning: 'spoilers',
			in_reply_to_id: 'parent',
		});
	});

	it('sends a reply policy only when one is set', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts': { status: 201, body: JSON.stringify({ post: post('new') }) },
			},
		});

		await new CoreApi(bridge).createPost({ content: 'Restricted', replyPolicy: 'followers' });
		await new CoreApi(bridge).createPost({ content: 'Open', replyPolicy: null });

		expect(bridge.calls[0]?.body).toMatchObject({ reply_policy: 'followers' });
		expect(bridge.calls[1]?.body).not.toHaveProperty('reply_policy');
	});

	it('sends normalized recipient ids for a direct post', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts': { status: 201, body: JSON.stringify({ post: post('new') }) },
			},
		});

		await new CoreApi(bridge).createPost({
			content: 'For you two',
			visibility: 'direct',
			recipientIds: [' bob ', '', 'carol', 'bob'],
		});

		expect(bridge.calls[0]?.body).toEqual({
			content: 'For you two',
			visibility: 'direct',
			recipient_ids: ['bob', 'carol'],
		});
	});

	it('rejects recipients outside direct posts and recipient-less direct roots', async () => {
		const bridge = new FakeHostBridge();
		const api = new CoreApi(bridge);

		await expect(api.createPost({
			content: 'Wrong audience',
			visibility: 'public',
			recipientIds: ['bob'],
		})).rejects.toMatchObject({
			status: 400,
			code: 'invalid_post',
			fields: { recipient_ids: 'Recipients are only used by direct posts.' },
		});
		await expect(api.createPost({
			content: 'Nobody to reach',
			visibility: 'direct',
			recipientIds: ['  '],
		})).rejects.toMatchObject({
			status: 400,
			code: 'invalid_post',
			fields: { recipient_ids: 'A direct post needs at least one local recipient.' },
		});
		expect(bridge.calls).toHaveLength(0);
	});

	it('lets a direct reply omit recipients so the core inherits the conversation', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts': { status: 201, body: JSON.stringify({ post: post('new') }) },
			},
		});

		await new CoreApi(bridge).createPost({
			content: 'Continuing here',
			visibility: 'direct',
			inReplyToId: 'parent',
		});

		expect(bridge.calls[0]?.body).toEqual({
			content: 'Continuing here',
			visibility: 'direct',
			in_reply_to_id: 'parent',
		});
		expect(bridge.calls[0]?.body).not.toHaveProperty('recipient_ids');
	});

	it('sends a quoted post id and omits a blank one', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts': { status: 201, body: JSON.stringify({ post: post('new') }) },
			},
		});
		const api = new CoreApi(bridge);

		await api.createPost({ content: 'My take', quotedPostId: ' parent ' });
		await api.createPost({ content: 'No quote', quotedPostId: '   ' });

		expect(bridge.calls[0]?.body).toMatchObject({ quoted_post_id: 'parent' });
		expect(bridge.calls[1]?.body).not.toHaveProperty('quoted_post_id');
	});

	it('sends a poll with trimmed options and expiry', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts': { status: 201, body: JSON.stringify({ post: post('new') }) },
			},
		});

		await new CoreApi(bridge).createPost({
			content: 'Pick one',
			poll: {
				options: [' Yes ', 'No'],
				multiple: true,
				hideTotals: true,
				expiresInSeconds: 3600,
			},
		});

		expect(bridge.calls[0]?.body).toMatchObject({
			poll: {
				options: ['Yes', 'No'],
				multiple: true,
				hide_totals: true,
				expires_in: 3600,
			},
		});
	});

	it('rejects invalid polls before asking the bridge', async () => {
		const bridge = new FakeHostBridge();
		const api = new CoreApi(bridge);

		await expect(api.createPost({
			content: 'Too few',
			poll: { options: ['Only'], expiresInSeconds: 3600 },
		})).rejects.toMatchObject({ status: 400, code: 'invalid_post' });
		await expect(api.createPost({
			content: 'Too long',
			poll: { options: ['a'.repeat(51), 'No'], expiresInSeconds: 3600 },
		})).rejects.toMatchObject({ status: 400, code: 'invalid_post' });
		await expect(api.createPost({
			content: 'Too short-lived',
			poll: { options: ['Yes', 'No'], expiresInSeconds: 60 },
		})).rejects.toMatchObject({ status: 400, code: 'invalid_post' });
		expect(bridge.calls).toHaveLength(0);
	});

	it('sends normalized attachment ids and omits blank ones', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts': { status: 201, body: JSON.stringify({ post: post('new') }) },
			},
		});
		const api = new CoreApi(bridge);

		await api.createPost({ content: 'With media', attachmentIds: [' att-1 ', '', 'att-2', 'att-1'] });
		await api.createPost({ content: 'Text only', attachmentIds: ['  '] });

		expect(bridge.calls[0]?.body).toMatchObject({ attachment_ids: ['att-1', 'att-2'] });
		expect(bridge.calls[1]?.body).not.toHaveProperty('attachment_ids');
	});

	it('votes in a poll and returns the updated projection', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts/one/poll/votes': {
					status: 200,
					body: JSON.stringify({
						poll: {
							options: [
								{ title: 'Yes', votes_count: 0 },
								{ title: 'No', votes_count: 1 },
							],
							multiple: false,
							hide_totals: false,
							expires_at: '2026-11-12T10:00:00Z',
							votes_count: 1,
							voters_count: 1,
							voted: true,
							own_votes: [1],
						},
					}),
				},
			},
		});

		const poll = await new CoreApi(bridge).votePoll('one', [1]);

		expect(poll.voted).toBe(true);
		expect(poll.own_votes).toEqual([1]);
		expect(bridge.calls[0]).toMatchObject({
			method: 'POST',
			path: '/api/v1/posts/one/poll/votes',
			body: { choices: [1] },
		});
	});

	it('favourites, unfavourites, bookmarks and unbookmarks a post', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts/one/favourite': {
					status: 200,
					body: JSON.stringify({ post: { ...post('one'), favourited: true } }),
				},
				'DELETE /api/v1/posts/one/favourite': {
					status: 200,
					body: JSON.stringify({ post: { ...post('one'), favourited: false } }),
				},
				'POST /api/v1/posts/one/bookmark': {
					status: 200,
					body: JSON.stringify({ post: { ...post('one'), bookmarked: true } }),
				},
				'DELETE /api/v1/posts/one/bookmark': {
					status: 200,
					body: JSON.stringify({ post: { ...post('one'), bookmarked: false } }),
				},
			},
		});
		const api = new CoreApi(bridge);

		expect((await api.favouritePost('one')).favourited).toBe(true);
		expect((await api.unfavouritePost('one')).favourited).toBe(false);
		expect((await api.bookmarkPost('one')).bookmarked).toBe(true);
		expect((await api.unbookmarkPost('one')).bookmarked).toBe(false);
		expect(bridge.calls.map((call) => `${call.method} ${call.path}`)).toEqual([
			'POST /api/v1/posts/one/favourite',
			'DELETE /api/v1/posts/one/favourite',
			'POST /api/v1/posts/one/bookmark',
			'DELETE /api/v1/posts/one/bookmark',
		]);
	});

	it('boosts and unboosts a post', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'POST /api/v1/posts/one/boost': {
					status: 201,
					body: JSON.stringify({
						boost: {
							id: 'boost-1',
							user_id: 'alice',
							post_id: 'one',
							created_at: '2026-11-11T10:00:00Z',
						},
					}),
				},
				'DELETE /api/v1/posts/one/boost': { status: 204, body: '' },
			},
		});
		const api = new CoreApi(bridge);

		const boost = await api.boostPost('one');
		expect(boost.id).toBe('boost-1');
		expect(boost.post_id).toBe('one');
		await expect(api.unboostPost('one')).resolves.toBeUndefined();
		expect(bridge.calls.map((call) => `${call.method} ${call.path}`)).toEqual([
			'POST /api/v1/posts/one/boost',
			'DELETE /api/v1/posts/one/boost',
		]);
	});

	it('rejects an empty or invalid poll vote before asking the bridge', async () => {
		const bridge = new FakeHostBridge();
		const api = new CoreApi(bridge);

		await expect(api.votePoll('one', [])).rejects.toMatchObject({ status: 400, code: 'invalid_post' });
		await expect(api.votePoll('one', [-1])).rejects.toMatchObject({ status: 400, code: 'invalid_post' });
		await expect(api.votePoll('  ', [0])).rejects.toMatchObject({ status: 400, code: 'invalid_post' });
		expect(bridge.calls).toHaveLength(0);
	});

	it('rejects an empty or over-limit post before asking the bridge', async () => {
		const bridge = new FakeHostBridge();
		const api = new CoreApi(bridge);

		await expect(api.createPost({ content: '   ' })).rejects.toMatchObject({
			status: 400,
			code: 'invalid_post',
		});
		await expect(api.createPost({ content: 'a'.repeat(5001) })).rejects.toMatchObject({
			status: 400,
			code: 'invalid_post',
		});
		expect(bridge.calls).toHaveLength(0);
	});

	it('rejects malformed account and relationship responses', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/accounts/bob': { status: 200, body: '{"account":null}' },
				'POST /api/v1/accounts/bob/follow': { status: 200, body: '{"relationship":{}}' },
			},
		});
		const api = new CoreApi(bridge);

		await expect(api.getAccount('bob')).rejects.toMatchObject({
			status: 502,
			code: 'invalid_response',
		});
		await expect(api.followAccount('bob')).rejects.toMatchObject({
			status: 502,
			code: 'invalid_response',
		});
	});
});
