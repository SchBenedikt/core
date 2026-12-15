<script setup lang="ts">
// SPDX-FileCopyrightText: 2026 Aloha Social contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { computed } from 'vue';
import type { Post } from '../types.js';

const props = defineProps<{ post: Post }>();

const formattedDate = computed(() => formatDate(props.post.published_at));

// Poll totals stay hidden until expiry when the author chose
// hide_totals (Mastodon semantics); the counts still arrive in
// the payload, so the UI is the last line that can honour it.
const pollEnded = computed(() => {
	const poll = props.post.poll;
	if (!poll) {
		return false;
	}
	const expires = new Date(poll.expires_at).getTime();
	return !Number.isNaN(expires) && expires <= Date.now();
});
const showPollTotals = computed(() => {
	const poll = props.post.poll;
	return poll !== undefined && poll !== null && (!poll.hide_totals || pollEnded.value);
});

const quotedObjectId = computed(() => props.post.quoted_object_id?.trim() ?? '');
const quoteIsLink = computed(() => /^https?:\/\//i.test(quotedObjectId.value));
const quoteStateLabel = computed(() => {
	switch (props.post.quote_state) {
		case 'pending':
			return 'authorization pending';
		case 'rejected':
			return 'quote rejected';
		case 'revoked':
			return 'quote revoked';
		default:
			return null;
	}
});

function pollPercent(votes: number): number {
	const poll = props.post.poll;
	if (!poll || poll.votes_count <= 0) {
		return 0;
	}
	return Math.round((votes / poll.votes_count) * 100);
}

function formatDate(value: string): string {
	const date = new Date(value);
	if (Number.isNaN(date.getTime())) {
		return value;
	}

	return new Intl.DateTimeFormat(undefined, {
		year: 'numeric',
		month: 'short',
		day: 'numeric',
		hour: '2-digit',
		minute: '2-digit',
	}).format(date);
}
</script>

<template>
	<article class="aloha-post-card" :aria-label="`Post by ${post.author_id}`">
		<header class="aloha-post-card__header">
			<span class="aloha-post-card__author">@{{ post.author_id }}</span>
			<time class="aloha-post-card__time" :datetime="post.published_at">{{ formattedDate }}</time>
		</header>

		<details v-if="post.content_warning" class="aloha-post-card__warning">
			<summary>Content warning: {{ post.content_warning }}</summary>
			<p class="aloha-post-card__content">{{ post.content }}</p>
		</details>
		<p v-else class="aloha-post-card__content">{{ post.content }}</p>

		<p v-if="quotedObjectId" class="aloha-post-card__quote">
			<span>Quoting</span>
			<a
				v-if="quoteIsLink"
				:href="quotedObjectId"
				target="_blank"
				rel="noopener noreferrer"
			>{{ quotedObjectId }}</a>
			<span v-else>{{ quotedObjectId }}</span>
			<span v-if="quoteStateLabel">({{ quoteStateLabel }})</span>
		</p>

		<fieldset v-if="post.poll" class="aloha-post-card__poll">
			<legend>
				{{ post.poll.multiple ? 'Poll (multiple choice)' : 'Poll' }}<span v-if="pollEnded"> (ended)</span>
			</legend>
			<ul>
				<li v-for="(option, index) in post.poll.options" :key="index">
					{{ option.title }}
					<template v-if="showPollTotals">
						<span>({{ option.votes_count }} votes, {{ pollPercent(option.votes_count) }}%)</span>
						<span
							v-if="post.poll.votes_count > 0"
							class="aloha-post-card__poll-bar"
							role="presentation"
							:style="{ width: `${pollPercent(option.votes_count)}%` }"
						/>
					</template>
				</li>
			</ul>
			<p v-if="showPollTotals" class="aloha-post-card__poll-total">
				{{ post.poll.votes_count }} votes · {{ post.poll.voters_count }} voters
			</p>
		</fieldset>

		<ul v-if="post.attachments?.length" class="aloha-post-card__attachments" aria-label="Attachments">
			<li v-for="attachment in post.attachments" :key="attachment.id">
				<video
					v-if="attachment.media_type === 'video'"
					:src="attachment.url"
					:poster="attachment.thumbnail_url ?? undefined"
					:aria-label="attachment.alt_text ?? undefined"
					controls
					preload="none"
				/>
				<audio
					v-else-if="attachment.media_type === 'audio'"
					:src="attachment.url"
					:aria-label="attachment.alt_text ?? undefined"
					controls
					preload="none"
				/>
				<img
					v-else
					:src="attachment.thumbnail_url ?? attachment.url"
					:alt="attachment.alt_text ?? ''"
					loading="lazy"
					decoding="async"
				/>
			</li>
		</ul>
	</article>
</template>

<style scoped>
.aloha-post-card {
	background: var(--aloha-post-background, transparent);
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	padding: 1rem;
}

.aloha-post-card__header {
	display: flex;
	flex-wrap: wrap;
	gap: 0.5rem 1rem;
	align-items: baseline;
	margin-bottom: 0.75rem;
}

.aloha-post-card__author {
	font-weight: 700;
	overflow-wrap: anywhere;
}

.aloha-post-card__time {
	color: var(--aloha-muted-text, #5f6b7a);
	font-size: 0.875rem;
}

.aloha-post-card__content {
	margin: 0;
	overflow-wrap: anywhere;
	white-space: pre-wrap;
}

.aloha-post-card__warning {
	margin: 0;
}

.aloha-post-card__warning summary {
	cursor: pointer;
	font-weight: 600;
}

.aloha-post-card__warning .aloha-post-card__content {
	margin-top: 0.75rem;
}

.aloha-post-card__quote {
	display: flex;
	flex-wrap: wrap;
	gap: 0.4rem;
	margin: 0.75rem 0 0;
	padding: 0.6rem 0.75rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	color: var(--aloha-muted-text, #5f6b7a);
	font-size: 0.875rem;
	overflow-wrap: anywhere;
}

.aloha-post-card__poll {
	margin: 1rem 0 0;
	padding: 0.75rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
}

.aloha-post-card__poll ul {
	margin: 0;
	padding-left: 1.25rem;
}

.aloha-post-card__attachments {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr));
	gap: 0.5rem;
	list-style: none;
	margin: 1rem 0 0;
	padding: 0;
}

.aloha-post-card__attachments img,
.aloha-post-card__attachments video,
.aloha-post-card__attachments audio {
	display: block;
	width: 100%;
	height: auto;
	border-radius: 0.5rem;
}

.aloha-post-card__poll-bar {
	display: block;
	height: 0.375rem;
	margin-top: 0.25rem;
	border-radius: 999px;
	background: var(--aloha-accent-color, #2457a6);
}

.aloha-post-card__poll-total {
	margin: 0.5rem 0 0;
	color: var(--aloha-muted-text, #5f6b7a);
	font-size: 0.875rem;
}
</style>
