/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export interface UiUser {
	id: string;
	handle: string;
	displayName?: string;
}

export type UiMethod = 'GET' | 'POST' | 'DELETE';

export interface UiRequest {
	method: UiMethod;
	path: string;
	query?: Record<string, string>;
	body?: unknown;
}

export interface UiResponse {
	status: number;
	headers: Record<string, string>;
	body: string;
}

export interface UiCapabilities {
	media: boolean;
	atproto: boolean;
}

export type PostVisibility = 'public' | 'unlisted' | 'followers' | 'direct';

export interface Relationship {
	following: boolean;
	followed_by: boolean;
	blocking: boolean;
	muting: boolean;
}

export interface Account {
	id: string;
	handle: string;
	display_name: string;
	url: string;
	followers_count: number;
	following_count: number;
	relationship: Relationship | null;
}

export type NotificationType = 'favourite' | 'follow' | 'mention' | 'reblog';

export interface Notification {
	id: string;
	type: NotificationType;
	actor_id: string;
	post_id: string | null;
	created_at: string;
	read: boolean;
}

export interface NotificationPage {
	notifications: Notification[];
	unreadCount: number;
	/** True while the server has more rows behind the returned page. */
	hasMore: boolean;
	/** Cursor (notification id) for the next page; pass as `before`. */
	nextBefore: string | null;
	/** Tie-breaker cursor for the next page; pass as `before_id`. */
	nextBeforeId: string | null;
}

/**
 * One server-paged timeline page. `nextBefore`/`nextBeforeId` are the
 * cursor pair for the next request (sent back unchanged as `before` and
 * `before_id`); `hasMore` is authoritative, a short page is not.
 */
export interface TimelinePage {
	posts: Post[];
	hasMore: boolean;
	nextBefore: string | null;
	nextBeforeId: string | null;
}

/**
 * A poll to attach to a new post. `expiresInSeconds` is required by the
 * core (300..604800) and counts from creation.
 */
export interface PollInput {
	options: string[];
	multiple?: boolean;
	hideTotals?: boolean;
	expiresInSeconds: number;
}

export interface CreatePostInput {
	content: string;
	visibility?: PostVisibility;
	contentWarning?: string | null;
	inReplyToId?: string | null;
	/** A poll to attach; omitted or null creates a poll-less post. */
	poll?: PollInput | null | undefined;
	/**
	 * Uploaded attachment ids to attach. Uploading stays with the host
	 * (its picker and bridge handle the multipart upload); this package
	 * only carries the resulting ids, trimmed and de-duplicated.
	 */
	attachmentIds?: string[] | null | undefined;
	/** Who may reply: a core reply rule such as 'followers' or 'nobody'. */
	replyPolicy?: string | null;
	/**
	 * The post to quote, by local id or canonical object id. The core
	 * resolves both and applies its FEP-044f authorization rules; an
	 * empty or whitespace value sends no quote.
	 */
	quotedPostId?: string | null | undefined;
	/**
	 * Local account ids for a direct post. Required for a direct root post;
	 * a direct reply may omit them and inherits the parent conversation's
	 * participants in the core. Values are trimmed, blanks dropped and
	 * duplicates removed before the request is sent.
	 */
	recipientIds?: string[] | null | undefined;
}

export interface Attachment {
	id: string;
	media_type: string;
	mime_type: string;
	width: number;
	height: number;
	byte_size: number;
	alt_text: string | null;
	created_at: string;
	url: string;
	thumbnail_url: string | null;
}

export interface PollOption {
	title: string;
	votes_count: number;
}

export interface Poll {
	options: PollOption[];
	multiple: boolean;
	hide_totals: boolean;
	expires_at: string;
	votes_count: number;
	voters_count: number;
	/** Present on the vote response when the viewer has voted. */
	voted?: boolean;
	/** The viewer's own option positions when `voted` is set. */
	own_votes?: number[];
}

/**
 * The core post shape, including the optional presentation fields a host
 * media service adds. The UI intentionally does not invent fields the core
 * does not return.
 */
export interface Post {
	id: string;
	author_id: string;
	in_reply_to_id?: string | null;
	content: string;
	content_warning: string | null;
	visibility: string | null;
	/** The author's reply rule; absent on cores that predate reply policies. */
	reply_policy?: string | null;
	published_at: string;
	deleted_at: string | null;
	attachments?: Attachment[];
	poll?: Poll | null;
	/** Canonical id of the quoted post when this post is a quote post. */
	quoted_object_id?: string | null;
	/** FEP-044f quote authorization state: pending, accepted, rejected or revoked. */
	quote_state?: string | null;
	/** Viewer-scoped engagement flags, present on engagement responses. */
	favourited?: boolean;
	bookmarked?: boolean;
	/** Set locally by hosts after a boost toggle; projections omit it. */
	boosted?: boolean;
}

/** A boost (share) of a post, as the boost route answers it. */
export interface Boost {
	id: string;
	user_id: string;
	post_id: string;
	created_at: string;
}

/**
 * An app.bsky.feed.generator view as `GET /atproto/feed-generators` and the
 * suggested-feeds list return it. `created_at` stays a provider string; the
 * UI does not parse it.
 */
export interface AtprotoFeedGenerator {
	uri: string;
	cid: string;
	did: string;
	handle: string | null;
	display_name: string | null;
	description: string | null;
	avatar: string | null;
	created_at: string | null;
	like_count: number;
}

/**
 * A saved feed subscription, as `GET/POST /atproto/feeds` returns it. The
 * `type` discriminator is 'feed' today; other feed kinds may join later.
 */
export interface AtprotoFeedSubscription {
	uri: string;
	cid: string;
	type: string;
	name: string | null;
	description: string | null;
	avatar: string | null;
	creator: string | null;
	creator_did: string | null;
	account_did: string;
	pinned: boolean;
	created_at: string;
}

export interface AtprotoFeedLabel {
	value: string;
	src: string;
}

export interface AtprotoFeedItemAuthor {
	did: string;
	handle: string;
	display_name: string | null;
}

/**
 * One post inside `GET /atproto/feeds/timeline`. The core page keeps the
 * ATProto embed opaque, so `embed` stays unknown to the UI.
 */
export interface AtprotoFeedItem {
	uri: string;
	cid: string;
	author: AtprotoFeedItemAuthor;
	text: string;
	created_at: string;
	indexed_at: string | null;
	reply_count: number;
	repost_count: number;
	like_count: number;
	embed: unknown;
	labels: AtprotoFeedLabel[];
}

export interface AtprotoFeedPage {
	feed: AtprotoFeedItem[];
	cursor: string | null;
}

/**
 * Reason codes the core capability manifest reports for a disabled feature.
 * `disabled` is a configuration flag the host turned off; `not_configured`
 * means a required port or service was never wired; `unavailable` covers a
 * feature that is wired but currently cannot serve.
 */
export type UiCapabilityReason = 'disabled' | 'not_configured' | 'unavailable';

export interface UiFeatureCapability {
	enabled: boolean;
	reason: UiCapabilityReason | null;
}

/** `GET /api/v1/capabilities` → `capabilities`. */
export interface UiCapabilityManifest {
	version: number;
	features: Record<string, UiFeatureCapability>;
}

/** `GET /api/v1/capabilities` → `viewer`; the host's view of this request. */
export interface UiCapabilityViewer {
	authenticated: boolean;
	scopes: string[];
}

export interface UiCapabilitiesReport {
	capabilities: UiCapabilityManifest;
	viewer: UiCapabilityViewer;
}
