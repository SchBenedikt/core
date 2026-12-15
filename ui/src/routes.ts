/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Core route paths, not host controller paths. Keep the placeholders in the
 * pattern constants so a parity test can compare them with Routes::manifest().
 */
import { CORE_API_VERSION } from './version.js';

const apiBase = `/api/${CORE_API_VERSION}`;

export const coreRoutes = {
	publicTimeline: `${apiBase}/timelines/public`,
	hashtagTimelinePattern: `${apiBase}/timelines/tag/{tag}`,
	hashtagTimeline: (tag: string): string => `${apiBase}/timelines/tag/${encodeURIComponent(tag)}`,
	posts: `${apiBase}/posts`,
	postPattern: `${apiBase}/posts/{id}`,
	post: (id: string): string => `${apiBase}/posts/${encodeURIComponent(id)}`,
	postRepliesPattern: `${apiBase}/posts/{id}/replies`,
	postReplies: (id: string): string => `${apiBase}/posts/${encodeURIComponent(id)}/replies`,
	postPollVotesPattern: `${apiBase}/posts/{id}/poll/votes`,
	postPollVotes: (id: string): string => `${apiBase}/posts/${encodeURIComponent(id)}/poll/votes`,
	postFavouritePattern: `${apiBase}/posts/{id}/favourite`,
	postFavourite: (id: string): string => `${apiBase}/posts/${encodeURIComponent(id)}/favourite`,
	postBookmarkPattern: `${apiBase}/posts/{id}/bookmark`,
	postBookmark: (id: string): string => `${apiBase}/posts/${encodeURIComponent(id)}/bookmark`,
	postBoostPattern: `${apiBase}/posts/{id}/boost`,
	postBoost: (id: string): string => `${apiBase}/posts/${encodeURIComponent(id)}/boost`,
	accountPattern: `${apiBase}/accounts/{id}`,
	account: (id: string): string => `${apiBase}/accounts/${encodeURIComponent(id)}`,
	accountFollowPattern: `${apiBase}/accounts/{id}/follow`,
	accountFollow: (id: string): string => `${apiBase}/accounts/${encodeURIComponent(id)}/follow`,
	notifications: `${apiBase}/notifications`,
	notificationDismissPattern: `${apiBase}/notifications/{id}/dismiss`,
	notificationDismiss: (id: string): string => `${apiBase}/notifications/${encodeURIComponent(id)}/dismiss`,
	notificationsClear: `${apiBase}/notifications/clear`,
	notificationsUnreadCount: `${apiBase}/notifications/unread_count`,
	capabilities: `${apiBase}/capabilities`,
	atprotoFeeds: `${apiBase}/atproto/feeds`,
	atprotoFeedSuggested: `${apiBase}/atproto/feeds/suggested`,
	atprotoFeedTimeline: `${apiBase}/atproto/feeds/timeline`,
	atprotoFeedGenerator: `${apiBase}/atproto/feed-generators`,
} as const;
