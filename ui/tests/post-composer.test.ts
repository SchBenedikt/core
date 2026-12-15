/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils';
import {
	createAlohaUi,
	FakeHostBridge,
	PostComposer,
} from '../src/index.js';
import { capabilitiesResponse, post } from './support.js';

function mountComposer(bridge: FakeHostBridge, props: Record<string, unknown> = {}) {
	// The composer reads the capability manifest on mount; every test gets a
	// posts-enabled report unless it stubs the endpoint itself.
	bridge.setResponse('GET /api/v1/capabilities', capabilitiesResponse());

	return mount(PostComposer, {
		props,
		global: { plugins: [createAlohaUi({ bridge })] },
	});
}

function postCalls(bridge: FakeHostBridge) {
	return bridge.calls.filter((call) => call.method === 'POST');
}

function createdResponse() {
	return {
		status: 201,
		headers: { 'content-type': 'application/json', location: '/api/v1/posts/new' },
		body: JSON.stringify({ post: post('new') }),
	};
}

describe('PostComposer', () => {
	it('submits content, visibility and a content warning', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		await wrapper.get('textarea').setValue('Hello world');
		await wrapper.get('select').setValue('followers');
		await wrapper.get('input[type="checkbox"]').setValue(true);
		await wrapper.get('input[type="text"]').setValue('spoilers');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)).toHaveLength(1);
		expect(postCalls(bridge)[0]).toMatchObject({
			method: 'POST',
			path: '/api/v1/posts',
			body: {
				content: 'Hello world',
				visibility: 'followers',
				content_warning: 'spoilers',
			},
		});
		expect(wrapper.emitted('created')).toHaveLength(1);
		expect(wrapper.emitted('created')?.[0]?.[0]).toMatchObject({ id: 'new' });
		expect(wrapper.text()).toContain('Posted.');
		expect((wrapper.get('textarea').element as HTMLTextAreaElement).value).toBe('');
	});

	it('keeps an empty draft from making a request', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined();
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)).toHaveLength(0);
		expect(wrapper.emitted('created')).toBeUndefined();
	});

	it('shows the core field errors and preserves the draft', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': {
					status: 422,
					body: JSON.stringify({
						error: {
							code: 'validation_failed',
							message: 'The request is not valid.',
							fields: { content: 'A post may be at most 5000 characters long.' },
						},
					}),
				},
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		await wrapper.get('textarea').setValue('Draft');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(wrapper.get('[role="alert"]').text()).toContain('The request is not valid.');
		expect(wrapper.get('[role="alert"]').text()).toContain('A post may be at most 5000 characters long.');
		expect((wrapper.get('textarea').element as HTMLTextAreaElement).value).toBe('Draft');
		expect(wrapper.emitted('created')).toBeUndefined();
	});

	it('asks a signed-out visitor to sign in instead of showing a form', async () => {
		const bridge = new FakeHostBridge({ user: null });
		const wrapper = mountComposer(bridge);
		await flushPromises();

		expect(wrapper.find('form').exists()).toBe(false);
		expect(wrapper.text()).toContain('Sign in to post');
		expect(wrapper.get('a').attributes('href')).toContain('/login?return_to=');
		expect(postCalls(bridge)).toHaveLength(0);
	});

	it('blocks an over-limit draft before the request', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		await wrapper.get('textarea').setValue('a'.repeat(5001));

		expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined();
		expect(wrapper.get('textarea').attributes('aria-invalid')).toBe('true');
		expect(wrapper.text()).toContain('5001 / 5000');
	});

	it('sends the chosen reply policy and omits the default', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		const selects = wrapper.findAll('select');
		await selects[1]!.setValue('nobody');
		await wrapper.get('textarea').setValue('Author only');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)[0]?.body).toMatchObject({ reply_policy: 'nobody' });
	});

	it('leaves reply_policy out when everyone may reply', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		await wrapper.get('textarea').setValue('Open to all');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)[0]?.body).not.toHaveProperty('reply_policy');
	});

	it('sends a reply target when the host provides one', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge, { inReplyToId: 'parent' });
		await flushPromises();

		await wrapper.get('textarea').setValue('Reply');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)[0]?.body).toMatchObject({
			content: 'Reply',
			in_reply_to_id: 'parent',
		});
	});
	it('shows the reply context and cancels back to the host', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
		});
		const wrapper = mountComposer(bridge, { inReplyToId: 'parent' });
		await flushPromises();

		expect(wrapper.get('.aloha-composer__reply-context').text()).toContain('Replying to a post');
		expect(wrapper.get('label').text()).toContain('Write a reply');

		await wrapper.get('.aloha-composer__reply-cancel').trigger('click');

		expect(wrapper.emitted('cancelReply')).toHaveLength(1);
		expect(postCalls(bridge)).toHaveLength(0);
	});

	it('requires recipients for a direct root post and sends them normalized', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		await wrapper.get('select').setValue('direct');
		await wrapper.get('textarea').setValue('Just for you');
		await flushPromises();

		expect(wrapper.get('input[placeholder="bob, carol"]').attributes('aria-invalid')).toBe('true');
		expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined();
		await wrapper.get('form').trigger('submit');
		await flushPromises();
		expect(postCalls(bridge)).toHaveLength(0);

		await wrapper.get('input[placeholder="bob, carol"]').setValue(' bob, carol bob ');
		expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined();
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)).toHaveLength(1);
		expect(postCalls(bridge)[0]?.body).toMatchObject({
			content: 'Just for you',
			visibility: 'direct',
			recipient_ids: ['bob', 'carol'],
		});
		expect(wrapper.emitted('created')).toHaveLength(1);
	});

	it('honours direct defaults from the host', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge, {
			defaultVisibility: 'direct',
			defaultRecipientIds: ['bob'],
		});
		await flushPromises();

		expect((wrapper.get('input[placeholder="bob, carol"]').element as HTMLInputElement).value).toBe('bob');
		await wrapper.get('textarea').setValue('Prefilled');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)[0]?.body).toMatchObject({
			visibility: 'direct',
			recipient_ids: ['bob'],
		});
	});

	it('lets a direct reply stay blank and inherit the conversation recipients', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge, {
			inReplyToId: 'parent',
			defaultVisibility: 'direct',
		});
		await flushPromises();

		expect(wrapper.text()).toContain('Leave blank to reply to the conversation participants');
		await wrapper.get('textarea').setValue('Still us');
		expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined();
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)[0]?.body).toMatchObject({
			visibility: 'direct',
			in_reply_to_id: 'parent',
		});
		expect(postCalls(bridge)[0]?.body).not.toHaveProperty('recipient_ids');
	});

	it('shows the quote context, cancels back to the host and sends the quote target', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge, { quotedPostId: 'parent' });
		await flushPromises();

		expect(wrapper.get('.aloha-composer__quote-context').text()).toContain('Quoting a post');
		expect(wrapper.get('label').text()).toContain('Write a quote post');

		await wrapper.get('textarea').setValue('Worth quoting');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)[0]?.body).toMatchObject({
			content: 'Worth quoting',
			quoted_post_id: 'parent',
		});
		expect(postCalls(bridge)[0]?.body).not.toHaveProperty('in_reply_to_id');
		expect(wrapper.emitted('created')).toHaveLength(1);
	});

	it('cancels a quote back to the host without posting', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
		});
		const wrapper = mountComposer(bridge, { quotedPostId: 'parent' });
		await flushPromises();

		await wrapper.get('.aloha-composer__quote-cancel').trigger('click');

		expect(wrapper.emitted('cancelQuote')).toHaveLength(1);
		expect(postCalls(bridge)).toHaveLength(0);
	});

	it('blocks submit for an incomplete poll', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		await wrapper.get('textarea').setValue('Vote please');
		await wrapper.findAll('input[type="checkbox"]')[1]!.setValue(true);
		await flushPromises();

		expect(wrapper.text()).toContain('A poll needs 2 to 4 options');
		expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined();
		await wrapper.get('form').trigger('submit');
		await flushPromises();
		expect(postCalls(bridge)).toHaveLength(0);
	});

	it('sends the poll options, flags and expiry', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		await wrapper.findAll('input[type="checkbox"]')[1]!.setValue(true);
		await flushPromises();
		const optionInputs = wrapper.findAll('input[type="text"]');
		await optionInputs[0]!.setValue('Yes');
		await optionInputs[1]!.setValue('No');
		await wrapper.get('.aloha-composer__poll-add').trigger('click');
		await wrapper.findAll('input[type="text"]')[2]!.setValue('Maybe');
		// Multiple choice + hide totals checkboxes follow the Add poll toggle.
		await wrapper.findAll('input[type="checkbox"]')[2]!.setValue(true);
		await wrapper.findAll('select')[0]!.setValue('86400');

		await wrapper.get('textarea').setValue('Vote please');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)).toHaveLength(1);
		expect(postCalls(bridge)[0]?.body).toMatchObject({
			content: 'Vote please',
			poll: {
				options: ['Yes', 'No', 'Maybe'],
				multiple: true,
				hide_totals: false,
				expires_in: 86400,
			},
		});
		expect(wrapper.emitted('created')).toHaveLength(1);
	});

	it('removes a poll option again', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		await wrapper.findAll('input[type="checkbox"]')[1]!.setValue(true);
		await flushPromises();
		await wrapper.get('.aloha-composer__poll-add').trigger('click');
		expect(wrapper.findAll('input[type="text"]')).toHaveLength(3);

		await wrapper.get('[aria-label="Remove poll option 3"]').trigger('click');
		expect(wrapper.findAll('input[type="text"]')).toHaveLength(2);
	});

	it('carries host-provided attachments and sends their ids', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge, {
			defaultAttachments: [
				{
					id: 'att-1',
					media_type: 'image',
					mime_type: 'image/webp',
					width: 800,
					height: 600,
					byte_size: 1234,
					alt_text: 'A sunset',
					created_at: '2026-11-11T10:00:00Z',
					url: 'https://social.example/media/att-1.webp',
					thumbnail_url: 'https://social.example/media/att-1-thumb.webp',
				},
				{
					id: 'att-2',
					media_type: 'video',
					mime_type: 'video/mp4',
					width: 640,
					height: 360,
					byte_size: 9999,
					alt_text: null,
					created_at: '2026-11-11T10:00:00Z',
					url: 'https://social.example/media/att-2.mp4',
					thumbnail_url: null,
				},
			],
		});
		await flushPromises();

		expect(wrapper.findAll('.aloha-composer__attachment')).toHaveLength(2);
		expect(wrapper.get('.aloha-composer__attachment img').attributes('src')).toBe(
			'https://social.example/media/att-1-thumb.webp',
		);
		expect(wrapper.text()).toContain('video');

		await wrapper.get('textarea').setValue('Two attachments');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)[0]?.body).toMatchObject({
			content: 'Two attachments',
			attachment_ids: ['att-1', 'att-2'],
		});
		expect(wrapper.findAll('.aloha-composer__attachment')).toHaveLength(0);
	});

	it('removing an attachment drops its id from the submit', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'POST /api/v1/posts': createdResponse(),
			},
		});
		const wrapper = mountComposer(bridge, {
			defaultAttachments: [
				{
					id: 'att-1',
					media_type: 'image',
					mime_type: 'image/webp',
					width: 800,
					height: 600,
					byte_size: 1234,
					alt_text: 'A sunset',
					created_at: '2026-11-11T10:00:00Z',
					url: 'https://social.example/media/att-1.webp',
					thumbnail_url: null,
				},
				{
					id: 'att-2',
					media_type: 'image',
					mime_type: 'image/webp',
					width: 800,
					height: 600,
					byte_size: 4321,
					alt_text: 'A sunrise',
					created_at: '2026-11-11T10:00:00Z',
					url: 'https://social.example/media/att-2.webp',
					thumbnail_url: null,
				},
			],
		});
		await flushPromises();

		await wrapper.get('[aria-label="Remove attachment A sunset"]').trigger('click');
		expect(wrapper.findAll('.aloha-composer__attachment')).toHaveLength(1);

		await wrapper.get('textarea').setValue('One left');
		await wrapper.get('form').trigger('submit');
		await flushPromises();

		expect(postCalls(bridge)[0]?.body).toMatchObject({ attachment_ids: ['att-2'] });
	});

});
