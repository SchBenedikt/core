/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { onBeforeUnmount, onMounted, ref, shallowRef, watch, type Ref, type ShallowRef } from 'vue';
import type { UiFailure } from '../api-error.js';
import { normalizeNotificationLimit } from '../core-api.js';
import { toUiFailure } from '../failures.js';
import type { Notification } from '../types.js';
import { useCoreApi } from './use-core-api.js';

export interface NotificationsState {
	readonly notifications: Ref<Notification[]>;
	readonly unreadCount: Ref<number>;
	readonly loading: Ref<boolean>;
	readonly mutating: Ref<boolean>;
	readonly error: ShallowRef<UiFailure | null>;
	readonly hasMore: Ref<boolean>;
	loadMore(): Promise<void>;
	reload(): Promise<void>;
	dismiss(id: string): Promise<void>;
	clear(): Promise<void>;
}

/**
 * The first page of unread notifications. The cursor is the server-issued
 * `next_before`/`next_before_id` pair; `hasMore` comes from the server, so
 * a short filtered page does not end the list. A generation guard stops a
 * late page from resurrecting rows a dismiss/clear already removed, and
 * disabling the screen resets the list so re-enabling reloads fresh.
 */
export function useNotifications(limit?: number, enabled?: Ref<boolean>): NotificationsState {
	const api = useCoreApi();
	const pageLimit = normalizeNotificationLimit(limit);
	const notifications = ref<Notification[]>([]);
	const unreadCount = ref(0);
	const loading = ref(true);
	const mutating = ref(false);
	const error = shallowRef<UiFailure | null>(null);
	const hasMore = ref(false);
	let disposed = false;
	let started = false;
	let generation = 0;
	let cursor: { before: string | null; beforeId: string | null } | null = null;

	function resetState(): void {
		generation++;
		notifications.value = [];
		unreadCount.value = 0;
		hasMore.value = false;
		error.value = null;
		cursor = null;
		started = false;
		loading.value = true;
	}

	async function loadPage(reset: boolean): Promise<void> {
		if (reset) {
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

		try {
			const page = await api.notifications(
				requestCursor === null
					? { limit: pageLimit }
					: {
						limit: pageLimit,
						...(requestCursor.before !== null ? { before: requestCursor.before } : {}),
						...(requestCursor.beforeId !== null ? { beforeId: requestCursor.beforeId } : {}),
					},
			);

			if (disposed || current !== generation) {
				return;
			}

			notifications.value = reset
				? page.notifications
				: mergeNotifications(notifications.value, page.notifications);
			unreadCount.value = page.unreadCount;
			cursor = { before: page.nextBefore, beforeId: page.nextBeforeId };
			hasMore.value = page.hasMore
				&& (page.nextBefore !== null || page.nextBeforeId !== null)
				&& (page.nextBefore !== requestCursor?.before || page.nextBeforeId !== requestCursor?.beforeId);
		} catch (failure) {
			if (!disposed && current === generation) {
				error.value = toUiFailure(failure);
			}
		} finally {
			if (!disposed && current === generation) {
				loading.value = false;
			}
		}
	}

	async function dismiss(id: string): Promise<void> {
		if (mutating.value) {
			return;
		}

		// Invalidate any in-flight page first: it would otherwise resurrect
		// the dismissed row (or the old count) when it lands.
		generation++;
		const generationAtDismiss = generation;

		mutating.value = true;
		error.value = null;

		try {
			await api.dismissNotification(id);
			if (disposed || generation !== generationAtDismiss) {
				return;
			}

			const present = notifications.value.some((notification) => notification.id === id);
			notifications.value = notifications.value.filter((notification) => notification.id !== id);
			if (present) {
				unreadCount.value = Math.max(0, unreadCount.value - 1);
			}
		} catch (failure) {
			if (!disposed && generation === generationAtDismiss) {
				error.value = toUiFailure(failure);
			}
		} finally {
			mutating.value = false;
		}
	}

	async function clear(): Promise<void> {
		if (mutating.value) {
			return;
		}

		generation++;

		mutating.value = true;
		error.value = null;

		try {
			await api.clearNotifications();
			if (disposed) {
				return;
			}

			notifications.value = [];
			unreadCount.value = 0;
			hasMore.value = false;
			cursor = null;
		} catch (failure) {
			if (!disposed) {
				error.value = toUiFailure(failure);
			}
		} finally {
			mutating.value = false;
		}
	}

	if (enabled === undefined) {
		onMounted(() => {
			void loadPage(true);
		});
	} else {
		// The screen checks the host session first. Waiting keeps an anonymous
		// page from making a request that can only answer 401. Disabling
		// resets the list, so a later enable reloads instead of showing the
		// previous session's rows.
		watch(enabled, (active) => {
			if (active) {
				void loadPage(true);
			} else if (started) {
				resetState();
			}
		}, { immediate: true });
	}

	onBeforeUnmount(() => {
		disposed = true;
		generation++;
	});

	return {
		notifications,
		unreadCount,
		loading,
		mutating,
		error,
		hasMore,
		loadMore: (): Promise<void> => loadPage(false),
		reload: (): Promise<void> => loadPage(true),
		dismiss,
		clear,
	};
}

function mergeNotifications(existing: Notification[], page: Notification[]): Notification[] {
	const merged = new Map<string, Notification>();
	for (const notification of existing) {
		merged.set(notification.id, notification);
	}
	for (const notification of page) {
		merged.set(notification.id, notification);
	}

	return [...merged.values()];
}
