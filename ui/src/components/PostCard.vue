<script setup lang="ts">
// SPDX-FileCopyrightText: 2026 Aloha Social contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { computed, ref, watch } from 'vue';
import type { Post } from '../types.js';

// Voting and engagement actions are opt-in: read-only hosts (public
// timelines, signed-out readers) get the plain projection, while a
// signed-in host surface passes allowVoting/allowActions and handles
// the emitted events itself.
const props = withDefaults(defineProps<{ post: Post; allowVoting?: boolean; allowActions?: boolean }>(), {
	allowVoting: false,
	allowActions: false,
});

const emit = defineEmits<{
	vote: [postId: string, choices: number[]];
	favourite: [postId: string];
	bookmark: [postId: string];
	boost: [postId: string];
}>();

const selected = ref<number[]>([]);

watch(() => props.post.id, () => {
	selected.value = [];
});

const canVote = computed(() => (
	props.allowVoting
	&& props.post.poll !== undefined
	&& props.post.poll !== null
	&& props.post.poll.voted !== true
));

const votedLabels = computed(() => {
	const poll = props.post.poll;
	if (!poll || poll.voted !== true || !poll.own_votes || poll.own_votes.length === 0) {
		return null;
	}
	const titles = poll.own_votes
		.map((position) => poll.options[position]?.title)
		.filter((title): title is string => title !== undefined);

	return titles.length > 0 ? titles.join(', ') : null;
});

function toggleOption(index: number, checked: boolean): void {
	if (props.post.poll?.multiple) {
		selected.value = checked
			? [...new Set([...selected.value, index])].sort((a, b) => a - b)
			: selected.value.filter((position) => position !== index);
	} else {
		selected.value = checked ? [index] : [];
	}
}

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
					<label v-if="canVote && !pollEnded" class="aloha-post-card__poll-option">
						<input
							:type="post.poll.multiple ? 'checkbox' : 'radio'"
							:name="`aloha-poll-${post.id}`"
							:value="index"
							:checked="selected.includes(index)"
							@change="toggleOption(index, ($event.target as HTMLInputElement).checked)"
						/>
						{{ option.title }}
					</label>
					<template v-else>{{ option.title }}</template>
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
			<p v-if="votedLabels" class="aloha-post-card__poll-voted">
				You voted for: {{ votedLabels }}
			</p>
			<button
				v-if="canVote && !pollEnded"
				type="button"
				class="aloha-post-card__poll-vote"
				:disabled="selected.length === 0"
				@click="emit('vote', post.id, [...selected].sort((a, b) => a - b))"
			>
				Vote
			</button>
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

		<div v-if="allowActions" class="aloha-post-card__actions">
			<button
				type="button"
				:aria-pressed="post.favourited === true"
				@click="emit('favourite', post.id)"
			>
				{{ post.favourited ? 'Favourited' : 'Favourite' }}
			</button>
			<button
				type="button"
				:aria-pressed="post.bookmarked === true"
				@click="emit('bookmark', post.id)"
			>
				{{ post.bookmarked ? 'Bookmarked' : 'Bookmark' }}
			</button>
			<button
				type="button"
				:aria-pressed="post.boosted === true"
				@click="emit('boost', post.id)"
			>
				{{ post.boosted ? 'Boosted' : 'Boost' }}
			</button>
		</div>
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

.aloha-post-card__actions {
	display: flex;
	gap: 0.5rem;
	margin-top: 0.85rem;
}

.aloha-post-card__actions button {
	padding: 0.4rem 0.9rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	background: var(--aloha-button-background, transparent);
	color: inherit;
	cursor: pointer;
}

.aloha-post-card__actions button[aria-pressed='true'] {
	background: var(--aloha-accent-color, #2457a6);
	color: var(--aloha-accent-text-color, #ffffff);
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

.aloha-post-card__poll-option {
	display: flex;
	align-items: center;
	gap: 0.4rem;
	cursor: pointer;
}

.aloha-post-card__poll-vote {
	margin-top: 0.6rem;
	padding: 0.4rem 0.9rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	background: var(--aloha-button-background, transparent);
	color: inherit;
	cursor: pointer;
}

.aloha-post-card__poll-vote:disabled {
	cursor: not-allowed;
	opacity: 0.6;
}

.aloha-post-card__poll-voted {
	margin: 0.5rem 0 0;
	color: var(--aloha-muted-text, #5f6b7a);
	font-size: 0.875rem;
}

.aloha-post-card__poll-total {
	margin: 0.5rem 0 0;
	color: var(--aloha-muted-text, #5f6b7a);
	font-size: 0.875rem;
}
</style>
