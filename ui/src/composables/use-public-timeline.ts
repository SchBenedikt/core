/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { onBeforeUnmount, onMounted, ref, shallowRef, watch, type Ref, type ShallowRef } from 'vue';
import { isUiFailure, UiTransportError, type UiFailure } from '../api-error.js';
import { normalizeTimelineLimit } from '../core-api.js';
import type { Post } from '../types.js';
import { useCoreApi } from './use-core-api.js';

export interface PublicTimelineState {
	readonly posts: Ref<Post[]>;
	readonly loading: Ref<boolean>;
	readonly error: ShallowRef<UiFailure | null>;
	readonly hasMore: Ref<boolean>;
	loadMore(): Promise<void>;
	reload(): Promise<void>;
}

/** Cursor pair for the next page, as the server issued it. */
interface TimelineCursor {
	before: string | null;
	beforeId: string | null;
}

export function usePublicTimeline(limit?: number | Ref<number>, tag?: string | Ref<string>): PublicTimelineState {
	const api = useCoreApi();
	const pageLimitRef = typeof limit === 'object' && limit !== null && 'value' in (limit as object)
		? limit as Ref<number>
		: null;
	const staticLimit = pageLimitRef === null ? normalizeTimelineLimit(limit as number | undefined) : null;
	const tagRef = typeof tag === 'object' && tag !== null && 'value' in (tag as object)
		? tag as Ref<string>
		: null;
	const staticTag = tagRef === null ? (tag as string | undefined)?.trim() ?? '' : '';

	const posts = ref<Post[]>([]);
	// The first render is a loading state, not an empty timeline. The mounted
	// hook starts the request; this avoids a misleading "No posts yet" flash.
	const loading = ref(true);
	const error = shallowRef<UiFailure | null>(null);
	const hasMore = ref(false);
	let disposed = false;
	let started = false;
	let generation = 0;
	let cursor: TimelineCursor | null = null;

	function currentLimit(): number {
		return pageLimitRef === null
			? (staticLimit as number)
			: normalizeTimelineLimit(pageLimitRef.value);
	}

	function currentTag(): string {
		return tagRef === null ? staticTag : (tagRef.value ?? '').trim().replace(/^#/, '');
	}

	async function loadPage(reset: boolean): Promise<void> {
		if (reset) {
			// A reset supersedes any in-flight page: bump the generation so a
			// late response cannot resurrect the previous feed.
			generation++;
			started = true;
		} else if (loading.value || !hasMore.value) {
			return;
		}

		const current = generation;
		const requestCursor = reset ? null : cursor;
		if (!reset && (requestCursor === null || (requestCursor.before === null && requestCursor.beforeId === null))) {
			hasMore.value = false;
			return;
		}

		loading.value = true;
		error.value = null;
		const pageLimit = currentLimit();
		const activeTag = currentTag();

		try {
			const options = requestCursor === null
				? { limit: pageLimit }
				: {
					limit: pageLimit,
					...(requestCursor.before !== null ? { before: requestCursor.before } : {}),
					...(requestCursor.beforeId !== null ? { beforeId: requestCursor.beforeId } : {}),
				};
			const page = activeTag === ''
				? await api.publicTimelinePage(options)
				: await api.hashtagTimelinePage(activeTag, options);

			if (disposed || current !== generation) {
				return;
			}

			posts.value = reset ? page.posts : mergePosts(posts.value, page.posts);
			// The server cursor is authoritative: a short filtered page can
			// still have more, and identical timestamps need the id part.
			cursor = {
				before: page.nextBefore,
				beforeId: page.nextBeforeId,
			};
			hasMore.value = page.hasMore
				&& (page.nextBefore !== null || page.nextBeforeId !== null)
				&& (page.nextBefore !== requestCursor?.before || page.nextBeforeId !== requestCursor?.beforeId);
		} catch (failure) {
			if (!disposed && current === generation) {
				error.value = toFailure(failure);
			}
		} finally {
			if (!disposed && current === generation) {
				loading.value = false;
			}
		}
	}

	onMounted(() => {
		void loadPage(true);
	});

	// A feed-preference change (new tag or page size) resets the list and
	// restarts from the first page instead of paging the old feed further.
	const watched: Ref<string | number>[] = [];
	if (tagRef !== null) {
		watched.push(tagRef as Ref<string | number>);
	}
	if (pageLimitRef !== null) {
		watched.push(pageLimitRef as Ref<string | number>);
	}
	if (watched.length > 0) {
		watch(watched, () => {
			if (!started) {
				return;
			}
			posts.value = [];
			cursor = null;
			hasMore.value = false;
			error.value = null;
			void loadPage(true);
		});
	}

	onBeforeUnmount(() => {
		disposed = true;
		generation++;
	});

	return {
		posts,
		loading,
		error,
		hasMore,
		loadMore: (): Promise<void> => loadPage(false),
		reload: (): Promise<void> => loadPage(true),
	};
}

function mergePosts(existing: Post[], page: Post[]): Post[] {
	const merged = new Map<string, Post>();
	for (const post of existing) {
		merged.set(post.id, post);
	}
	for (const post of page) {
		merged.set(post.id, post);
	}

	return [...merged.values()];
}

function toFailure(error: unknown): UiFailure {
	if (isUiFailure(error)) {
		return error;
	}

	return new UiTransportError();
}
