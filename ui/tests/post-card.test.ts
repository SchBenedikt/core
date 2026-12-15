/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { mount } from '@vue/test-utils';
import { PostCard } from '../src/index.js';
import type { Poll } from '../src/index.js';
import { post } from './support.js';

function poll(overrides: Partial<Poll> = {}): Poll {
	return {
		options: [
			{ title: 'Yes', votes_count: 3 },
			{ title: 'No', votes_count: 1 },
		],
		multiple: false,
		hide_totals: false,
		expires_at: '2999-01-01T00:00:00Z',
		votes_count: 4,
		voters_count: 4,
		...overrides,
	};
}

describe('PostCard poll', () => {
	it('shows per-option percentages and totals for an open poll', () => {
		const wrapper = mount(PostCard, { props: { post: post('one', { poll: poll() }) } });

		expect(wrapper.text()).toContain('75%');
		expect(wrapper.text()).toContain('25%');
		expect(wrapper.text()).toContain('4 votes · 4 voters');
		expect(wrapper.findAll('.aloha-post-card__poll-bar')).toHaveLength(2);
	});

	it('hides totals while a hide_totals poll is still running', () => {
		const wrapper = mount(PostCard, {
			props: { post: post('one', { poll: poll({ hide_totals: true }) }) },
		});

		expect(wrapper.text()).toContain('Yes');
		expect(wrapper.text()).not.toContain('votes');
		expect(wrapper.findAll('.aloha-post-card__poll-bar')).toHaveLength(0);
	});

	it('reveals totals and marks the poll ended after expiry', () => {
		const wrapper = mount(PostCard, {
			props: {
				post: post('one', {
					poll: poll({ hide_totals: true, expires_at: '2020-01-01T00:00:00Z' }),
				}),
			},
		});

		expect(wrapper.text()).toContain('(ended)');
		expect(wrapper.text()).toContain('75%');
		expect(wrapper.text()).toContain('4 votes · 4 voters');
	});
});

describe('PostCard attachments', () => {
	it('renders video and audio attachments as media elements, images as img', () => {
		const wrapper = mount(PostCard, {
			props: {
				post: post('one', {
					attachments: [
						{
							id: 'att-video',
							media_type: 'video',
							mime_type: 'video/mp4',
							width: 640,
							height: 360,
							byte_size: 2048,
							alt_text: 'A clip',
							created_at: '2026-11-11T10:00:00Z',
							url: 'https://social.example/media/clip.mp4',
							thumbnail_url: 'https://social.example/media/clip.jpg',
						},
						{
							id: 'att-audio',
							media_type: 'audio',
							mime_type: 'audio/mpeg',
							width: 0,
							height: 0,
							byte_size: 1024,
							alt_text: 'A song',
							created_at: '2026-11-11T10:00:00Z',
							url: 'https://social.example/media/song.mp3',
							thumbnail_url: null,
						},
						{
							id: 'att-image',
							media_type: 'image',
							mime_type: 'image/webp',
							width: 800,
							height: 600,
							byte_size: 512,
							alt_text: 'A sunset',
							created_at: '2026-11-11T10:00:00Z',
							url: 'https://social.example/media/sunset.webp',
							thumbnail_url: 'https://social.example/media/sunset-thumb.webp',
						},
					],
				}),
			},
		});

		const video = wrapper.get('video');
		expect(video.attributes('src')).toBe('https://social.example/media/clip.mp4');
		expect(video.attributes('poster')).toBe('https://social.example/media/clip.jpg');
		expect(video.attributes('aria-label')).toBe('A clip');
		expect(wrapper.get('audio').attributes('src')).toBe('https://social.example/media/song.mp3');
		const image = wrapper.get('img');
		expect(image.attributes('src')).toBe('https://social.example/media/sunset-thumb.webp');
		expect(image.attributes('alt')).toBe('A sunset');
	});
});

describe('PostCard quote reference', () => {
	it('links an accepted http quote target', () => {
		const wrapper = mount(PostCard, {
			props: {
				post: post('one', {
					quoted_object_id: 'https://remote.example/posts/9',
					quote_state: 'accepted',
				}),
			},
		});

		const link = wrapper.get('.aloha-post-card__quote a');
		expect(link.attributes('href')).toBe('https://remote.example/posts/9');
		expect(link.attributes('target')).toBe('_blank');
		expect(wrapper.text()).toContain('Quoting');
		expect(wrapper.text()).not.toContain('authorization pending');
	});

	it('labels a pending quote authorization', () => {
		const wrapper = mount(PostCard, {
			props: {
				post: post('one', {
					quoted_object_id: 'https://remote.example/posts/9',
					quote_state: 'pending',
				}),
			},
		});

		expect(wrapper.text()).toContain('(authorization pending)');
	});

	it('shows non-http quote ids as plain text without a link', () => {
		const wrapper = mount(PostCard, {
			props: {
				post: post('one', {
					quoted_object_id: 'javascript:alert(1)',
					quote_state: 'revoked',
				}),
			},
		});

		expect(wrapper.find('.aloha-post-card__quote a').exists()).toBe(false);
		expect(wrapper.text()).toContain('javascript:alert(1)');
		expect(wrapper.text()).toContain('(quote revoked)');
	});

	it('renders no quote block without a quoted object', () => {
		const wrapper = mount(PostCard, { props: { post: post('one') } });

		expect(wrapper.find('.aloha-post-card__quote').exists()).toBe(false);
	});
});

describe('PostCard poll voting', () => {
	it('shows no voting controls by default', () => {
		const wrapper = mount(PostCard, { props: { post: post('one', { poll: poll() }) } });

		expect(wrapper.find('.aloha-post-card__poll-vote').exists()).toBe(false);
		expect(wrapper.findAll('input[type="radio"], input[type="checkbox"]')).toHaveLength(0);
	});

	it('emits the chosen single option when voting is allowed', async () => {
		const wrapper = mount(PostCard, {
			props: { post: post('one', { poll: poll() }), allowVoting: true },
		});

		const radios = wrapper.findAll('input[type="radio"]');
		expect(radios).toHaveLength(2);
		expect(wrapper.get('.aloha-post-card__poll-vote').attributes('disabled')).toBeDefined();

		await radios[1]!.setValue(true);
		await wrapper.get('.aloha-post-card__poll-vote').trigger('click');

		expect(wrapper.emitted('vote')?.[0]).toEqual(['one', [1]]);
	});

	it('collects several choices for a multiple poll', async () => {
		const wrapper = mount(PostCard, {
			props: { post: post('one', { poll: poll({ multiple: true }) }), allowVoting: true },
		});

		const checkboxes = wrapper.findAll('input[type="checkbox"]');
		await checkboxes[0]!.setValue(true);
		await checkboxes[1]!.setValue(true);
		await wrapper.get('.aloha-post-card__poll-vote').trigger('click');

		expect(wrapper.emitted('vote')?.[0]).toEqual(['one', [0, 1]]);
	});

	it('shows the voters own choices instead of controls after voting', () => {
		const wrapper = mount(PostCard, {
			props: {
				post: post('one', { poll: poll({ voted: true, own_votes: [1] }) }),
				allowVoting: true,
			},
		});

		expect(wrapper.text()).toContain('You voted for: No');
		expect(wrapper.find('.aloha-post-card__poll-vote').exists()).toBe(false);
		expect(wrapper.findAll('input[type="radio"]')).toHaveLength(0);
	});

	it('offers no voting on an ended poll', () => {
		const wrapper = mount(PostCard, {
			props: {
				post: post('one', { poll: poll({ expires_at: '2020-01-01T00:00:00Z' }) }),
				allowVoting: true,
			},
		});

		expect(wrapper.text()).toContain('(ended)');
		expect(wrapper.find('.aloha-post-card__poll-vote').exists()).toBe(false);
		expect(wrapper.findAll('input[type="radio"]')).toHaveLength(0);
	});
});

describe('PostCard engagement actions', () => {
	it('shows no action buttons by default', () => {
		const wrapper = mount(PostCard, { props: { post: post('one') } });

		expect(wrapper.find('.aloha-post-card__actions').exists()).toBe(false);
	});

	it('emits favourite, bookmark and boost when actions are allowed', async () => {
		const wrapper = mount(PostCard, {
			props: { post: post('one'), allowActions: true },
		});
		const buttons = wrapper.findAll('.aloha-post-card__actions button');

		expect(buttons).toHaveLength(3);
		expect(buttons[0]!.text()).toBe('Favourite');
		expect(buttons[0]!.attributes('aria-pressed')).toBe('false');
		expect(buttons[1]!.text()).toBe('Bookmark');
		expect(buttons[2]!.text()).toBe('Boost');
		expect(buttons[2]!.attributes('aria-pressed')).toBe('false');

		await buttons[0]!.trigger('click');
		await buttons[1]!.trigger('click');
		await buttons[2]!.trigger('click');

		expect(wrapper.emitted('favourite')?.[0]).toEqual(['one']);
		expect(wrapper.emitted('bookmark')?.[0]).toEqual(['one']);
		expect(wrapper.emitted('boost')?.[0]).toEqual(['one']);
	});

	it('shows a locally boosted post as pressed', () => {
		const wrapper = mount(PostCard, {
			props: { post: post('one', { boosted: true }), allowActions: true },
		});
		const buttons = wrapper.findAll('.aloha-post-card__actions button');

		expect(buttons[2]!.text()).toBe('Boosted');
		expect(buttons[2]!.attributes('aria-pressed')).toBe('true');
	});

	it('reflects active engagement flags as pressed', () => {
		const wrapper = mount(PostCard, {
			props: {
				post: post('one', { favourited: true, bookmarked: true }),
				allowActions: true,
			},
		});
		const buttons = wrapper.findAll('.aloha-post-card__actions button');

		expect(buttons[0]!.text()).toBe('Favourited');
		expect(buttons[0]!.attributes('aria-pressed')).toBe('true');
		expect(buttons[1]!.text()).toBe('Bookmarked');
		expect(buttons[1]!.attributes('aria-pressed')).toBe('true');
	});
});
