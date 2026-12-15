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
