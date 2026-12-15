/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { UiApiError, UiTransportError, type UiErrorFields } from './api-error.js';
import type { HostBridge } from './host-bridge.js';
import { coreRoutes } from './routes.js';
import type {
	Account,
	AtprotoFeedGenerator,
	AtprotoFeedPage,
	AtprotoFeedSubscription,
	Boost,
	CreatePostInput,
	Notification,
	NotificationPage,
	Poll,
	Post,
	Relationship,
	TimelinePage,
	UiCapabilitiesReport,
	UiCapabilityReason,
	UiFeatureCapability,
	UiResponse,
} from './types.js';

export const DEFAULT_TIMELINE_LIMIT = 20;

export const MAX_TIMELINE_LIMIT = 40;

export const DEFAULT_NOTIFICATION_LIMIT = 20;

export const MAX_NOTIFICATION_LIMIT = 40;

/** Mirrors PostService::MAX_CONTENT_LENGTH for an early, friendly error. */
export const MAX_POST_LENGTH = 5000;

/** Mirrors PostService::MAX_CONTENT_WARNING_LENGTH. */
export const MAX_CONTENT_WARNING_LENGTH = 200;

export interface PublicTimelineOptions {
	limit?: number;
	before?: string;
	/** Tie-breaker of the previous page's last row; sent as `before_id`. */
	beforeId?: string;
}

/**
 * Clamp like the core route does. The backend remains authoritative; this
 * keeps a component's default and the API contract aligned without creating
 * a second validation model.
 */
export function normalizeTimelineLimit(limit: number | undefined): number {
	if (limit === undefined || !Number.isFinite(limit)) {
		return DEFAULT_TIMELINE_LIMIT;
	}

	return Math.min(MAX_TIMELINE_LIMIT, Math.max(1, Math.trunc(limit)));
}

export function normalizeNotificationLimit(limit: number | undefined): number {
	if (limit === undefined || !Number.isFinite(limit)) {
		return DEFAULT_NOTIFICATION_LIMIT;
	}

	return Math.min(MAX_NOTIFICATION_LIMIT, Math.max(1, Math.trunc(limit)));
}

/**
 * Typed reads over the core routes. The bridge is the only transport; this
 * class never calls fetch() and never reads a host global.
 */
export class CoreApi {
	constructor(private readonly bridge: HostBridge) {}

	async publicTimelinePage(options: PublicTimelineOptions = {}): Promise<TimelinePage> {
		return this.timelinePage(coreRoutes.publicTimeline, options);
	}

	async hashtagTimelinePage(tag: string, options: PublicTimelineOptions = {}): Promise<TimelinePage> {
		const normalized = tag.trim().replace(/^#/, '');
		if (normalized === '') {
			throw new UiApiError(400, 'invalid_tag', 'A hashtag is required.');
		}

		return this.timelinePage(coreRoutes.hashtagTimeline(normalized), options);
	}

	async publicTimeline(options: PublicTimelineOptions = {}): Promise<Post[]> {
		return (await this.publicTimelinePage(options)).posts;
	}

	async hashtagTimeline(tag: string, options: PublicTimelineOptions = {}): Promise<Post[]> {
		const normalized = tag.trim().replace(/^#/, '');
		if (normalized === '') {
			throw new UiApiError(400, 'invalid_tag', 'A hashtag is required.');
		}

		return (await this.hashtagTimelinePage(tag, options)).posts;
	}

	async getPostRepliesPage(id: string, options: PublicTimelineOptions = {}): Promise<TimelinePage> {
		if (id === '') {
			throw new UiApiError(400, 'invalid_post_id', 'A post id is required.');
		}

		return this.timelinePage(coreRoutes.postReplies(id), options, 'replies');
	}

	async getPostReplies(id: string, options: PublicTimelineOptions = {}): Promise<Post[]> {
		return (await this.getPostRepliesPage(id, options)).posts;
	}

	async getPost(id: string): Promise<Post> {
		if (id === '') {
			throw new UiApiError(400, 'invalid_post_id', 'A post id is required.');
		}

		const data = await this.request<{ post?: unknown }>({
			method: 'GET',
			path: coreRoutes.post(id),
		});

		if (!isRecord(data) || !isRecord(data.post)) {
			throw new UiApiError(502, 'invalid_response', 'The post response has no post object.');
		}

		return data.post as unknown as Post;
	}

	async getAccount(id: string): Promise<Account> {
		if (id.trim() === '') {
			throw new UiApiError(400, 'invalid_account_id', 'An account id is required.');
		}

		const data = await this.request<{ account?: unknown }>({
			method: 'GET',
			path: coreRoutes.account(id),
		});

		if (!isRecord(data) || !isRecord(data.account)) {
			throw new UiApiError(502, 'invalid_response', 'The account response has no account object.');
		}

		return data.account as unknown as Account;
	}

	async followAccount(id: string): Promise<Relationship> {
		if (id.trim() === '') {
			throw new UiApiError(400, 'invalid_account_id', 'An account id is required.');
		}

		const data = await this.request<{ relationship?: unknown }>({
			method: 'POST',
			path: coreRoutes.accountFollow(id),
		});

		return relationshipFrom(data);
	}

	async unfollowAccount(id: string): Promise<Relationship> {
		if (id.trim() === '') {
			throw new UiApiError(400, 'invalid_account_id', 'An account id is required.');
		}

		const data = await this.request<{ relationship?: unknown }>({
			method: 'DELETE',
			path: coreRoutes.accountFollow(id),
		});

		return relationshipFrom(data);
	}

	async notifications(options: { limit?: number; before?: string; beforeId?: string } = {}): Promise<NotificationPage> {
		const query: Record<string, string> = {
			limit: String(normalizeNotificationLimit(options.limit)),
		};
		if (options.before !== undefined && options.before !== '') {
			query.before = options.before;
		}
		if (options.beforeId !== undefined && options.beforeId !== '') {
			query.before_id = options.beforeId;
		}

		const data = await this.request<{
			notifications?: unknown;
			unread_count?: unknown;
			has_more?: unknown;
			next_before?: unknown;
			next_before_id?: unknown;
		}>({
			method: 'GET',
			path: coreRoutes.notifications,
			query,
		});

		if (!isRecord(data) || !Array.isArray(data.notifications) || typeof data.unread_count !== 'number') {
			throw new UiApiError(502, 'invalid_response', 'The notification response is incomplete.');
		}

		const hasExplicitMore = typeof data.has_more === 'boolean';
		const nextBefore = typeof data.next_before === 'string' && data.next_before !== ''
			? data.next_before
			: null;
		const nextBeforeId = typeof data.next_before_id === 'string' && data.next_before_id !== ''
			? data.next_before_id
			: null;

		return {
			notifications: data.notifications as Notification[],
			unreadCount: data.unread_count,
			// Older cores omit the cursor metadata; fall back to the page
			// length so a host on an old core keeps paging as before.
			hasMore: hasExplicitMore ? data.has_more as boolean : data.notifications.length === normalizeNotificationLimit(options.limit),
			nextBefore,
			nextBeforeId: nextBeforeId ?? nextBefore,
		};
	}

	async dismissNotification(id: string): Promise<void> {
		if (id.trim() === '') {
			throw new UiApiError(400, 'invalid_notification_id', 'A notification id is required.');
		}

		await this.request<void>({
			method: 'POST',
			path: coreRoutes.notificationDismiss(id),
		});
	}

	async clearNotifications(): Promise<number> {
		const data = await this.request<{ cleared?: unknown }>({
			method: 'POST',
			path: coreRoutes.notificationsClear,
		});

		if (!isRecord(data) || typeof data.cleared !== 'number') {
			throw new UiApiError(502, 'invalid_response', 'The clear response has no count.');
		}

		return data.cleared;
	}

	async notificationUnreadCount(): Promise<number> {
		const data = await this.request<{ count?: unknown }>({
			method: 'GET',
			path: coreRoutes.notificationsUnreadCount,
		});

		if (!isRecord(data) || typeof data.count !== 'number') {
			throw new UiApiError(502, 'invalid_response', 'The unread-count response has no count.');
		}

		return data.count;
	}

	/**
	 * The instance feature manifest plus the viewer section. The endpoint is
	 * public; an older core without it answers 404 and the caller treats the
	 * manifest as unknown rather than as "everything off".
	 */
	async capabilities(): Promise<UiCapabilitiesReport> {
		const data = await this.request<unknown>({
			method: 'GET',
			path: coreRoutes.capabilities,
		});

		if (!isRecord(data) || !isRecord(data.capabilities) || !isRecord(data.viewer)) {
			throw new UiApiError(502, 'invalid_response', 'The capabilities response is incomplete.');
		}

		const manifest = data.capabilities;
		const featuresRaw = manifest.features;
		if (typeof manifest.version !== 'number' || !isRecord(featuresRaw)) {
			throw new UiApiError(502, 'invalid_response', 'The capabilities response has no feature map.');
		}

		const features: Record<string, UiFeatureCapability> = {};
		for (const [name, value] of Object.entries(featuresRaw)) {
			if (!isRecord(value) || typeof value.enabled !== 'boolean') {
				throw new UiApiError(502, 'invalid_response', `The capability "${name}" is malformed.`);
			}

			features[name] = {
				enabled: value.enabled,
				reason: typeof value.reason === 'string' ? value.reason as UiCapabilityReason : null,
			};
		}

		const viewerRaw = data.viewer;
		if (typeof viewerRaw.authenticated !== 'boolean' || !Array.isArray(viewerRaw.scopes)) {
			throw new UiApiError(502, 'invalid_response', 'The capabilities viewer section is malformed.');
		}

		return {
			capabilities: {
				version: manifest.version,
				features,
			},
			viewer: {
				authenticated: viewerRaw.authenticated,
				scopes: viewerRaw.scopes.filter((scope): scope is string => typeof scope === 'string'),
			},
		};
	}

	async createPost(input: CreatePostInput): Promise<Post> {
		const content = input.content.trim();
		const length = Array.from(content).length;
		if (length === 0) {
			throw new UiApiError(400, 'invalid_post', 'A post needs text.');
		}
		if (length > MAX_POST_LENGTH) {
			throw new UiApiError(
				400,
				'invalid_post',
				`A post may be at most ${MAX_POST_LENGTH} characters long.`,
			);
		}

		const warning = input.contentWarning?.trim() ?? '';
		if (Array.from(warning).length > MAX_CONTENT_WARNING_LENGTH) {
			throw new UiApiError(
				400,
				'invalid_post',
				`A content warning may be at most ${MAX_CONTENT_WARNING_LENGTH} characters long.`,
			);
		}

		const visibility = input.visibility ?? 'public';
		const recipientIds = [...new Set(
			(input.recipientIds ?? []).map((recipientId) => recipientId.trim()).filter((recipientId) => recipientId !== ''),
		)];
		if (recipientIds.length > 0 && visibility !== 'direct') {
			throw new UiApiError(
				400,
				'invalid_post',
				'Recipients are only used by direct posts.',
				{ recipient_ids: 'Recipients are only used by direct posts.' },
			);
		}
		// A direct reply may omit explicit recipients: the core merges in
		// the parent conversation's participants and still rejects the post
		// when nobody remains. A direct root post has no such fallback.
		const hasReplyTarget = input.inReplyToId !== undefined && input.inReplyToId !== null && input.inReplyToId.trim() !== '';
		if (visibility === 'direct' && recipientIds.length === 0 && !hasReplyTarget) {
			throw new UiApiError(
				400,
				'invalid_post',
				'A direct post needs at least one local recipient.',
				{ recipient_ids: 'A direct post needs at least one local recipient.' },
			);
		}

		const body: Record<string, unknown> = {
			content: input.content,
			visibility,
		};
		if (warning !== '') {
			body.content_warning = warning;
		}
		if (hasReplyTarget) {
			body.in_reply_to_id = input.inReplyToId;
		}
		if (input.replyPolicy !== undefined && input.replyPolicy !== null && input.replyPolicy !== '') {
			body.reply_policy = input.replyPolicy;
		}
		const quotedPostId = input.quotedPostId?.trim() ?? '';
		if (quotedPostId !== '') {
			body.quoted_post_id = quotedPostId;
		}

		// Mirror the core poll bounds (2..4 options of at most 50
		// characters, expiry 300..604800 seconds) so a malformed poll
		// fails here with a field error instead of after a round trip.
		let pollBody: Record<string, unknown> | null = null;
		if (input.poll !== undefined && input.poll !== null) {
			const options = input.poll.options.map((option) => option.trim());
			if (
				options.length < 2
				|| options.length > 4
				|| options.some((option) => option === '' || Array.from(option).length > 50)
			) {
				throw new UiApiError(
					400,
					'invalid_post',
					'A poll needs between 2 and 4 options of at most 50 characters.',
					{ poll: 'A poll needs between 2 and 4 options of at most 50 characters.' },
				);
			}
			const expiresInSeconds = input.poll.expiresInSeconds;
			if (!Number.isInteger(expiresInSeconds) || expiresInSeconds < 300 || expiresInSeconds > 604800) {
				throw new UiApiError(
					400,
					'invalid_post',
					'A poll expiry must be between 300 and 604800 seconds.',
					{ poll: 'A poll expiry must be between 300 and 604800 seconds.' },
				);
			}
			pollBody = {
				options,
				multiple: input.poll.multiple ?? false,
				hide_totals: input.poll.hideTotals ?? false,
				expires_in: expiresInSeconds,
			};
		}
		if (visibility === 'direct' && recipientIds.length > 0) {
			body.recipient_ids = recipientIds;
		}
		if (pollBody !== null) {
			body.poll = pollBody;
		}
		const attachmentIds = [...new Set(
			(input.attachmentIds ?? []).map((attachmentId) => attachmentId.trim()).filter((attachmentId) => attachmentId !== ''),
		)];
		if (attachmentIds.length > 0) {
			body.attachment_ids = attachmentIds;
		}

		const data = await this.request<{ post?: unknown }>({
			method: 'POST',
			path: coreRoutes.posts,
			body,
		});

		if (!isRecord(data) || !isRecord(data.post)) {
			throw new UiApiError(502, 'invalid_response', 'The post response has no post object.');
		}

		return data.post as unknown as Post;
	}

	/**
	 * Vote in a local poll. The core validates the positions (range,
	 * duplicates, single vs multiple choice) and answers the updated
	 * poll projection with `voted`/`own_votes` merged in; an identical
	 * retry is idempotent there, so callers may simply retry.
	 */
	async votePoll(postId: string, choices: number[]): Promise<Poll> {
		if (postId.trim() === '') {
			throw new UiApiError(400, 'invalid_post', 'A poll vote needs a post id.');
		}
		if (
			choices.length === 0
			|| choices.some((choice) => !Number.isInteger(choice) || choice < 0)
		) {
			throw new UiApiError(
				400,
				'invalid_post',
				'choices must be a non-empty list of poll option positions.',
				{ choices: 'choices must be a non-empty list of poll option positions.' },
			);
		}

		const data = await this.request<{ poll?: unknown }>({
			method: 'POST',
			path: coreRoutes.postPollVotes(postId),
			body: { choices },
		});

		if (!isRecord(data) || !isRecord(data.poll)) {
			throw new UiApiError(502, 'invalid_response', 'The poll vote response has no poll object.');
		}

		return data.poll as unknown as Poll;
	}

	/** Favourite a post (idempotent); answers the post with `favourited` set. */
	async favouritePost(postId: string): Promise<Post> {
		return this.engagementPost('POST', coreRoutes.postFavourite(postId));
	}

	/** Remove the viewer's favourite from a post (no-op when absent). */
	async unfavouritePost(postId: string): Promise<Post> {
		return this.engagementPost('DELETE', coreRoutes.postFavourite(postId));
	}

	/** Bookmark a post privately (idempotent); answers with `bookmarked` set. */
	async bookmarkPost(postId: string): Promise<Post> {
		return this.engagementPost('POST', coreRoutes.postBookmark(postId));
	}

	/** Remove the viewer's bookmark from a post (no-op when absent). */
	async unbookmarkPost(postId: string): Promise<Post> {
		return this.engagementPost('DELETE', coreRoutes.postBookmark(postId));
	}

	/** Boost (share) a post; answers the created or stored boost. */
	async boostPost(postId: string): Promise<Boost> {
		const data = await this.request<{ boost?: unknown }>({
			method: 'POST',
			path: coreRoutes.postBoost(postId),
		});

		if (!isRecord(data) || !isRecord(data.boost)) {
			throw new UiApiError(502, 'invalid_response', 'The boost response has no boost object.');
		}

		return data.boost as unknown as Boost;
	}

	/** Remove the viewer's boost from a post (no-op when absent). */
	async unboostPost(postId: string): Promise<void> {
		await this.request({ method: 'DELETE', path: coreRoutes.postBoost(postId) });
	}

	private async engagementPost(method: 'POST' | 'DELETE', path: string): Promise<Post> {
		const data = await this.request<{ post?: unknown }>({ method, path });

		if (!isRecord(data) || !isRecord(data.post)) {
			throw new UiApiError(502, 'invalid_response', 'The engagement response has no post object.');
		}

		return data.post as unknown as Post;
	}

	/**
	 * Saved feed subscriptions for the linked AT identity. Passing
	 * `accountDid` scopes the list to that identity; omitting it returns
	 * every linked identity's feeds so a host can group them.
	 */
	async atprotoFeeds(accountDid?: string): Promise<AtprotoFeedSubscription[]> {
		const data = await this.request<{ feeds?: unknown }>({
			method: 'GET',
			path: coreRoutes.atprotoFeeds,
			...(accountDid === undefined ? {} : { query: { account_did: accountDid } }),
		});

		if (!isRecord(data) || !Array.isArray(data.feeds)) {
			throw new UiApiError(502, 'invalid_response', 'The feed list response has no feeds array.');
		}

		return data.feeds as AtprotoFeedSubscription[];
	}

	/**
	 * Saves a generator. The core resolves it on the AppView first, so an
	 * unknown or non-generator URI fails before anything is stored.
	 */
	async subscribeAtprotoFeed(
		feed: string,
		options: { pinned?: boolean; accountDid?: string } = {},
	): Promise<AtprotoFeedSubscription> {
		if (!feed.startsWith('at://')) {
			throw new UiApiError(400, 'invalid_feed', 'A feed must be an at:// URI.');
		}

		const body: Record<string, unknown> = { feed };
		if (options.pinned !== undefined) {
			body.pinned = options.pinned;
		}
		if (options.accountDid !== undefined && options.accountDid !== '') {
			body.account_did = options.accountDid;
		}

		const data = await this.request<{ feed?: unknown }>({
			method: 'POST',
			path: coreRoutes.atprotoFeeds,
			body,
		});

		if (!isRecord(data) || !isRecord(data.feed)) {
			throw new UiApiError(502, 'invalid_response', 'The subscribe response has no feed object.');
		}

		return data.feed as unknown as AtprotoFeedSubscription;
	}

	async unsubscribeAtprotoFeed(feed: string, accountDid?: string): Promise<void> {
		if (!feed.startsWith('at://')) {
			throw new UiApiError(400, 'invalid_feed', 'A feed must be an at:// URI.');
		}

		const query: Record<string, string> = { uri: feed };
		if (accountDid !== undefined && accountDid !== '') {
			query.account_did = accountDid;
		}

		await this.request<void>({
			method: 'DELETE',
			path: coreRoutes.atprotoFeeds,
			query,
		});
	}

	async atprotoSuggestedFeeds(accountDid?: string): Promise<AtprotoFeedGenerator[]> {
		const data = await this.request<{ feeds?: unknown }>({
			method: 'GET',
			path: coreRoutes.atprotoFeedSuggested,
			...(accountDid === undefined ? {} : { query: { account_did: accountDid } }),
		});

		if (!isRecord(data) || !Array.isArray(data.feeds)) {
			throw new UiApiError(502, 'invalid_response', 'The suggested-feeds response has no feeds array.');
		}

		return data.feeds as AtprotoFeedGenerator[];
	}

	/**
	 * One bounded page of a generator. `cursor` is the AppView's own token;
	 * the UI passes it back unchanged on the next page.
	 */
	async atprotoFeedTimeline(
		feed: string,
		options: { limit?: number; cursor?: string; accountDid?: string } = {},
	): Promise<AtprotoFeedPage> {
		if (!feed.startsWith('at://')) {
			throw new UiApiError(400, 'invalid_feed', 'A feed must be an at:// URI.');
		}

		const query: Record<string, string> = { feed };
		if (options.limit !== undefined) {
			query.limit = String(Math.min(MAX_TIMELINE_LIMIT, Math.max(1, Math.trunc(options.limit))));
		}
		if (options.cursor !== undefined && options.cursor !== '') {
			query.cursor = options.cursor;
		}
		if (options.accountDid !== undefined && options.accountDid !== '') {
			query.account_did = options.accountDid;
		}

		const data = await this.request<{ feed?: unknown; cursor?: unknown }>({
			method: 'GET',
			path: coreRoutes.atprotoFeedTimeline,
			query,
		});

		if (!isRecord(data) || !Array.isArray(data.feed)) {
			throw new UiApiError(502, 'invalid_response', 'The feed timeline response has no feed array.');
		}

		return {
			feed: data.feed as AtprotoFeedPage['feed'],
			cursor: typeof data.cursor === 'string' ? data.cursor : null,
		};
	}

	/** Resolves a generator without subscribing — the preview card. */
	async atprotoFeedGenerator(feed: string, accountDid?: string): Promise<AtprotoFeedGenerator> {
		if (!feed.startsWith('at://')) {
			throw new UiApiError(400, 'invalid_feed', 'A feed must be an at:// URI.');
		}

		const query: Record<string, string> = { uri: feed };
		if (accountDid !== undefined && accountDid !== '') {
			query.account_did = accountDid;
		}

		const data = await this.request<{ feed?: unknown }>({
			method: 'GET',
			path: coreRoutes.atprotoFeedGenerator,
			query,
		});

		if (!isRecord(data) || !isRecord(data.feed)) {
			throw new UiApiError(502, 'invalid_response', 'The generator response has no feed object.');
		}

		return data.feed as unknown as AtprotoFeedGenerator;
	}

	private async timelinePage(path: string, options: PublicTimelineOptions, key: 'posts' | 'replies' = 'posts'): Promise<TimelinePage> {
		const query: Record<string, string> = {
			limit: String(normalizeTimelineLimit(options.limit)),
		};

		if (options.before !== undefined && options.before !== '') {
			query.before = options.before;
		}
		if (options.beforeId !== undefined && options.beforeId !== '') {
			query.before_id = options.beforeId;
		}

		const data = await this.request<{
			posts?: unknown;
			replies?: unknown;
			has_more?: unknown;
			next_before?: unknown;
			next_before_id?: unknown;
		}>({
			method: 'GET',
			path,
			query,
		});

		const raw = data?.[key];
		if (!data || !Array.isArray(raw)) {
			throw new UiApiError(502, 'invalid_response', 'The timeline response has no posts array.');
		}

		const posts = raw as Post[];
		const nextBefore = typeof data.next_before === 'string' && data.next_before !== ''
			? data.next_before
			: null;
		const nextBeforeId = typeof data.next_before_id === 'string' && data.next_before_id !== ''
			? data.next_before_id
			: null;
		const hasExplicitMore = typeof data.has_more === 'boolean';

		return {
			posts,
			// Older cores omit the cursor metadata. Fall back to the last
			// row's timestamp/id so an old core still pages, knowing the
			// identical-timestamp seam stays with that core.
			hasMore: hasExplicitMore
				? data.has_more as boolean
				: posts.length === normalizeTimelineLimit(options.limit),
			nextBefore: nextBefore ?? (hasExplicitMore ? null : posts.at(-1)?.published_at ?? null),
			nextBeforeId: nextBeforeId
				?? (hasExplicitMore ? null : posts.at(-1)?.id ?? null),
		};
	}

	private async timeline(path: string, options: PublicTimelineOptions): Promise<Post[]> {
		return (await this.timelinePage(path, options)).posts;
	}

	private async request<T>(request: {
		method: 'GET' | 'POST' | 'DELETE';
		path: string;
		query?: Record<string, string>;
		body?: unknown;
	}): Promise<T> {
		let response: UiResponse;

		try {
			response = await this.bridge.request(request);
		} catch {
			// A host transport error can contain a URL or header detail. The UI
			// gets one stable message and never receives the host's exception.
			throw new UiTransportError();
		}

		if (response.status < 200 || response.status >= 300) {
			throw parseErrorResponse(response);
		}

		if (response.body === '') {
			return undefined as T;
		}

		let decoded: unknown;
		try {
			decoded = JSON.parse(response.body);
		} catch {
			throw new UiApiError(502, 'invalid_response', 'The server returned invalid JSON.');
		}

		return decoded as T;
	}
}

function relationshipFrom(data: unknown): Relationship {
	if (!isRecord(data) || !isRecord(data.relationship)) {
		throw new UiApiError(502, 'invalid_response', 'The relationship response is missing.');
	}

	const relationship = data.relationship;
	if (typeof relationship.following !== 'boolean'
		|| typeof relationship.followed_by !== 'boolean'
		|| typeof relationship.blocking !== 'boolean'
		|| typeof relationship.muting !== 'boolean'
	) {
		throw new UiApiError(502, 'invalid_response', 'The relationship response is incomplete.');
	}

	return {
		following: relationship.following,
		followed_by: relationship.followed_by,
		blocking: relationship.blocking,
		muting: relationship.muting,
	};
}

function parseErrorResponse(response: UiResponse): UiApiError {
	let body: unknown;

	try {
		body = JSON.parse(response.body);
	} catch {
		return new UiApiError(response.status, 'http_error', `The request failed with status ${response.status}.`);
	}

	const error = isRecord(body) && isRecord(body.error) ? body.error : null;
	const code = typeof error?.code === 'string' && error.code !== '' ? error.code : 'http_error';
	const message = typeof error?.message === 'string' && error.message !== ''
		? error.message
		: `The request failed with status ${response.status}.`;
	const fields = isRecord(error?.fields) ? stringFields(error.fields) : {};

	return new UiApiError(response.status, code, message, fields);
}

function stringFields(value: Record<string, unknown>): UiErrorFields {
	const fields: UiErrorFields = {};

	for (const [key, item] of Object.entries(value)) {
		if (typeof item === 'string') {
			fields[key] = item;
		}
	}

	return fields;
}

function isRecord(value: unknown): value is Record<string, unknown> {
	return typeof value === 'object' && value !== null && !Array.isArray(value);
}
