/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import {
	onBeforeUnmount,
	ref,
	shallowRef,
	toValue,
	watch,
	type MaybeRefOrGetter,
	type Ref,
	type ShallowRef,
} from 'vue';
import { isUiFailure, UiTransportError, type UiFailure } from '../api-error.js';
import type { Post } from '../types.js';
import { useCoreApi } from './use-core-api.js';

export interface PostDetailState {
	readonly post: Ref<Post | null>;
	readonly loading: Ref<boolean>;
	readonly error: ShallowRef<UiFailure | null>;
	readonly replies: Ref<Post[]>;
	readonly repliesLoading: Ref<boolean>;
	readonly repliesError: ShallowRef<UiFailure | null>;
	readonly hasMoreReplies: Ref<boolean>;
	reload(): Promise<void>;
	reloadReplies(): Promise<void>;
	loadMoreReplies(): Promise<void>;
}

/**
 * Loads one post by its opaque core id, plus its direct replies.
 * The routes are public, so a signed-out reader gets the same
 * projection as the timeline; the composable still leaves 401
 * handling to the host bridge and never navigates on its own.
 *
 * Replies load independently of the post: a replies failure
 * surfaces beside the thread instead of blanking a post that
 * loaded fine. Request ids make prop changes safe: a late
 * response for the previous post id cannot overwrite the new
 * detail view (post and replies tracked separately).
 */
export function usePostDetail(postId: MaybeRefOrGetter<string>): PostDetailState {
	const api = useCoreApi();
	const post = ref<Post | null>(null);
	// Start in the loading state so the first render does not flash an empty
	// detail page before the route answers.
	const loading = ref(true);
	const error = shallowRef<UiFailure | null>(null);
	const replies = ref<Post[]>([]);
	const repliesLoading = ref(true);
	const repliesError = shallowRef<UiFailure | null>(null);
	const hasMoreReplies = ref(false);
	let disposed = false;
	let requestId = 0;
	let repliesRequestId = 0;
	let nextBefore: string | null = null;
	let nextBeforeId: string | null = null;

	async function loadReplies(append: boolean): Promise<void> {
		const currentRequest = ++repliesRequestId;
		const id = toValue(postId);

		repliesLoading.value = true;
		repliesError.value = null;
		if (!append) {
			replies.value = [];
			hasMoreReplies.value = false;
			nextBefore = null;
			nextBeforeId = null;
		}

		try {
			const options = append ? {
				...(nextBefore !== null ? { before: nextBefore } : {}),
				...(nextBeforeId !== null ? { beforeId: nextBeforeId } : {}),
			} : {};
			const page = await api.getPostRepliesPage(id, options);
			if (disposed || currentRequest !== repliesRequestId) {
				return;
			}

			replies.value = append ? [...replies.value, ...page.posts] : page.posts;
			hasMoreReplies.value = page.hasMore;
			nextBefore = page.nextBefore;
			nextBeforeId = page.nextBeforeId;
		} catch (failure) {
			if (!disposed && currentRequest === repliesRequestId) {
				repliesError.value = toFailure(failure);
			}
		} finally {
			if (!disposed && currentRequest === repliesRequestId) {
				repliesLoading.value = false;
			}
		}
	}

	async function load(): Promise<void> {
		const currentRequest = ++requestId;
		const id = toValue(postId);

		loading.value = true;
		error.value = null;
		post.value = null;
		void loadReplies(false);

		try {
			const loaded = await api.getPost(id);
			if (disposed || currentRequest !== requestId) {
				return;
			}

			post.value = loaded;
		} catch (failure) {
			if (!disposed && currentRequest === requestId) {
				error.value = toFailure(failure);
			}
		} finally {
			if (!disposed && currentRequest === requestId) {
				loading.value = false;
			}
		}
	}

	watch(() => toValue(postId), () => {
		void load();
	}, { immediate: true });

	onBeforeUnmount(() => {
		disposed = true;
		requestId++;
		repliesRequestId++;
	});

	return {
		post,
		loading,
		error,
		replies,
		repliesLoading,
		repliesError,
		hasMoreReplies,
		reload: load,
		reloadReplies: () => loadReplies(false),
		loadMoreReplies: () => loadReplies(true),
	};
}

function toFailure(error: unknown): UiFailure {
	if (isUiFailure(error)) {
		return error;
	}

	return new UiTransportError();
}
