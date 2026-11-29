/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils';
import {
	CoreApi,
	createAlohaUi,
	FakeHostBridge,
	PostComposer,
} from '../src/index.js';
import { capabilitiesResponse } from './support.js';

describe('CoreApi.capabilities', () => {
	it('reads the feature manifest and the viewer section', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse({
					posts: { enabled: true, reason: null },
					stories: { enabled: false, reason: 'disabled' },
				}),
			},
		});
		const api = new CoreApi(bridge);

		const report = await api.capabilities();

		expect(report.capabilities.version).toBe(1);
		expect(report.capabilities.features.posts).toEqual({ enabled: true, reason: null });
		expect(report.capabilities.features.stories).toEqual({ enabled: false, reason: 'disabled' });
		expect(report.viewer).toEqual({ authenticated: true, scopes: ['read', 'write'] });
		expect(bridge.calls[0]).toEqual({ method: 'GET', path: '/api/v1/capabilities' });
	});

	it('rejects a malformed manifest instead of guessing', async () => {
		const bridge = new FakeHostBridge({
			responses: {
				'GET /api/v1/capabilities': {
					status: 200,
					body: JSON.stringify({ capabilities: { version: 1 }, viewer: {} }),
				},
			},
		});
		const api = new CoreApi(bridge);

		await expect(api.capabilities()).rejects.toMatchObject({ status: 502 });
	});
});

describe('PostComposer capabilities', () => {
	function mountComposer(bridge: FakeHostBridge) {
		return mount(PostComposer, {
			global: { plugins: [createAlohaUi({ bridge })] },
		});
	}

	it('replaces the form with the reason when posts are disabled', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse({
					posts: { enabled: false, reason: 'disabled' },
				}),
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		expect(wrapper.find('form').exists()).toBe(false);
		expect(wrapper.text()).toContain('Posting is not available on this instance.');
		expect(wrapper.text()).toContain('disabled by the instance administrator');
		expect(wrapper.find('textarea').exists()).toBe(false);
	});

	it('explains a missing configuration for a not_configured feature', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse({
					posts: { enabled: false, reason: 'not_configured' },
				}),
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		expect(wrapper.text()).toContain('not configured on this instance');
		expect(wrapper.find('form').exists()).toBe(false);
	});

	it('keeps the form when the manifest enables posts', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
			responses: {
				'GET /api/v1/capabilities': capabilitiesResponse({
					posts: { enabled: true, reason: null },
				}),
				'POST /api/v1/posts': {
					status: 201,
					headers: { 'content-type': 'application/json' },
					body: JSON.stringify({
						post: {
							id: 'new',
							author_id: 'alice',
							content: 'Hello',
							content_warning: null,
							visibility: 'public',
							published_at: '2026-11-11T10:00:00Z',
							deleted_at: null,
						},
					}),
				},
			},
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		expect(wrapper.find('form').exists()).toBe(true);
		expect(wrapper.text()).not.toContain('Posting is not available');
	});

	it('keeps the form when the core has no capabilities endpoint', async () => {
		const bridge = new FakeHostBridge({
			user: { id: 'alice', handle: 'alice' },
		});
		const wrapper = mountComposer(bridge);
		await flushPromises();

		// The failed fetch leaves the manifest unknown; the composer behaves
		// as it did before the endpoint existed.
		expect(wrapper.find('form').exists()).toBe(true);
	});
});
