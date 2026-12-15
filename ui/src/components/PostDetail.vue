<script setup lang="ts">
// SPDX-FileCopyrightText: 2026 Aloha Social contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { computed, ref } from 'vue';
import { usePostDetail } from '../composables/use-post-detail.js';
import { useCoreApi } from '../composables/use-core-api.js';
import { toUiFailure } from '../failures.js';
import PostCard from './PostCard.vue';
import PostComposer from './PostComposer.vue';

const props = defineProps<{ postId: string }>();
const detail = usePostDetail(computed(() => props.postId));
const { post, loading, error, reload, replies, repliesLoading, repliesError, hasMoreReplies, reloadReplies, loadMoreReplies } = detail;
const replying = ref(false);
const quoting = ref(false);
const api = useCoreApi();
const actionError = ref<string | null>(null);

async function onFavouriteToggle(postId: string): Promise<void> {
	actionError.value = null;
	try {
		post.value = post.value?.favourited === true
			? await api.unfavouritePost(postId)
			: await api.favouritePost(postId);
	} catch (failure) {
		actionError.value = toUiFailure(failure).message;
	}
}

async function onBookmarkToggle(postId: string): Promise<void> {
	actionError.value = null;
	try {
		post.value = post.value?.bookmarked === true
			? await api.unbookmarkPost(postId)
			: await api.bookmarkPost(postId);
	} catch (failure) {
		actionError.value = toUiFailure(failure).message;
	}
}

async function onBoostToggle(postId: string): Promise<void> {
	actionError.value = null;
	const current = post.value;
	if (current === null) {
		return;
	}
	try {
		if (current.boosted === true) {
			await api.unboostPost(postId);
			post.value = { ...current, boosted: false };
		} else {
			await api.boostPost(postId);
			post.value = { ...current, boosted: true };
		}
	} catch (failure) {
		actionError.value = toUiFailure(failure).message;
	}
}

async function onVote(postId: string, choices: number[]): Promise<void> {
	actionError.value = null;
	try {
		await api.votePoll(postId, choices);
		await reload();
	} catch (failure) {
		actionError.value = toUiFailure(failure).message;
	}
}

async function onComposerCreated(): Promise<void> {
	const wasReply = replying.value;
	replying.value = false;
	quoting.value = false;
	if (wasReply) {
		await reloadReplies();
	}
}
</script>

<template>
	<section class="aloha-post-detail" aria-label="Post detail" :aria-busy="loading">
		<p v-if="loading && post === null" class="aloha-post-detail__status" role="status" aria-live="polite">
			Loading post…
		</p>

		<div v-else-if="error && post === null" class="aloha-post-detail__error" role="alert">
			<p>{{ error.message }}</p>
			<button type="button" :disabled="loading" @click="reload">Try again</button>
		</div>

		<p v-else-if="post === null" class="aloha-post-detail__status" role="status" aria-live="polite">
			Post not found.
		</p>

		<template v-else>
			<PostCard :post="post" allow-voting allow-actions @vote="onVote" @favourite="onFavouriteToggle" @bookmark="onBookmarkToggle" @boost="onBoostToggle" />
			<p v-if="actionError" class="aloha-post-detail__error" role="alert">
				{{ actionError }}
			</p>

			<div v-if="!replying && !quoting" class="aloha-post-detail__actions">
				<button
					type="button"
					class="aloha-post-detail__reply-toggle"
					@click="replying = true"
				>
					Reply
				</button>
				<button
					type="button"
					class="aloha-post-detail__quote-toggle"
					@click="quoting = true"
				>
					Quote
				</button>
			</div>
			<PostComposer
				v-else
				:in-reply-to-id="replying ? post.id : null"
				:quoted-post-id="quoting ? post.id : null"
				@created="onComposerCreated"
				@cancel-reply="replying = false"
				@cancel-quote="quoting = false"
			/>

			<section class="aloha-post-detail__replies" aria-label="Replies">
				<h3>Replies</h3>
				<p v-if="repliesLoading && replies.length === 0" class="aloha-post-detail__status" role="status" aria-live="polite">
					Loading replies…
				</p>
				<div v-else-if="repliesError && replies.length === 0" class="aloha-post-detail__error" role="alert">
					<p>{{ repliesError.message }}</p>
					<button type="button" :disabled="repliesLoading" @click="reloadReplies">Try again</button>
				</div>
				<p v-else-if="replies.length === 0" class="aloha-post-detail__status" role="status" aria-live="polite">
					No replies yet.
				</p>
				<template v-else>
					<PostCard v-for="reply in replies" :key="reply.id" :post="reply" />
					<p v-if="repliesError" class="aloha-post-detail__error" role="alert">
						{{ repliesError.message }}
						<button type="button" :disabled="repliesLoading" @click="reloadReplies">Try again</button>
					</p>
					<button
						v-if="hasMoreReplies"
						type="button"
						class="aloha-post-detail__more"
						:disabled="repliesLoading"
						@click="loadMoreReplies"
					>
						{{ repliesLoading ? 'Loading…' : 'Load more replies' }}
					</button>
				</template>
			</section>

			<p v-if="error" class="aloha-post-detail__error" role="alert">
				{{ error.message }}
				<button type="button" :disabled="loading" @click="reload">Try again</button>
			</p>
		</template>
	</section>
</template>

<style scoped>
.aloha-post-detail {
	display: grid;
	gap: 1rem;
}

.aloha-post-detail__status,
.aloha-post-detail__error {
	margin: 0;
	color: var(--aloha-muted-text, #5f6b7a);
}

.aloha-post-detail__error {
	color: var(--aloha-error-text, #9f1d20);
}

.aloha-post-detail__error button {
	margin-left: 0.5rem;
	padding: 0.5rem 0.9rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	background: var(--aloha-button-background, transparent);
	cursor: pointer;
}

.aloha-post-detail__error button:disabled {
	cursor: wait;
	opacity: 0.65;
}

.aloha-post-detail__replies {
	margin-top: 1rem;
}

.aloha-post-detail__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 0.5rem;
	margin-top: 0.75rem;
}

.aloha-post-detail__reply-toggle,
.aloha-post-detail__quote-toggle {
	padding: 0.5rem 0.9rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	background: var(--aloha-button-background, transparent);
	cursor: pointer;
}

.aloha-post-detail__reply-toggle:focus-visible,
.aloha-post-detail__quote-toggle:focus-visible {
	outline: 2px solid var(--aloha-focus-color, #2457a6);
	outline-offset: 2px;
}

.aloha-post-detail__replies h3 {
	margin: 0 0 0.75rem;
	font-size: 1rem;
}

.aloha-post-detail__more {
	margin-top: 0.75rem;
	padding: 0.5rem 0.9rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	background: var(--aloha-button-background, transparent);
	cursor: pointer;
}

.aloha-post-detail__more:disabled {
	cursor: wait;
	opacity: 0.65;
}

.aloha-post-detail__more:focus-visible {
	outline: 2px solid var(--aloha-focus-color, #2457a6);
	outline-offset: 2px;
}

.aloha-post-detail__error button:focus-visible {
	outline: 2px solid var(--aloha-focus-color, #2457a6);
	outline-offset: 2px;
}
</style>
