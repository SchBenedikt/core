<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Contract;

use AlohaSocial\Core\Api\ActorHandler;
use AlohaSocial\Core\Api\AttachGifHandler;
use AlohaSocial\Core\Api\BlockActorHandler;
use AlohaSocial\Core\Api\BlocksHandler;
use AlohaSocial\Core\Api\CapabilitiesHandler;
use AlohaSocial\Core\Api\ClearNotificationsHandler;
use AlohaSocial\Core\Api\ConversationDetailHandler;
use AlohaSocial\Core\Api\ConversationMuteStatusHandler;
use AlohaSocial\Core\Api\ConversationsHandler;
use AlohaSocial\Core\Api\ConversationUnreadCountHandler;
use AlohaSocial\Core\Api\DeleteConversationHandler;
use AlohaSocial\Core\Api\DirectoryHandler;
use AlohaSocial\Core\Api\DismissConversationHandler;
use AlohaSocial\Core\Api\DismissSuggestionHandler;
use AlohaSocial\Core\Api\DomainHidesHandler;
use AlohaSocial\Core\Api\HideDomainHandler;
use AlohaSocial\Core\Api\MarkConversationReadHandler;
use AlohaSocial\Core\Api\ReadAllConversationsHandler;
use AlohaSocial\Core\Api\BookmarkPostHandler;
use AlohaSocial\Core\Api\BoostPostHandler;
use AlohaSocial\Core\Api\FavouritePostHandler;
use AlohaSocial\Core\Api\VoteLocalPollHandler;
use AlohaSocial\Core\Api\ActorCollectionsHandler;
use AlohaSocial\Core\Api\ActorFeaturedHandler;
use AlohaSocial\Core\Api\AddCollectionItemHandler;
use AlohaSocial\Core\Api\ArchivePostHandler;
use AlohaSocial\Core\Api\ArchivedPostsHandler;
use AlohaSocial\Core\Api\CollectionsHandler;
use AlohaSocial\Core\Api\CreateCollectionHandler;
use AlohaSocial\Core\Api\ComposeTagHandler;
use AlohaSocial\Core\Api\ComposeUntagMeHandler;
use AlohaSocial\Core\Api\CreatePostHandler;
use AlohaSocial\Core\Api\CreateFilterHandler;
use AlohaSocial\Core\Api\CreateRecommendationFeedbackHandler;
use AlohaSocial\Core\Api\CreateRecommendationSignalHandler;
use AlohaSocial\Core\Api\CreateScheduledPostHandler;
use AlohaSocial\Core\Api\CreateStoryHandler;
use AlohaSocial\Core\Api\CreateStoryReactionHandler;
use AlohaSocial\Core\Api\CreateStoryReplyHandler;
use AlohaSocial\Core\Api\CustomEmojisHandler;
use AlohaSocial\Core\Api\GifsHandler;
use AlohaSocial\Core\Api\DeleteStoryHandler;
use AlohaSocial\Core\Api\RecordStoryViewHandler;
use AlohaSocial\Core\Api\ShowStoryHandler;
use AlohaSocial\Core\Api\ShowStoryMediaHandler;
use AlohaSocial\Core\Api\StoriesHandler;
use AlohaSocial\Core\Api\StoryReactionsHandler;
use AlohaSocial\Core\Api\StoryRepliesHandler;
use AlohaSocial\Core\Api\StoryViewersHandler;
use AlohaSocial\Core\Api\UnarchivePostHandler;
use AlohaSocial\Core\Api\UnpinPostHandler;
use AlohaSocial\Core\Api\UpdateCollectionHandler;
use AlohaSocial\Core\Api\AccountDeletionStatusHandler;
use AlohaSocial\Core\Api\AccountStatusesHandler;
use AlohaSocial\Core\Api\TaggedPostsHandler;
use AlohaSocial\Core\Api\TeamsHandler;
use AlohaSocial\Core\Api\AccountMoveStatusHandler;
use AlohaSocial\Core\Api\DeleteAccountDataHandler;
use AlohaSocial\Core\Api\DeleteRecommendationDataHandler;
use AlohaSocial\Core\Api\ExportAccountDataHandler;
use AlohaSocial\Core\Api\ExportRecommendationDataHandler;
use AlohaSocial\Core\Api\FederatedTrendingHandler;
use AlohaSocial\Core\Api\GetAiContentHandler;
use AlohaSocial\Core\Api\GetCountsHandler;
use AlohaSocial\Core\Api\GetFeedPreferencesHandler;
use AlohaSocial\Core\Api\GetPreferencesHandler;
use AlohaSocial\Core\Api\GetRecommendationPreferencesHandler;
use AlohaSocial\Core\Api\GetRecommendationsHandler;
use AlohaSocial\Core\Api\UpdateAiContentHandler;
use AlohaSocial\Core\Api\UpdateCountsHandler;
use AlohaSocial\Core\Api\UpdateFeedPreferencesHandler;
use AlohaSocial\Core\Api\UpdatePreferencesHandler;
use AlohaSocial\Core\Api\UpdateRecommendationPreferencesHandler;
use AlohaSocial\Core\Api\DeleteFilterHandler;
use AlohaSocial\Core\Api\FiltersHandler;
use AlohaSocial\Core\Api\DeleteScheduledPostHandler;
use AlohaSocial\Core\Api\ScheduledPostsHandler;
use AlohaSocial\Core\Api\ShowCollectionHandler;
use AlohaSocial\Core\Api\ShowFeedMarkerHandler;
use AlohaSocial\Core\Api\ShowFilterHandler;
use AlohaSocial\Core\Api\ShowScheduledPostHandler;
use AlohaSocial\Core\Api\UpdateFilterHandler;
use AlohaSocial\Core\Api\UpdateFeedMarkerHandler;
use AlohaSocial\Core\Api\UpdateScheduledPostHandler;
use AlohaSocial\Core\Api\DeleteCollectionHandler;
use AlohaSocial\Core\Api\DeletePostHandler;
use AlohaSocial\Core\Api\DismissNotificationHandler;
use AlohaSocial\Core\Api\AcceptFollowRequestHandler;
use AlohaSocial\Core\Api\FollowHandler;
use AlohaSocial\Core\Api\FollowRequestsHandler;
use AlohaSocial\Core\Api\RejectFollowRequestHandler;
use AlohaSocial\Core\Api\FollowedHashtagTimelineHandler;
use AlohaSocial\Core\Api\FollowedTagsHandler;
use AlohaSocial\Core\Api\PdsXrpcHandler;
use AlohaSocial\Core\Api\PinsHandler;
use AlohaSocial\Core\Api\PinPostHandler;
use AlohaSocial\Core\Api\RemoveCollectionItemHandler;
use AlohaSocial\Core\Api\FollowHashtagHandler;
use AlohaSocial\Core\Api\FollowLocalAccountHandler;
use AlohaSocial\Core\Api\FollowRemoteActorHandler;
use AlohaSocial\Core\Api\FollowersCollectionHandler;
use AlohaSocial\Core\Api\FollowingCollectionHandler;
use AlohaSocial\Core\Api\FollowersHandler;
use AlohaSocial\Core\Api\HealthHandler;
use AlohaSocial\Core\Api\HashtagTimelineHandler;
use AlohaSocial\Core\Api\LinkTimelineHandler;
use AlohaSocial\Core\Api\HomeTimelineHandler;
use AlohaSocial\Core\Api\DirectTimelineHandler;
use AlohaSocial\Core\Api\InboxHandler;
use AlohaSocial\Core\Api\InstanceHandler;
use AlohaSocial\Core\Api\InteractionDeliveriesHandler;
use AlohaSocial\Core\Api\LikeRemotePostHandler;
use AlohaSocial\Core\Api\MuteConversationHandler;
use AlohaSocial\Core\Api\NotificationPolicyHandler;
use AlohaSocial\Core\Api\NotificationRequestActionHandler;
use AlohaSocial\Core\Api\NotificationRequestsHandler;
use AlohaSocial\Core\Api\NotificationUnreadCountHandler;
use AlohaSocial\Core\Api\NotificationsHandler;
use AlohaSocial\Core\Api\UnmuteConversationHandler;
use AlohaSocial\Core\Api\AtprotoFeedHandler;
use AlohaSocial\Core\Api\AtprotoLabelerHandler;
use AlohaSocial\Core\Api\AtprotoMigrationHandler;
use AlohaSocial\Core\Api\AtprotoSearchHandler;
use AlohaSocial\Core\Api\OutboxHandler;
use AlohaSocial\Core\Api\PublicTimelineHandler;
use AlohaSocial\Core\Api\PublishAtprotoHandler;
use AlohaSocial\Core\Api\ReactToRemotePostHandler;
use AlohaSocial\Core\Api\RelatedTagsHandler;
use AlohaSocial\Core\Api\RemoteEventCalendarHandler;
use AlohaSocial\Core\Api\RemotePollHandler;
use AlohaSocial\Core\Api\RetryFederationDeliveryHandler;
use AlohaSocial\Core\Api\RetryFollowHandler;
use AlohaSocial\Core\Api\ShowRemotePostHandler;
use AlohaSocial\Core\Api\ShowAtprotoPublicationHandler;
use AlohaSocial\Core\Api\ShowLocalAccountHandler;
use AlohaSocial\Core\Api\UpdatePostHandler;
use AlohaSocial\Core\Api\ShowEmojiHandler;
use AlohaSocial\Core\Api\ShowGifHandler;
use AlohaSocial\Core\Api\ShowMediaHandler;
use AlohaSocial\Core\Api\ShowMediaStatusHandler;
use AlohaSocial\Core\Api\ShowMediaPlaylistHandler;
use AlohaSocial\Core\Api\ShowMediaRenditionHandler;
use AlohaSocial\Core\Api\ShowMediaRenditionMediaHandler;
use AlohaSocial\Core\Api\ShowMediaCaptionsHandler;
use AlohaSocial\Core\Api\RetryMediaProcessingHandler;
use AlohaSocial\Core\Api\CancelMediaProcessingHandler;
use AlohaSocial\Core\Api\ShowPostHandler;
use AlohaSocial\Core\Api\PostDeliveryHandler;
use AlohaSocial\Core\Api\PostEngagementCollectionsHandler;
use AlohaSocial\Core\Api\PostEngagementHandler;
use AlohaSocial\Core\Api\PostHistoryHandler;
use AlohaSocial\Core\Api\PostRepliesHandler;
use AlohaSocial\Core\Api\RemotePostEngagementHandler;
use AlohaSocial\Core\Api\ReplyAuthorizationHandler;
use AlohaSocial\Core\Api\PostSourceHandler;
use AlohaSocial\Core\Api\SubmitReportHandler;
use AlohaSocial\Core\Api\StartAccountMoveHandler;
use AlohaSocial\Core\Api\ShowRemoteThreadHandler;
use AlohaSocial\Core\Api\UnblockActorHandler;
use AlohaSocial\Core\Api\UnboostPostHandler;
use AlohaSocial\Core\Api\UnlikeRemotePostHandler;
use AlohaSocial\Core\Api\VoteRemotePollHandler;
use AlohaSocial\Core\Api\QuoteAuthorizationHandler;
use AlohaSocial\Core\Api\RevokeQuoteAuthorizationHandler;
use AlohaSocial\Core\Api\UnreactFromRemotePostHandler;
use AlohaSocial\Core\Api\UnreactFromStoryHandler;
use AlohaSocial\Core\Api\UnfollowHashtagHandler;
use AlohaSocial\Core\Api\UnhideDomainHandler;
use AlohaSocial\Core\Api\UploadMediaHandler;
use AlohaSocial\Core\Api\UnfollowHandler;
use AlohaSocial\Core\Api\SearchHandler;
use AlohaSocial\Core\Api\SuggestionsHandler;
use AlohaSocial\Core\Api\TrendingLinksHandler;
use AlohaSocial\Core\Api\TrendsHandler;
use AlohaSocial\Core\Api\UnfollowLocalAccountHandler;
use AlohaSocial\Core\Api\UnfollowRemoteActorHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonAccountFollowersHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonAccountFollowingHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonAccountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonAccountLookupHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonAccountStatusesHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonAddListAccountsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonBlockAccountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonBlocksHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonBookmarkStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonBookmarksHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonClearNotificationsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonConversationsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonConversationUnreadCountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonCreateListHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonCustomEmojisHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonCreateStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonDeleteConversationHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonDeleteListHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonDeleteMediaHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonCreateFilterHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonDeleteFilterHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonDeleteScheduledStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonFiltersHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonGroupedNotificationHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonGroupedNotificationUnreadCountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonGroupedNotificationsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonDismissGroupedNotificationHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonShowFilterHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUpdateFilterHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonScheduledStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonScheduledStatusesHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUnpinAccountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUpdateScheduledStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonDeleteStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonDismissNotificationHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonAccountFeaturedTagsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonAccountNoteHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonEndorsementsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonFamiliarFollowersHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonFeaturedTagsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonFeaturedTagSuggestionsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonFeatureTagHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonFavouriteStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonFollowAccountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonInstanceHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonListAccountsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonListHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonListsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonListTimelineHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonMarkConversationReadHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonMarkersHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonMediaUploadHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonMuteAccountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonMutesHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonNotificationUnreadCountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonNotificationsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonPinAccountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonPollHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonPreferencesHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUpdatePreferencesHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonReadAllConversationsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonPublicTimelineHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonHashtagTimelineHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonHomeTimelineHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonReblogStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonRelationshipsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonFollowRequestsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonAuthorizeFollowRequestHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonRejectFollowRequestHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonRemoveListAccountsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonSearchHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonStatusContextHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonStatusFavouritersHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonStatusRebloggersHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonTranslateStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonTranslationLanguagesHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonTrendsTagsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUnblockAccountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUnfollowAccountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUnmuteAccountHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUnreblogStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUnbookmarkStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUnfavouriteStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUnfeatureTagHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUpdateCredentialsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUpdateListHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUpdateMediaHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUpdateMarkersHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonUpdateStatusHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonVerifyCredentialsHandler;
use AlohaSocial\Core\Api\Mastodon\MastodonVotePollHandler;
use AlohaSocial\Core\Api\WebFingerHandler;
use AlohaSocial\Core\Http\ApiVersion;
use AlohaSocial\Core\Http\Route;
use AlohaSocial\Core\Http\RouteManifest;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;

/**
 * The HTTP contract both hosts serve.
 *
 * Adding a feature means adding its route here; a host that does not serve it
 * fails the parity test instead of silently shipping a different API. See
 * ADR 0003.
 */
final class Routes
{
	public static function manifest(?string $mastodonPrefix = null): RouteManifest
	{
		$base = ApiVersion::BASE_PATH;
		$mastodon = MastodonApiConfig::normalizePrefix($mastodonPrefix ?? MastodonApiConfig::DEFAULT_PREFIX);
		// The v2 namespace is a sibling of the configured v1 prefix: a trailing
		// version segment is swapped, otherwise `/v2` is appended.
		$mastodonV2 = preg_match('#/v\d+$#', $mastodon) === 1
			? substr($mastodon, 0, -1) . '2'
			: $mastodon . '/v2';

		$routes = [
			new Route(
				name: 'health',
				method: 'GET',
				path: '/healthz',
				handler: HealthHandler::class,
				requiresAuth: false,
				summary: 'Liveness probe; does not touch the database.',
			),
			new Route(
				name: 'instance.get',
				method: 'GET',
				path: $base . '/instance',
				handler: InstanceHandler::class,
				requiresAuth: false,
				summary: 'Public description of this instance.',
			),
			new Route(
				name: 'capabilities.get',
				method: 'GET',
				path: $base . '/capabilities',
				handler: CapabilitiesHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Feature capability manifest derived from the wired services; echoes the viewer scopes when authenticated.',
			),
			new Route(
				name: 'posts.create',
				method: 'POST',
				path: $base . '/posts',
				handler: CreatePostHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Write a post, optionally with a `poll`; `post_as` publishes it as a team account the writer belongs to.',
			),
			new Route(
				name: 'teams.list',
				method: 'GET',
				path: $base . '/teams',
				handler: TeamsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Team accounts the signed-in user may publish as right now.',
			),
			new Route(
				name: 'compose.tag',
				method: 'POST',
				path: $base . '/compose/tag',
				handler: ComposeTagHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Replace the named-people list of the viewer\'s own photo post.',
			),
			new Route(
				name: 'compose.untagme',
				method: 'POST',
				path: $base . '/compose/tag/untagme',
				handler: ComposeUntagMeHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Take the viewer\'s own name off a photo post.',
			),
			new Route(
				name: 'reports.create',
				method: 'POST',
				path: $base . '/reports',
				handler: SubmitReportHandler::class,
				requiresAuth: true,
				rateLimit: '20/900',
				summary: 'Report a visible post, an actor or a domain to the instance moderators.',
			),
			new Route(
				name: 'posts.archived',
				method: 'GET',
				path: $base . '/posts/archived',
				handler: ArchivedPostsHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Owner-only archived posts, newest first.',
			),
			new Route(
				name: 'posts.archive',
				method: 'POST',
				path: $base . '/posts/{id}/archive',
				handler: ArchivePostHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Archive an own post without deleting or unfederating it.',
			),
			new Route(
				name: 'posts.unarchive',
				method: 'DELETE',
				path: $base . '/posts/{id}/archive',
				handler: UnarchivePostHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Restore an archived post to local listings.',
			),
			new Route(
				name: 'pins.list',
				method: 'GET',
				path: $base . '/pins',
				handler: PinsHandler::class,
				requiresAuth: true,
				summary: 'The owner ordered profile pins.',
			),
			new Route(
				name: 'pins.create',
				method: 'PUT',
				path: $base . '/pins/{postId}',
				handler: PinPostHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Pin an own public post; the operation is idempotent.',
			),
			new Route(
				name: 'pins.delete',
				method: 'DELETE',
				path: $base . '/pins/{postId}',
				handler: UnpinPostHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove a profile pin; repeating it is a no-op.',
			),
			new Route(
				name: 'collections.list',
				method: 'GET',
				path: $base . '/collections',
				handler: CollectionsHandler::class,
				requiresAuth: true,
				summary: 'The owner media collections.',
			),
			new Route(
				name: 'collections.create',
				method: 'POST',
				path: $base . '/collections',
				handler: CreateCollectionHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Create an owner-scoped media collection.',
			),
			new Route(
				name: 'collections.get',
				method: 'GET',
				path: $base . '/collections/{id}',
				handler: ShowCollectionHandler::class,
				requiresAuth: false,
				summary: 'Read a visible collection with viewer-scoped items.',
			),
			new Route(
				name: 'collections.update',
				method: 'PATCH',
				path: $base . '/collections/{id}',
				handler: UpdateCollectionHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Change an own collection title, description or audience.',
			),
			new Route(
				name: 'collections.delete',
				method: 'DELETE',
				path: $base . '/collections/{id}',
				handler: DeleteCollectionHandler::class,
				requiresAuth: true,
				summary: 'Delete a collection without deleting its member posts.',
			),
			new Route(
				name: 'collections.items.create',
				method: 'POST',
				path: $base . '/collections/{id}/items',
				handler: AddCollectionItemHandler::class,
				requiresAuth: true,
				rateLimit: '120/900',
				summary: 'Add an own image or video post to a collection.',
			),
			new Route(
				name: 'collections.items.delete',
				method: 'DELETE',
				path: $base . '/collections/{id}/items/{postId}',
				handler: RemoveCollectionItemHandler::class,
				requiresAuth: true,
				rateLimit: '120/900',
				summary: 'Remove a post from a collection without deleting the post.',
			),
			new Route(
				name: 'posts.get',
				method: 'GET',
				path: $base . '/posts/{id}',
				handler: ShowPostHandler::class,
				requiresAuth: false,
				summary: 'Read one post.',
			),
			new Route(
				name: 'posts.update',
				method: 'PATCH',
				path: $base . '/posts/{id}',
				handler: UpdatePostHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Edit a post you wrote; only the author may, and an edit cannot widen its audience.',
			),
			new Route(
				name: 'posts.history',
				method: 'GET',
				path: $base . '/posts/{id}/history',
				handler: PostHistoryHandler::class,
				requiresAuth: false,
				summary: 'Every version a post has been through, oldest first, ending with the live one; visibility is checked like the detail read.',
			),
			new Route(
				name: 'posts.source',
				method: 'GET',
				path: $base . '/posts/{id}/source',
				handler: PostSourceHandler::class,
				requiresAuth: false,
				summary: 'The stored text and content warning of one of the viewer\'s own posts; anybody else gets a 404.',
			),
			new Route(
				name: 'posts.delivery',
				method: 'GET',
				path: $base . '/posts/{id}/delivery',
				handler: PostDeliveryHandler::class,
				requiresAuth: false,
				summary: 'Where the deliveries of one of the viewer\'s own posts got to; anybody else gets a 404.',
			),
			new Route(
				name: 'posts.replies',
				method: 'GET',
				path: $base . '/posts/{id}/replies',
				handler: PostRepliesHandler::class,
				requiresAuth: false,
				summary: 'Direct replies to a post the reader may see in the reader\'s thread order; a hidden parent or member answers 404 or is skipped.',
			),
			new Route(
				name: 'posts.likes',
				method: 'GET',
				path: $base . '/posts/{id}/likes',
				handler: PostEngagementHandler::class,
				requiresAuth: false,
				summary: 'Accounts that liked a post the reader may see, newest first with a stable cursor; only observed engagement is listed.',
			),
			new Route(
				name: 'posts.boosts',
				method: 'GET',
				path: $base . '/posts/{id}/boosts',
				handler: PostEngagementHandler::class,
				requiresAuth: false,
				summary: 'Accounts that boosted a post the reader may see, newest first with a stable cursor; local and remote actors merge.',
			),
			new Route(
				name: 'posts.quotes',
				method: 'GET',
				path: $base . '/posts/{id}/quotes',
				handler: PostEngagementHandler::class,
				requiresAuth: false,
				summary: 'Accepted quotes of a post the reader may see, newest first with a stable cursor; each member passes the same visibility check.',
			),
			new Route(
				name: 'atproto.publish',
				method: 'POST',
				path: $base . '/posts/{id}/atproto',
				handler: PublishAtprotoHandler::class,
				requiresAuth: true,
				rateLimit: '10/900',
				summary: 'Publish one public post to a selected linked AT Protocol identity.',
			),
			new Route(
				name: 'atproto.publication',
				method: 'GET',
				path: $base . '/posts/{id}/atproto',
				handler: ShowAtprotoPublicationHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Read the stored AT Protocol publication of one of the signed-in account\'s posts.',
			),
			new Route(
				name: 'atproto.feeds.list',
				method: 'GET',
				path: $base . '/atproto/feeds',
				handler: AtprotoFeedHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'List the signed-in user\'s saved AT Protocol feed subscriptions.',
			),
			new Route(
				name: 'atproto.feeds.subscribe',
				method: 'POST',
				path: $base . '/atproto/feeds',
				handler: AtprotoFeedHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Save an app.bsky.feed.generator subscription for the linked AT identity.',
			),
			new Route(
				name: 'atproto.feeds.unsubscribe',
				method: 'DELETE',
				path: $base . '/atproto/feeds',
				handler: AtprotoFeedHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Stop keeping an AT Protocol feed subscription.',
			),
			new Route(
				name: 'atproto.feeds.suggested',
				method: 'GET',
				path: $base . '/atproto/feeds/suggested',
				handler: AtprotoFeedHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'List the feed generators the AppView suggests to the linked AT identity.',
			),
			new Route(
				name: 'atproto.feeds.timeline',
				method: 'GET',
				path: $base . '/atproto/feeds/timeline',
				handler: AtprotoFeedHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Read one bounded, cursor-paginated page of an AT Protocol feed generator.',
			),
			new Route(
				name: 'atproto.feedGenerators.get',
				method: 'GET',
				path: $base . '/atproto/feed-generators',
				handler: AtprotoFeedHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Resolve one app.bsky.feed.generator record through the AppView.',
			),
			new Route(
				name: 'atproto.search',
				method: 'GET',
				path: $base . '/atproto/search',
				handler: AtprotoSearchHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Search AT Protocol posts or actors through the AppView with viewer label moderation.',
			),
			new Route(
				name: 'atproto.migrations.list',
				method: 'GET',
				path: $base . '/atproto/migrations',
				handler: AtprotoMigrationHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'List the signed-in account\'s AT Protocol repository migrations.',
			),
			new Route(
				name: 'atproto.migrations.moveIn',
				method: 'POST',
				path: $base . '/atproto/migrations/move-in',
				handler: AtprotoMigrationHandler::class,
				requiresAuth: true,
				rateLimit: '6/3600',
				summary: 'Open a checkpointed move-in of an existing DID from a peer PDS.',
			),
			new Route(
				name: 'atproto.migrations.moveOut',
				method: 'POST',
				path: $base . '/atproto/migrations/move-out',
				handler: AtprotoMigrationHandler::class,
				requiresAuth: true,
				rateLimit: '6/3600',
				summary: 'Open a checkpointed move-out that exports the repository as a CAR package.',
			),
			new Route(
				name: 'atproto.migrations.show',
				method: 'GET',
				path: $base . '/atproto/migrations/{id}',
				handler: AtprotoMigrationHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Read one of the signed-in account\'s migration checkpoints.',
			),
			new Route(
				name: 'atproto.migrations.confirm',
				method: 'POST',
				path: $base . '/atproto/migrations/{id}/confirm',
				handler: AtprotoMigrationHandler::class,
				requiresAuth: true,
				rateLimit: '6/3600',
				summary: 'Explicitly confirm a migration and run its next checkpointed steps.',
			),
			new Route(
				name: 'atproto.migrations.plcOperation',
				method: 'POST',
				path: $base . '/atproto/migrations/{id}/plc-operation',
				handler: AtprotoMigrationHandler::class,
				requiresAuth: true,
				rateLimit: '12/3600',
				summary: 'Stage the rotation-signed PLC operation that completes a move-in.',
			),
			new Route(
				name: 'atproto.migrations.resume',
				method: 'POST',
				path: $base . '/atproto/migrations/{id}/resume',
				handler: AtprotoMigrationHandler::class,
				requiresAuth: true,
				rateLimit: '30/60',
				summary: 'Resume an interrupted migration from its stored checkpoint.',
			),
			new Route(
				name: 'atproto.migrations.cancel',
				method: 'POST',
				path: $base . '/atproto/migrations/{id}/cancel',
				handler: AtprotoMigrationHandler::class,
				requiresAuth: true,
				rateLimit: '12/3600',
				summary: 'Cancel a migration that has not passed its point of no return.',
			),
			new Route(
				name: 'atproto.migrations.complete',
				method: 'POST',
				path: $base . '/atproto/migrations/{id}/complete',
				handler: AtprotoMigrationHandler::class,
				requiresAuth: true,
				rateLimit: '6/3600',
				summary: 'Confirm receipt of a verified move-out export package.',
			),
			new Route(
				name: 'atproto.labelers.list',
				method: 'GET',
				path: $base . '/atproto/labelers',
				handler: AtprotoLabelerHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'List the signed-in user\'s subscribed AT Protocol labelers.',
			),
			new Route(
				name: 'atproto.labelers.subscribe',
				method: 'POST',
				path: $base . '/atproto/labelers',
				handler: AtprotoLabelerHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Subscribe the linked AT identity to one labeler DID.',
			),
			new Route(
				name: 'atproto.labelers.unsubscribe',
				method: 'DELETE',
				path: $base . '/atproto/labelers',
				handler: AtprotoLabelerHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Stop subscribing the linked AT identity to a labeler DID.',
			),
			new Route(
				name: 'atproto.labelPreferences.list',
				method: 'GET',
				path: $base . '/atproto/label-preferences',
				handler: AtprotoLabelerHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'List the signed-in user\'s hide/warn/ignore preferences for AT Protocol labels.',
			),
			new Route(
				name: 'atproto.labelPreferences.set',
				method: 'PUT',
				path: $base . '/atproto/label-preferences',
				handler: AtprotoLabelerHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Set the hide, warn or ignore action for one AT Protocol label value.',
			),
			new Route(
				name: 'atproto.labelPreferences.remove',
				method: 'DELETE',
				path: $base . '/atproto/label-preferences',
				handler: AtprotoLabelerHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Remove one AT Protocol label preference.',
			),
			new Route(
				name: 'threads.get',
				method: 'GET',
				path: $base . '/remote-posts/{id}/thread',
				handler: ShowRemoteThreadHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Fetch the bounded ancestors and direct replies of a remote post.',
			),
			new Route(
				name: 'remote-posts.get',
				method: 'GET',
				path: $base . '/remote-posts/{id}',
				handler: ShowRemotePostHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Read one stored remote post with the signed-in account\'s reaction state.',
			),
			new Route(
				name: 'remote-posts.likes',
				method: 'GET',
				path: $base . '/remote-posts/{id}/likes',
				handler: RemotePostEngagementHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Stored likes of a readable remote object, newest first with a stable cursor; only observed engagement is listed.',
			),
			new Route(
				name: 'remote-posts.boosts',
				method: 'GET',
				path: $base . '/remote-posts/{id}/boosts',
				handler: RemotePostEngagementHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Stored boosts of a readable remote object, newest first with a stable cursor; local and remote actors merge.',
			),
			new Route(
				name: 'remote-posts.quotes',
				method: 'GET',
				path: $base . '/remote-posts/{id}/quotes',
				handler: RemotePostEngagementHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Quotes of a readable remote object, newest first with a stable cursor; each member passes the same visibility check.',
			),
			new Route(
				name: 'remote-posts.calendar',
				method: 'GET',
				path: $base . '/remote-posts/{id}/calendar',
				handler: RemoteEventCalendarHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Download a stored remote Event as an iCalendar file; the same audience rule as the detail read applies.',
			),
			new Route(
				name: 'remote-polls.get',
				method: 'GET',
				path: $base . '/remote-polls/{id}',
				handler: RemotePollHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Read an imported remote poll with the viewer\'s own choices.',
			),
			new Route(
				name: 'quote-authorizations.get',
				method: 'GET',
				path: $base . '/quote-authorizations/{id}',
				handler: QuoteAuthorizationHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Dereference a FEP-044f quote authorization; a revoked grant is not found.',
			),
			new Route(
				name: 'quote-authorizations.revoke',
				method: 'DELETE',
				path: $base . '/quote-authorizations/{id}',
				handler: RevokeQuoteAuthorizationHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Revoke a quote authorization as the quoted post author.',
			),
			new Route(
				name: 'reply-authorizations.get',
				method: 'GET',
				path: $base . '/reply-authorizations/{id}',
				handler: ReplyAuthorizationHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Dereference a reply authorization; a withdrawn or mismatched grant is not found.',
			),
			new Route(
				name: 'remote-polls.vote',
				method: 'POST',
				path: $base . '/remote-polls/{id}/votes',
				handler: VoteRemotePollHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Vote in a remote poll; stores the choice optimistically and queues signed vote Notes.',
			),
			new Route(
				name: 'remote-posts.like',
				method: 'POST',
				path: $base . '/remote-posts/{id}/like',
				handler: LikeRemotePostHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Like a remote post from a followed actor; queues a signed Like and is idempotent.',
			),
			new Route(
				name: 'remote-posts.unlike',
				method: 'DELETE',
				path: $base . '/remote-posts/{id}/like',
				handler: UnlikeRemotePostHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove the signed-in account\'s like from a remote post and queue Undo(Like).',
			),
			new Route(
				name: 'remote-posts.react',
				method: 'POST',
				path: $base . '/remote-posts/{id}/reactions',
				handler: ReactToRemotePostHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Add a Unicode emoji reaction to a remote post and queue an EmojiReact.',
			),
			new Route(
				name: 'remote-posts.unreact',
				method: 'DELETE',
				path: $base . '/remote-posts/{id}/reactions/{emoji}',
				handler: UnreactFromRemotePostHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove the signed-in account\'s emoji reaction and queue Undo(EmojiReact).',
			),
			new Route(
				name: 'posts.delete',
				method: 'DELETE',
				path: $base . '/posts/{id}',
				handler: DeletePostHandler::class,
				requiresAuth: true,
				summary: 'Delete a post you wrote.',
			),
			new Route(
				name: 'scheduled-posts.list',
				method: 'GET',
				path: $base . '/scheduled-posts',
				handler: ScheduledPostsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'List the signed-in account\'s scheduled posts, newest first.',
			),
			new Route(
				name: 'scheduled-posts.create',
				method: 'POST',
				path: $base . '/scheduled-posts',
				handler: CreateScheduledPostHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Store a post and publish it at a future time; nothing is delivered before then.',
			),
			new Route(
				name: 'scheduled-posts.get',
				method: 'GET',
				path: $base . '/scheduled-posts/{id}',
				handler: ShowScheduledPostHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Read one of the signed-in account\'s scheduled posts.',
			),
			new Route(
				name: 'scheduled-posts.update',
				method: 'PATCH',
				path: $base . '/scheduled-posts/{id}',
				handler: UpdateScheduledPostHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Move a pending scheduled post to a new time.',
			),
			new Route(
				name: 'scheduled-posts.delete',
				method: 'DELETE',
				path: $base . '/scheduled-posts/{id}',
				handler: DeleteScheduledPostHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Cancel a pending scheduled post without publishing it.',
			),
			new Route(
				name: 'filters.list',
				method: 'GET',
				path: $base . '/filters',
				handler: FiltersHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'List the signed-in reader\'s keyword filters, newest first.',
			),
			new Route(
				name: 'filters.create',
				method: 'POST',
				path: $base . '/filters',
				handler: CreateFilterHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Create a private keyword filter with hide or warn behaviour and optional expiry.',
			),
			new Route(
				name: 'filters.get',
				method: 'GET',
				path: $base . '/filters/{id}',
				handler: ShowFilterHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Read one of the signed-in reader\'s keyword filters.',
			),
			new Route(
				name: 'filters.update',
				method: 'PATCH',
				path: $base . '/filters/{id}',
				handler: UpdateFilterHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Replace a keyword filter\'s name, action, contexts, keywords and expiry.',
			),
			new Route(
				name: 'filters.delete',
				method: 'DELETE',
				path: $base . '/filters/{id}',
				handler: DeleteFilterHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Delete one of the signed-in reader\'s keyword filters.',
			),
			new Route(
				name: 'posts.boost',
				method: 'POST',
				path: $base . '/posts/{id}/boost',
				handler: BoostPostHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Share a visible public or unlisted post; idempotent per account and post.',
			),
			new Route(
				name: 'posts.unboost',
				method: 'DELETE',
				path: $base . '/posts/{id}/boost',
				handler: UnboostPostHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove the signed-in account\'s share of a post.',
			),
			new Route(
				name: 'posts.poll_vote',
				method: 'POST',
				path: $base . '/posts/{id}/poll/votes',
				handler: VoteLocalPollHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Vote in a visible local poll; an identical retry returns the stored vote.',
			),
			new Route(
				name: 'posts.favourite',
				method: 'POST',
				path: $base . '/posts/{id}/favourite',
				handler: FavouritePostHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Favourite a visible local post; idempotent per account and post.',
			),
			new Route(
				name: 'posts.unfavourite',
				method: 'DELETE',
				path: $base . '/posts/{id}/favourite',
				handler: FavouritePostHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove the signed-in account\'s favourite from a post.',
			),
			new Route(
				name: 'posts.bookmark',
				method: 'POST',
				path: $base . '/posts/{id}/bookmark',
				handler: BookmarkPostHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Bookmark a visible local post privately; idempotent per account and post.',
			),
			new Route(
				name: 'posts.unbookmark',
				method: 'DELETE',
				path: $base . '/posts/{id}/bookmark',
				handler: BookmarkPostHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove the signed-in account\'s private bookmark from a post.',
			),
			new Route(
				name: 'media.upload',
				method: 'POST',
				path: $base . '/media',
				handler: UploadMediaHandler::class,
				requiresAuth: true,
				rateLimit: '20/900',
				summary: 'Upload an image with optional alt text.',
			),
			new Route(
				name: 'media.get',
				method: 'GET',
				path: $base . '/media/{id}',
				handler: ShowMediaHandler::class,
				requiresAuth: false,
				rateLimit: '240/60',
				summary: 'Fetch stored media bytes, or the thumbnail with ?variant=thumbnail, honoring a single bytes= range.',
			),
			new Route(
				name: 'media.status',
				method: 'GET',
				path: $base . '/media/{id}/status',
				handler: ShowMediaStatusHandler::class,
				requiresAuth: false,
				rateLimit: '240/60',
				summary: 'Poll the media processing lifecycle: state, error and derived URLs.',
			),
			new Route(
				name: 'media.playlist',
				method: 'GET',
				path: $base . '/media/{id}/playlist',
				handler: ShowMediaPlaylistHandler::class,
				requiresAuth: false,
				rateLimit: '240/60',
				summary: 'Fetch the HLS master playlist of a processed video.',
			),
			new Route(
				name: 'media.rendition',
				method: 'GET',
				path: $base . '/media/{id}/renditions/{ordinal}',
				handler: ShowMediaRenditionHandler::class,
				requiresAuth: false,
				rateLimit: '240/60',
				summary: 'Fetch the media playlist of one adaptive video rendition.',
			),
			new Route(
				name: 'media.rendition.media',
				method: 'GET',
				path: $base . '/media/{id}/renditions/{ordinal}/media',
				handler: ShowMediaRenditionMediaHandler::class,
				requiresAuth: false,
				rateLimit: '240/60',
				summary: 'Fetch rendition bytes, honoring a single bytes= range request.',
			),
			new Route(
				name: 'media.captions',
				method: 'GET',
				path: $base . '/media/{id}/captions',
				handler: ShowMediaCaptionsHandler::class,
				requiresAuth: false,
				rateLimit: '240/60',
				summary: 'Fetch the WebVTT caption track of a processed video.',
			),
			new Route(
				name: 'media.processing.retry',
				method: 'POST',
				path: $base . '/media/{id}/processing/retry',
				handler: RetryMediaProcessingHandler::class,
				requiresAuth: true,
				rateLimit: '20/900',
				summary: 'Re-enqueue processing of a failed or cancelled video.',
			),
			new Route(
				name: 'media.processing.cancel',
				method: 'DELETE',
				path: $base . '/media/{id}/processing',
				handler: CancelMediaProcessingHandler::class,
				requiresAuth: true,
				rateLimit: '20/900',
				summary: 'Cancel processing of an owned video.',
			),
			new Route(
				name: 'emoji.catalog',
				method: 'GET',
				path: $base . '/custom_emojis',
				handler: CustomEmojisHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Instance emoji catalog entries visible in pickers.',
			),
			new Route(
				name: 'emoji.image',
				method: 'GET',
				path: $base . '/emoji/{shortcode}',
				handler: ShowEmojiHandler::class,
				requiresAuth: false,
				rateLimit: '240/60',
				summary: 'Stable public image URL of one catalog emoji by shortcode.',
			),
			new Route(
				name: 'gif.catalog',
				method: 'GET',
				path: $base . '/gifs',
				handler: GifsHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Curated GIF catalog page for the composer picker.',
			),
			new Route(
				name: 'gif.image',
				method: 'GET',
				path: $base . '/gif/{slug}',
				handler: ShowGifHandler::class,
				requiresAuth: false,
				rateLimit: '240/60',
				summary: 'Stable public image URL of one catalog GIF by slug.',
			),
			new Route(
				name: 'media.from-gif',
				method: 'POST',
				path: $base . '/media/from-gif',
				handler: AttachGifHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Attach a catalog GIF to a post as an independent media copy.',
			),
			new Route(
				name: 'timelines.public',
				method: 'GET',
				path: $base . '/timelines/public',
				handler: PublicTimelineHandler::class,
				requiresAuth: false,
				summary: 'Public timeline, newest first.',
			),
			new Route(
				name: 'timelines.tag',
				method: 'GET',
				path: $base . '/timelines/tag/{tag}',
				handler: HashtagTimelineHandler::class,
				requiresAuth: false,
				summary: 'Public posts carrying a hashtag, newest first.',
			),
			new Route(
				name: 'timelines.link',
				method: 'GET',
				path: $base . '/timelines/link',
				handler: LinkTimelineHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Public posts carrying one link, newest first.',
			),
			new Route(
				name: 'tags.related',
				method: 'GET',
				path: $base . '/tags/{tag}/related',
				handler: RelatedTagsHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Hashtags co-occurring with a tag on public posts, most shared first.',
			),
			new Route(
				name: 'search',
				method: 'GET',
				path: $base . '/search',
				handler: SearchHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Bounded local index search with exact remote handle lookup.',
			),
			new Route(
				name: 'trends',
				method: 'GET',
				path: $base . '/trends',
				handler: TrendsHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Hashtag counts over a bounded time window.',
			),
			new Route(
				name: 'trends.links',
				method: 'GET',
				path: $base . '/trends/links',
				handler: TrendingLinksHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Links most attached to public posts over a bounded time window.',
			),
			new Route(
				name: 'trends.federated',
				method: 'GET',
				path: $base . '/trends/federated',
				handler: FederatedTrendingHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Domain-weighted hashtag, link and account trends over stored local and remote public posts.',
			),
			new Route(
				name: 'directory',
				method: 'GET',
				path: $base . '/directory',
				handler: DirectoryHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Local accounts that opted in to discovery, in the host order.',
			),
			new Route(
				name: 'suggestions',
				method: 'GET',
				path: $base . '/suggestions',
				handler: SuggestionsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Accounts to follow for the signed-in reader, minus dismissals.',
			),
			new Route(
				name: 'suggestions.dismiss',
				method: 'DELETE',
				path: $base . '/suggestions/{id}',
				handler: DismissSuggestionHandler::class,
				requiresAuth: true,
				rateLimit: '120/900',
				summary: 'Permanently stop suggesting an account to the signed-in reader.',
			),
			new Route(
				name: 'timelines.followed_tags',
				method: 'GET',
				path: $base . '/timelines/followed_tags',
				handler: FollowedHashtagTimelineHandler::class,
				requiresAuth: true,
				summary: 'Posts carrying any hashtag the signed-in account follows, newest first.',
			),
			new Route(
				name: 'timelines.direct',
				method: 'GET',
				path: $base . '/timelines/direct',
				handler: DirectTimelineHandler::class,
				requiresAuth: true,
				summary: 'Direct posts sent by or addressed to the signed-in account.',
			),
			new Route(
				name: 'feed.preferences.get',
				method: 'GET',
				path: $base . '/feed/preferences',
				handler: GetFeedPreferencesHandler::class,
				requiresAuth: true,
				summary: 'Read the signed-in account\'s persisted feed display preferences.',
			),
			new Route(
				name: 'feed.preferences.update',
				method: 'PATCH',
				path: $base . '/feed/preferences',
				handler: UpdateFeedPreferencesHandler::class,
				requiresAuth: true,
				summary: 'Update the signed-in account\'s persisted feed display preferences.',
			),
			new Route(
				name: 'preferences.get',
				method: 'GET',
				path: $base . '/preferences',
				handler: GetPreferencesHandler::class,
				requiresAuth: true,
				summary: 'Read the signed-in account\'s posting defaults and reading controls.',
			),
			new Route(
				name: 'preferences.update',
				method: 'PUT',
				path: $base . '/preferences',
				handler: UpdatePreferencesHandler::class,
				requiresAuth: true,
				summary: 'Update the signed-in account\'s posting defaults and reading controls.',
			),
			new Route(
				name: 'social.ai_content.get',
				method: 'GET',
				path: $base . '/social/ai-content',
				handler: GetAiContentHandler::class,
				requiresAuth: true,
				summary: 'Whether the signed-in account hides posts that carry an AI label.',
			),
			new Route(
				name: 'social.ai_content.update',
				method: 'PATCH',
				path: $base . '/social/ai-content',
				handler: UpdateAiContentHandler::class,
				requiresAuth: true,
				summary: 'Turn the signed-in account\'s hide-AI-posts switch on or off.',
			),
			new Route(
				name: 'social.counts.get',
				method: 'GET',
				path: $base . '/social/counts',
				handler: GetCountsHandler::class,
				requiresAuth: true,
				summary: 'Whether the signed-in account hides like, boost and follower numbers.',
			),
			new Route(
				name: 'social.counts.update',
				method: 'PATCH',
				path: $base . '/social/counts',
				handler: UpdateCountsHandler::class,
				requiresAuth: true,
				summary: 'Turn the signed-in account\'s hide-counts switch on or off.',
			),
			new Route(
				name: 'markers.show',
				method: 'GET',
				path: $base . '/markers/{feed}',
				handler: ShowFeedMarkerHandler::class,
				requiresAuth: true,
				summary: 'The signed-in account\'s read anchor for one feed.',
			),
			new Route(
				name: 'markers.update',
				method: 'PUT',
				path: $base . '/markers/{feed}',
				handler: UpdateFeedMarkerHandler::class,
				requiresAuth: true,
				summary: 'Advance or reset the signed-in account\'s read anchor for one feed.',
			),
			new Route(
				name: 'conversations.read',
				method: 'POST',
				path: $base . '/conversations/{id}/read',
				handler: MarkConversationReadHandler::class,
				requiresAuth: true,
				summary: 'Mark a direct-message thread read through the selected message.',
			),
			new Route(
				name: 'conversations.dismiss',
				method: 'POST',
				path: $base . '/conversations/{id}/dismiss',
				handler: DismissConversationHandler::class,
				requiresAuth: true,
				summary: 'Dismiss a direct-message thread until a newer message arrives.',
			),
			new Route(
				name: 'conversations.list',
				method: 'GET',
				path: $base . '/conversations',
				handler: ConversationsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'The signed-in account\'s direct-message threads, newest message first.',
			),
			new Route(
				name: 'conversations.unread_count',
				method: 'GET',
				path: $base . '/conversations/unread_count',
				handler: ConversationUnreadCountHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Conversations holding an unread message, capped at 99.',
			),
			new Route(
				name: 'conversations.read_all',
				method: 'POST',
				path: $base . '/conversations/read_all',
				handler: ReadAllConversationsHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Mark every unread direct-message thread read.',
			),
			new Route(
				name: 'conversations.show',
				method: 'GET',
				path: $base . '/conversations/{id}',
				handler: ConversationDetailHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'One direct-message thread and a page of its visible messages.',
			),
			new Route(
				name: 'conversations.delete',
				method: 'DELETE',
				path: $base . '/conversations/{id}',
				handler: DeleteConversationHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Remove a direct-message thread from the account\'s list; no message is deleted.',
			),
			new Route(
				name: 'timelines.home',
				method: 'GET',
				path: $base . '/timelines/home',
				handler: HomeTimelineHandler::class,
				requiresAuth: true,
				summary: 'The signed-in account\'s home timeline.',
			),
			new Route(
				name: 'followed_tags.list',
				method: 'GET',
				path: $base . '/followed_tags',
				handler: FollowedTagsHandler::class,
				requiresAuth: true,
				summary: 'The signed-in account\'s followed hashtags, newest first.',
			),
			new Route(
				name: 'followed_tags.follow',
				method: 'POST',
				path: $base . '/followed_tags',
				handler: FollowHashtagHandler::class,
				requiresAuth: true,
				summary: 'Follow a hashtag; following it again is a successful no-op.',
			),
			new Route(
				name: 'followed_tags.unfollow',
				method: 'DELETE',
				path: $base . '/followed_tags/{tag}',
				handler: UnfollowHashtagHandler::class,
				requiresAuth: true,
				summary: 'Unfollow a hashtag; an absent follow is a successful no-op.',
			),
			new Route(
				name: 'domain_hides.list',
				method: 'GET',
				path: $base . '/domain_hides',
				handler: DomainHidesHandler::class,
				requiresAuth: true,
				summary: 'The signed-in account\'s personal domain hides, newest first.',
			),
			new Route(
				name: 'domain_hides.hide',
				method: 'POST',
				path: $base . '/domain_hides',
				handler: HideDomainHandler::class,
				requiresAuth: true,
				summary: 'Hide a whole domain for the signed-in account; idempotent per domain.',
			),
			new Route(
				name: 'domain_hides.unhide',
				method: 'DELETE',
				path: $base . '/domain_hides/{domain}',
				handler: UnhideDomainHandler::class,
				requiresAuth: true,
				summary: 'Remove a personal domain hide; an absent hide is a successful no-op.',
			),
			new Route(
				name: 'recommendations.get',
				method: 'GET',
				path: $base . '/recommendations',
				handler: GetRecommendationsHandler::class,
				requiresAuth: true,
				summary: 'Read a consent-aware ranked For You page.',
			),
			new Route(
				name: 'recommendations.preferences.get',
				method: 'GET',
				path: $base . '/recommendations/preferences',
				handler: GetRecommendationPreferencesHandler::class,
				requiresAuth: true,
				summary: 'Read the reader recommendation preferences and consent.',
			),
			new Route(
				name: 'recommendations.preferences.update',
				method: 'PATCH',
				path: $base . '/recommendations/preferences',
				handler: UpdateRecommendationPreferencesHandler::class,
				requiresAuth: true,
				summary: 'Update interests, languages, feed opt-in and behavioral consent.',
			),
			new Route(
				name: 'recommendations.feedback.create',
				method: 'POST',
				path: $base . '/recommendations/feedback',
				handler: CreateRecommendationFeedbackHandler::class,
				requiresAuth: true,
				rateLimit: '120/900',
				summary: 'Record more, less or hide feedback for one candidate.',
			),
			new Route(
				name: 'recommendations.signals.create',
				method: 'POST',
				path: $base . '/recommendations/signals',
				handler: CreateRecommendationSignalHandler::class,
				requiresAuth: true,
				rateLimit: '300/900',
				summary: 'Record an explicit behavioral signal after consent.',
			),
			new Route(
				name: 'recommendations.export',
				method: 'GET',
				path: $base . '/recommendations/export',
				handler: ExportRecommendationDataHandler::class,
				requiresAuth: true,
				summary: 'Export the reader own preferences, feedback and signals.',
			),
			new Route(
				name: 'recommendations.data.delete',
				method: 'DELETE',
				path: $base . '/recommendations/data',
				handler: DeleteRecommendationDataHandler::class,
				requiresAuth: true,
				summary: 'Delete the reader own recommendation data.',
			),
			new Route(
				name: 'account.export',
				method: 'GET',
				path: $base . '/account/export',
				handler: ExportAccountDataHandler::class,
				requiresAuth: true,
				summary: 'Export every core-owned row and blob of the signed-in account.',
			),
			new Route(
				name: 'account.data.delete',
				method: 'DELETE',
				path: $base . '/account/data',
				handler: DeleteAccountDataHandler::class,
				requiresAuth: true,
				summary: 'Delete every core-owned row and blob of the signed-in account.',
			),
			new Route(
				name: 'account.deletion.status',
				method: 'GET',
				path: $base . '/account/deletion',
				handler: AccountDeletionStatusHandler::class,
				requiresAuth: true,
				summary: 'Read the durable state and result of the signed-in account deletion.',
			),
			new Route(
				name: 'stories.list',
				method: 'GET',
				path: $base . '/stories',
				handler: StoriesHandler::class,
				requiresAuth: true,
				summary: 'Active followers-only stories for the signed-in reader.',
			),
			new Route(
				name: 'stories.create',
				method: 'POST',
				path: $base . '/stories',
				handler: CreateStoryHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Publish a short-lived image or video story to followers.',
			),
			new Route(
				name: 'stories.get',
				method: 'GET',
				path: $base . '/stories/{id}',
				handler: ShowStoryHandler::class,
				requiresAuth: true,
				summary: 'Read one visible story.',
			),
			new Route(
				name: 'stories.delete',
				method: 'DELETE',
				path: $base . '/stories/{id}',
				handler: DeleteStoryHandler::class,
				requiresAuth: true,
				summary: 'Withdraw a story and federate its Delete.',
			),
			new Route(
				name: 'stories.media',
				method: 'GET',
				path: $base . '/stories/{id}/media',
				handler: ShowStoryMediaHandler::class,
				requiresAuth: true,
				summary: 'Read the bytes of one visible story image or video.',
			),
			new Route(
				name: 'stories.views.create',
				method: 'POST',
				path: $base . '/stories/{id}/views',
				handler: RecordStoryViewHandler::class,
				requiresAuth: true,
				rateLimit: '240/60',
				summary: 'Record one private story view receipt.',
			),
			new Route(
				name: 'stories.viewers',
				method: 'GET',
				path: $base . '/stories/{id}/viewers',
				handler: StoryViewersHandler::class,
				requiresAuth: true,
				summary: 'Owner-only story view receipts.',
			),
			new Route(
				name: 'stories.reactions.create',
				method: 'POST',
				path: $base . '/stories/{id}/reactions',
				handler: CreateStoryReactionHandler::class,
				requiresAuth: true,
				rateLimit: '120/900',
				summary: 'Add a private reaction to a visible story.',
			),
			new Route(
				name: 'stories.reactions.unreact',
				method: 'DELETE',
				path: $base . '/stories/{id}/reactions/{emoji}',
				handler: UnreactFromStoryHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove the signed-in account\'s emoji reaction from a visible story.',
			),
			new Route(
				name: 'stories.reactions.list',
				method: 'GET',
				path: $base . '/stories/{id}/reactions',
				handler: StoryReactionsHandler::class,
				requiresAuth: true,
				summary: 'Read the private reactions of a visible story.',
			),
			new Route(
				name: 'stories.replies.create',
				method: 'POST',
				path: $base . '/stories/{id}/replies',
				handler: CreateStoryReplyHandler::class,
				requiresAuth: true,
				rateLimit: '120/900',
				summary: 'Add a private reply to a visible story.',
			),
			new Route(
				name: 'stories.replies.list',
				method: 'GET',
				path: $base . '/stories/{id}/replies',
				handler: StoryRepliesHandler::class,
				requiresAuth: true,
				summary: 'Read private replies to a visible story.',
			),
			new Route(
				name: 'followers.list',
				method: 'GET',
				path: $base . '/followers',
				handler: FollowersHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Actors that follow the signed-in account.',
			),
			new Route(
				name: 'followers.follow',
				method: 'POST',
				path: $base . '/followers',
				handler: FollowHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Record a remote follower and its inbox; idempotent per actor.',
			),
			new Route(
				name: 'followers.unfollow',
				method: 'DELETE',
				path: $base . '/followers/{id}',
				handler: UnfollowHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Forget a follower and stop delivering to it.',
			),
			new Route(
				name: 'follow_requests.list',
				method: 'GET',
				path: $base . '/follow-requests',
				handler: FollowRequestsHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Pending follow requests for a locked account.',
			),
			new Route(
				name: 'follow_requests.accept',
				method: 'POST',
				path: $base . '/follow-requests/{id}/accept',
				handler: AcceptFollowRequestHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Accept one pending follow request and queue the signed Accept.',
			),
			new Route(
				name: 'follow_requests.reject',
				method: 'POST',
				path: $base . '/follow-requests/{id}/reject',
				handler: RejectFollowRequestHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Reject one pending follow request and queue the signed Reject.',
			),
			new Route(
				name: 'blocks.list',
				method: 'GET',
				path: $base . '/blocks',
				handler: BlocksHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Actors the signed-in account blocks.',
			),
			new Route(
				name: 'blocks.block',
				method: 'POST',
				path: $base . '/blocks',
				handler: BlockActorHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Block a remote actor for the signed-in account; idempotent per actor.',
			),
			new Route(
				name: 'blocks.unblock',
				method: 'DELETE',
				path: $base . '/blocks/{id}',
				handler: UnblockActorHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove one of the signed-in account\'s blocks.',
			),
			new Route(
				name: 'following.follow',
				method: 'POST',
				path: $base . '/following',
				handler: FollowRemoteActorHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Store a pending follow and queue a signed Follow to its inbox.',
			),
			new Route(
				name: 'following.unfollow',
				method: 'DELETE',
				path: $base . '/following/{id}',
				handler: UnfollowRemoteActorHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove a followed actor and queue a signed Undo to its inbox.',
			),
			new Route(
				name: 'following.retry',
				method: 'POST',
				path: $base . '/following/{id}/retry',
				handler: RetryFollowHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Queue the same logical Follow again after its delivery was abandoned.',
			),
			new Route(
				name: 'federation.deliveries.list',
				method: 'GET',
				path: $base . '/federation/deliveries',
				handler: InteractionDeliveriesHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Where the signed-in account\'s outbound interaction deliveries got to; metadata only, never payloads.',
			),
			new Route(
				name: 'federation.deliveries.retry',
				method: 'POST',
				path: $base . '/federation/deliveries/{id}/retry',
				handler: RetryFederationDeliveryHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Revive one dead-lettered federation delivery of this account.',
			),
			new Route(
				name: 'accounts.show',
				method: 'GET',
				path: $base . '/accounts/{id}',
				handler: ShowLocalAccountHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Public profile of one local account, with the viewer relationship when authenticated.',
			),
			new Route(
				name: 'accounts.statuses',
				method: 'GET',
				path: $base . '/accounts/{id}/statuses',
				handler: AccountStatusesHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Profile timeline of one local account, scoped to the viewer.',
			),
			new Route(
				name: 'accounts.tagged',
				method: 'GET',
				path: $base . '/accounts/{id}/tagged',
				handler: TaggedPostsHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Photo posts naming the account, each read with the viewer\'s own visibility.',
			),
			new Route(
				name: 'accounts.move.status',
				method: 'GET',
				path: $base . '/accounts/me/move',
				handler: AccountMoveStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/60',
				summary: 'Read the signed-in account’s ActivityPub move status.',
			),
			new Route(
				name: 'accounts.move.start',
				method: 'POST',
				path: $base . '/accounts/me/move',
				handler: StartAccountMoveHandler::class,
				requiresAuth: true,
				rateLimit: '3/3600',
				summary: 'Start an irreversible ActivityPub account move to a reciprocating actor.',
			),
			new Route(
				name: 'accounts.follow',
				method: 'POST',
				path: $base . '/accounts/{id}/follow',
				handler: FollowLocalAccountHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Follow one local account; idempotent per relationship.',
			),
			new Route(
				name: 'accounts.unfollow',
				method: 'DELETE',
				path: $base . '/accounts/{id}/follow',
				handler: UnfollowLocalAccountHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove a local follow; an absent edge is a successful no-op.',
			),
			new Route(
				name: 'notifications.list',
				method: 'GET',
				path: $base . '/notifications',
				handler: NotificationsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Unread notifications of the signed-in account plus the unread count, newest first.',
			),
			new Route(
				name: 'notifications.unread_count',
				method: 'GET',
				path: $base . '/notifications/unread_count',
				handler: NotificationUnreadCountHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Unread notification count of the signed-in account.',
			),
			new Route(
				name: 'notifications.dismiss',
				method: 'POST',
				path: $base . '/notifications/{id}/dismiss',
				handler: DismissNotificationHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Mark one notification of the signed-in account read.',
			),
			new Route(
				name: 'notifications.clear',
				method: 'POST',
				path: $base . '/notifications/clear',
				handler: ClearNotificationsHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Mark every unread notification of the signed-in account read.',
			),
			new Route(
				name: 'notifications.requests',
				method: 'GET',
				path: $base . '/notifications/requests',
				handler: NotificationRequestsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Held notification senders of the signed-in account, newest first.',
			),
			new Route(
				name: 'notifications.requests.accept',
				method: 'POST',
				path: $base . '/notifications/requests/{id}/accept',
				handler: NotificationRequestActionHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Accept a held sender and release its eligible notifications without re-notifying.',
			),
			new Route(
				name: 'notifications.requests.dismiss',
				method: 'POST',
				path: $base . '/notifications/requests/{id}/dismiss',
				handler: NotificationRequestActionHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Dismiss a held sender and suppress its held notifications.',
			),
			new Route(
				name: 'notifications.requests.revoke',
				method: 'DELETE',
				path: $base . '/notifications/requests/{id}',
				handler: NotificationRequestActionHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Revoke an explicit sender decision so the category policy applies again.',
			),
			new Route(
				name: 'notifications.policy',
				method: 'GET',
				path: $base . '/notifications/policy',
				handler: NotificationPolicyHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Notification sender-category policy of the signed-in account.',
			),
			new Route(
				name: 'notifications.policy.update',
				method: 'PATCH',
				path: $base . '/notifications/policy',
				handler: NotificationPolicyHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Change sender-category actions or the new-account threshold; existing events keep their status.',
			),
			new Route(
				name: 'conversations.mute.status',
				method: 'GET',
				path: $base . '/conversations/{id}/mute',
				handler: ConversationMuteStatusHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Read whether a thread is muted by the signed-in account.',
			),
			new Route(
				name: 'conversations.mute',
				method: 'POST',
				path: $base . '/conversations/{id}/mute',
				handler: MuteConversationHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				summary: 'Mute notification alerts for one thread root, local or remote.',
			),
			new Route(
				name: 'conversations.unmute',
				method: 'DELETE',
				path: $base . '/conversations/{id}/mute',
				handler: UnmuteConversationHandler::class,
				requiresAuth: true,
				rateLimit: '60/900',
				summary: 'Remove a thread notification mute; posts and replies are never affected.',
			),
			new Route(
				name: 'inbox',
				method: 'POST',
				path: '/inbox',
				handler: InboxHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Receive a signed ActivityPub activity from a remote server.',
			),
			new Route(
				name: 'inbox.shared',
				method: 'POST',
				path: '/inbox/shared',
				handler: InboxHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Receive a signed activity for any local actor through the shared inbox.',
			),
			new Route(
				name: 'actors.get',
				method: 'GET',
				path: '/@{handle}',
				handler: ActorHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'ActivityStreams actor document of a local account.',
			),
			new Route(
				name: 'actors.followers',
				method: 'GET',
				path: '/@{handle}/followers',
				handler: FollowersCollectionHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'OrderedCollection of the actors following a local account.',
			),
			new Route(
				name: 'actors.following',
				method: 'GET',
				path: '/@{handle}/following',
				handler: FollowingCollectionHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'OrderedCollection of the actors a local account follows.',
			),
			new Route(
				name: 'actors.featured',
				method: 'GET',
				path: '/@{handle}/featured',
				handler: ActorFeaturedHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'OrderedCollection of an account pinned public notes.',
			),
			new Route(
				name: 'actors.collections',
				method: 'GET',
				path: '/@{handle}/collections',
				handler: ActorCollectionsHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Viewer-scoped media collections of a local account.',
			),
			new Route(
				name: 'actors.outbox',
				method: 'GET',
				path: '/@{handle}/outbox',
				handler: OutboxHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'OrderedCollection of a local account\'s public posts as Create activities.',
			),
			new Route(
				name: 'actors.post.replies',
				method: 'GET',
				path: '/@{handle}/{token}/replies',
				handler: PostEngagementCollectionsHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Cursor-paged OrderedCollection of a local post\'s direct replies as note ids, under the author\'s actor path.',
			),
			new Route(
				name: 'actors.post.likes',
				method: 'GET',
				path: '/@{handle}/{token}/likes',
				handler: PostEngagementCollectionsHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Cursor-paged OrderedCollection of the actors observed liking a local post; peer-reported totals are not enumerated.',
			),
			new Route(
				name: 'actors.post.shares',
				method: 'GET',
				path: '/@{handle}/{token}/shares',
				handler: PostEngagementCollectionsHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Cursor-paged OrderedCollection of the actors observed sharing a local post through Announce activities.',
			),
			new Route(
				name: 'mastodon.instance',
				method: 'GET',
				path: $mastodon . '/instance',
				handler: MastodonInstanceHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Mastodon-compatible instance description with configured metadata and local stats.',
			),
			new Route(
				name: 'mastodon.custom_emojis',
				method: 'GET',
				path: $mastodon . '/custom_emojis',
				handler: MastodonCustomEmojisHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Mastodon-compatible custom emoji list with picker visibility flags.',
			),
			new Route(
				name: 'mastodon.instance.custom_emojis',
				method: 'GET',
				path: $mastodon . '/instance/custom_emojis',
				handler: MastodonCustomEmojisHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Alias of custom_emojis at the instance path Mastodon clients poll.',
			),
			new Route(
				name: 'mastodon.media.upload',
				method: 'POST',
				path: $mastodon . '/media',
				handler: MastodonMediaUploadHandler::class,
				requiresAuth: true,
				rateLimit: '20/900',
				requiredScopes: ['write:media'],
				summary: 'Upload one image through the Mastodon shape.',
			),
			new Route(
				name: 'mastodon.media.update',
				method: 'PUT',
				path: $mastodon . '/media/{id}',
				handler: MastodonUpdateMediaHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:media'],
				summary: 'Update an unattached media description before it is used in a status.',
			),
			new Route(
				name: 'mastodon.media.delete',
				method: 'DELETE',
				path: $mastodon . '/media/{id}',
				handler: MastodonDeleteMediaHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:media'],
				summary: 'Delete an owned media attachment that is not attached to a status.',
			),
			new Route(
				name: 'mastodon.timelines.public',
				method: 'GET',
				path: $mastodon . '/timelines/public',
				handler: MastodonPublicTimelineHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Public local statuses in the Mastodon shape.',
			),
			new Route(
				name: 'mastodon.timelines.tag',
				method: 'GET',
				path: $mastodon . '/timelines/tag/{tag}',
				handler: MastodonHashtagTimelineHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Public local statuses carrying a hashtag.',
			),
			new Route(
				name: 'mastodon.trends.tags',
				method: 'GET',
				path: $mastodon . '/trends/tags',
				handler: MastodonTrendsTagsHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Top hashtags over a bounded recent window with daily history.',
			),
			new Route(
				name: 'mastodon.featured_tags.list',
				method: 'GET',
				path: $mastodon . '/featured_tags',
				handler: MastodonFeaturedTagsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:accounts'],
				summary: 'The signed-in account\'s featured hashtags with post counts, unpaged.',
			),
			new Route(
				name: 'mastodon.featured_tags.create',
				method: 'POST',
				path: $mastodon . '/featured_tags',
				handler: MastodonFeatureTagHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:accounts'],
				summary: 'Pin a hashtag to the signed-in account\'s profile.',
			),
			new Route(
				name: 'mastodon.featured_tags.delete',
				method: 'DELETE',
				path: $mastodon . '/featured_tags/{id}',
				handler: MastodonUnfeatureTagHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:accounts'],
				summary: 'Unpin a featured hashtag; {id} is the tag name with or without #.',
			),
			new Route(
				name: 'mastodon.featured_tags.suggestions',
				method: 'GET',
				path: $mastodon . '/featured_tags/suggestions',
				handler: MastodonFeaturedTagSuggestionsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:accounts'],
				summary: 'Hashtags the signed-in account posts with most and has not featured.',
			),
			new Route(
				name: 'mastodon.accounts.featured_tags',
				method: 'GET',
				path: $mastodon . '/accounts/{id}/featured_tags',
				handler: MastodonAccountFeaturedTagsHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'An account\'s featured hashtags with public post counts.',
			),
			new Route(
				name: 'mastodon.accounts.note',
				method: 'POST',
				path: $mastodon . '/accounts/{id}/note',
				handler: MastodonAccountNoteHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:accounts'],
				summary: 'Set or clear the signed-in account\'s private note about another account.',
			),
			new Route(
				name: 'mastodon.accounts.pin',
				method: 'POST',
				path: $mastodon . '/accounts/{id}/pin',
				handler: MastodonPinAccountHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:accounts'],
				summary: 'Feature a followed account on the signed-in account\'s profile.',
			),
			new Route(
				name: 'mastodon.accounts.unpin',
				method: 'POST',
				path: $mastodon . '/accounts/{id}/unpin',
				handler: MastodonUnpinAccountHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:accounts'],
				summary: 'Stop featuring an account; unfeaturing a non-featured account is a no-op.',
			),
			new Route(
				name: 'mastodon.endorsements.list',
				method: 'GET',
				path: $mastodon . '/endorsements',
				handler: MastodonEndorsementsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:accounts'],
				summary: 'The signed-in account\'s featured accounts, newest first.',
			),
			new Route(
				name: 'mastodon.accounts.familiar_followers',
				method: 'GET',
				path: $mastodon . '/accounts/familiar_followers',
				handler: MastodonFamiliarFollowersHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:accounts'],
				summary: 'Which of the viewer\'s follows also follow each requested account.',
			),
			new Route(
				name: 'mastodon.timelines.home',
				method: 'GET',
				path: $mastodon . '/timelines/home',
				handler: MastodonHomeTimelineHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:statuses'],
				summary: 'The signed-in account home timeline with followed remote posts.',
			),
			new Route(
				name: 'mastodon.statuses.show',
				method: 'GET',
				path: $mastodon . '/statuses/{id}',
				handler: MastodonStatusHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Read one local status in the Mastodon shape.',
			),
			new Route(
				name: 'mastodon.statuses.context',
				method: 'GET',
				path: $mastodon . '/statuses/{id}/context',
				handler: MastodonStatusContextHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Visible ancestors and direct replies of one local status.',
			),
			new Route(
				name: 'mastodon.statuses.rebloggers',
				method: 'GET',
				path: $mastodon . '/statuses/{id}/rebloggers',
				handler: MastodonStatusRebloggersHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Accounts that boosted a visible local status, newest first.',
			),
			new Route(
				name: 'mastodon.statuses.favouriters',
				method: 'GET',
				path: $mastodon . '/statuses/{id}/favourited_by',
				handler: MastodonStatusFavouritersHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Accounts that liked a visible local status, newest first.',
			),
			new Route(
				name: 'mastodon.statuses.translate',
				method: 'POST',
				path: $mastodon . '/statuses/{id}/translate',
				handler: MastodonTranslateStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/60',
				summary: 'Translate one visible local status into a provider-supported language.',
			),
			new Route(
				name: 'mastodon.instance.translation_languages',
				method: 'GET',
				path: $mastodon . '/instance/translation_languages',
				handler: MastodonTranslationLanguagesHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Languages advertised by the configured translation provider.',
			),
			new Route(
				name: 'mastodon.statuses.create',
				method: 'POST',
				path: $mastodon . '/statuses',
				handler: MastodonCreateStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:statuses'],
				summary: 'Write a local status through the Mastodon shape, optionally with a poll.',
			),
			new Route(
				name: 'mastodon.statuses.update',
				method: 'PUT',
				path: $mastodon . '/statuses/{id}',
				handler: MastodonUpdateStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:statuses'],
				summary: 'Edit one of the signed-in account\'s statuses through the Mastodon shape.',
			),
			new Route(
				name: 'mastodon.statuses.delete',
				method: 'DELETE',
				path: $mastodon . '/statuses/{id}',
				handler: MastodonDeleteStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:statuses'],
				summary: 'Delete one of the signed-in account\'s statuses.',
			),
			new Route(
				name: 'mastodon.scheduled_statuses.list',
				method: 'GET',
				path: $mastodon . '/scheduled_statuses',
				handler: MastodonScheduledStatusesHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:statuses'],
				summary: 'Scheduled statuses of the signed-in account in the Mastodon shape.',
			),
			new Route(
				name: 'mastodon.scheduled_statuses.show',
				method: 'GET',
				path: $mastodon . '/scheduled_statuses/{id}',
				handler: MastodonScheduledStatusHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				requiredScopes: ['read:statuses'],
				summary: 'Read one scheduled status of the signed-in account.',
			),
			new Route(
				name: 'mastodon.scheduled_statuses.update',
				method: 'PUT',
				path: $mastodon . '/scheduled_statuses/{id}',
				handler: MastodonUpdateScheduledStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:statuses'],
				summary: 'Move a scheduled status to a new time.',
			),
			new Route(
				name: 'mastodon.scheduled_statuses.delete',
				method: 'DELETE',
				path: $mastodon . '/scheduled_statuses/{id}',
				handler: MastodonDeleteScheduledStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:statuses'],
				summary: 'Cancel a scheduled status without publishing it.',
			),
			new Route(
				name: 'mastodon.filters.list',
				method: 'GET',
				path: $mastodon . '/filters',
				handler: MastodonFiltersHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:filters'],
				summary: 'Keyword filters of the signed-in reader in the Mastodon v2 shape.',
			),
			new Route(
				name: 'mastodon.filters.create',
				method: 'POST',
				path: $mastodon . '/filters',
				handler: MastodonCreateFilterHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:filters'],
				summary: 'Create a keyword filter through the Mastodon v2 API.',
			),
			new Route(
				name: 'mastodon.filters.show',
				method: 'GET',
				path: $mastodon . '/filters/{id}',
				handler: MastodonShowFilterHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				requiredScopes: ['read:filters'],
				summary: 'Read one keyword filter in the Mastodon v2 shape.',
			),
			new Route(
				name: 'mastodon.filters.update',
				method: 'PUT',
				path: $mastodon . '/filters/{id}',
				handler: MastodonUpdateFilterHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:filters'],
				summary: 'Replace a keyword filter through the Mastodon v2 API.',
			),
			new Route(
				name: 'mastodon.filters.delete',
				method: 'DELETE',
				path: $mastodon . '/filters/{id}',
				handler: MastodonDeleteFilterHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:filters'],
				summary: 'Delete a keyword filter through the Mastodon v2 API.',
			),
			new Route(
				name: 'mastodon.statuses.reblog',
				method: 'POST',
				path: $mastodon . '/statuses/{id}/reblog',
				handler: MastodonReblogStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:statuses'],
				summary: 'Reblog a visible local status; idempotent per account and status.',
			),
			new Route(
				name: 'mastodon.statuses.unreblog',
				method: 'POST',
				path: $mastodon . '/statuses/{id}/unreblog',
				handler: MastodonUnreblogStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:statuses'],
				summary: 'Remove the signed-in account\'s reblog of a visible local status.',
			),
			new Route(
				name: 'mastodon.statuses.favourite',
				method: 'POST',
				path: $mastodon . '/statuses/{id}/favourite',
				handler: MastodonFavouriteStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:favourites'],
				summary: 'Favourite a visible local status; idempotent per account and status.',
			),
			new Route(
				name: 'mastodon.statuses.unfavourite',
				method: 'POST',
				path: $mastodon . '/statuses/{id}/unfavourite',
				handler: MastodonUnfavouriteStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:favourites'],
				summary: 'Remove the signed-in account\'s favourite from a visible local status.',
			),
			new Route(
				name: 'mastodon.statuses.bookmark',
				method: 'POST',
				path: $mastodon . '/statuses/{id}/bookmark',
				handler: MastodonBookmarkStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:bookmarks'],
				summary: 'Bookmark a visible local status privately; idempotent per account and status.',
			),
			new Route(
				name: 'mastodon.statuses.unbookmark',
				method: 'POST',
				path: $mastodon . '/statuses/{id}/unbookmark',
				handler: MastodonUnbookmarkStatusHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:bookmarks'],
				summary: 'Remove the signed-in account\'s bookmark from a visible local status.',
			),
			new Route(
				name: 'mastodon.bookmarks',
				method: 'GET',
				path: $mastodon . '/bookmarks',
				handler: MastodonBookmarksHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:bookmarks'],
				summary: 'List the signed-in account\'s private bookmarks, newest first.',
			),
			new Route(
				name: 'mastodon.lists.list',
				method: 'GET',
				path: $mastodon . '/lists',
				handler: MastodonListsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:lists'],
				summary: 'List the signed-in account\'s private lists, newest first.',
			),
			new Route(
				name: 'mastodon.lists.create',
				method: 'POST',
				path: $mastodon . '/lists',
				handler: MastodonCreateListHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:lists'],
				summary: 'Create a private named list of accounts the owner follows.',
			),
			new Route(
				name: 'mastodon.lists.show',
				method: 'GET',
				path: $mastodon . '/lists/{id}',
				handler: MastodonListHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:lists'],
				summary: 'Read one list owned by the signed-in account.',
			),
			new Route(
				name: 'mastodon.lists.update',
				method: 'PUT',
				path: $mastodon . '/lists/{id}',
				handler: MastodonUpdateListHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:lists'],
				summary: 'Update the title, replies policy or exclusive flag of one owned list.',
			),
			new Route(
				name: 'mastodon.lists.delete',
				method: 'DELETE',
				path: $mastodon . '/lists/{id}',
				handler: MastodonDeleteListHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:lists'],
				summary: 'Delete one owned list and its membership.',
			),
			new Route(
				name: 'mastodon.lists.accounts',
				method: 'GET',
				path: $mastodon . '/lists/{id}/accounts',
				handler: MastodonListAccountsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:lists'],
				summary: 'List the accounts in one owned list, newest first.',
			),
			new Route(
				name: 'mastodon.lists.accounts.add',
				method: 'POST',
				path: $mastodon . '/lists/{id}/accounts',
				handler: MastodonAddListAccountsHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:lists'],
				summary: 'Add followed local or remote accounts to one owned list; existing membership is idempotent.',
			),
			new Route(
				name: 'mastodon.lists.accounts.remove',
				method: 'DELETE',
				path: $mastodon . '/lists/{id}/accounts',
				handler: MastodonRemoveListAccountsHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:lists'],
				summary: 'Remove accounts from one owned list; absent membership is a no-op.',
			),
			new Route(
				name: 'mastodon.timelines.list',
				method: 'GET',
				path: $mastodon . '/timelines/list/{list_id}',
				handler: MastodonListTimelineHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:lists'],
				summary: 'Statuses from the accounts in one owned list, newest first.',
			),
			new Route(
				name: 'mastodon.polls.show',
				method: 'GET',
				path: $mastodon . '/polls/{id}',
				handler: MastodonPollHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Read one local poll or an imported remote poll from an accepted follow, including the viewer\'s own choices.',
			),
			new Route(
				name: 'mastodon.polls.vote',
				method: 'POST',
				path: $mastodon . '/polls/{id}/votes',
				handler: MastodonVotePollHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:statuses'],
				summary: 'Vote in a visible local poll or an imported remote poll from an accepted follow; an identical retry is idempotent.',
			),
			new Route(
				name: 'mastodon.follow_requests.list',
				method: 'GET',
				path: $mastodon . '/follow_requests',
				handler: MastodonFollowRequestsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:follows'],
				summary: 'List pending inbound Follow requests as Mastodon account objects.',
			),
			new Route(
				name: 'mastodon.follow_requests.authorize',
				method: 'POST',
				path: $mastodon . '/follow_requests/{id}/authorize',
				handler: MastodonAuthorizeFollowRequestHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:follows'],
				summary: 'Accept one pending inbound Follow and queue its signed Accept.',
			),
			new Route(
				name: 'mastodon.follow_requests.reject',
				method: 'POST',
				path: $mastodon . '/follow_requests/{id}/reject',
				handler: MastodonRejectFollowRequestHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:follows'],
				summary: 'Reject one pending inbound Follow and queue its signed Reject.',
			),
			new Route(
					name: 'mastodon.accounts.relationships',
				method: 'GET',
				path: $mastodon . '/accounts/relationships',
				handler: MastodonRelationshipsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:follows'],
				summary: 'Relationships between the signed-in account and local accounts.',
			),
			new Route(
				name: 'mastodon.accounts.follow',
				method: 'POST',
				path: $mastodon . '/accounts/{id}/follow',
				handler: MastodonFollowAccountHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:follows'],
				summary: 'Follow one local account; idempotent per relationship.',
			),
			new Route(
				name: 'mastodon.accounts.unfollow',
				method: 'POST',
				path: $mastodon . '/accounts/{id}/unfollow',
				handler: MastodonUnfollowAccountHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:follows'],
				summary: 'Unfollow one local account; idempotent per relationship.',
			),
			new Route(
				name: 'mastodon.accounts.mute',
				method: 'POST',
				path: $mastodon . '/accounts/{id}/mute',
				handler: MastodonMuteAccountHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:mutes'],
				summary: 'Mute a local account or remote actor, optionally including its notifications.',
			),
			new Route(
				name: 'mastodon.accounts.unmute',
				method: 'POST',
				path: $mastodon . '/accounts/{id}/unmute',
				handler: MastodonUnmuteAccountHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:mutes'],
				summary: 'Remove the signed-in account\'s mute; idempotent.',
			),
			new Route(
				name: 'mastodon.mutes',
				method: 'GET',
				path: $mastodon . '/mutes',
				handler: MastodonMutesHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:mutes'],
				summary: 'List the signed-in account\'s active mutes, newest first.',
			),
			new Route(
				name: 'mastodon.accounts.block',
				method: 'POST',
				path: $mastodon . '/accounts/{id}/block',
				handler: MastodonBlockAccountHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:blocks'],
				summary: 'Block a local account or remote actor; idempotent per relationship.',
			),
			new Route(
				name: 'mastodon.accounts.unblock',
				method: 'POST',
				path: $mastodon . '/accounts/{id}/unblock',
				handler: MastodonUnblockAccountHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:blocks'],
				summary: 'Remove the signed-in account\'s block; idempotent.',
			),
			new Route(
				name: 'mastodon.blocks',
				method: 'GET',
				path: $mastodon . '/blocks',
				handler: MastodonBlocksHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:blocks'],
				summary: 'List the signed-in account\'s blocked accounts, newest first.',
			),
			new Route(
				name: 'mastodon.accounts.update_credentials',
				method: 'PUT',
				path: $mastodon . '/accounts/update_credentials',
				handler: MastodonUpdateCredentialsHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:accounts'],
				summary: 'Update the signed-in account\'s display name, note, avatar and header.',
			),
			new Route(
				name: 'mastodon.accounts.lookup',
				method: 'GET',
				path: $mastodon . '/accounts/lookup',
				handler: MastodonAccountLookupHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:accounts'],
				summary: 'Look up one local or exact remote account by acct handle.',
			),
			new Route(
				name: 'mastodon.accounts.statuses',
				method: 'GET',
				path: $mastodon . '/accounts/{id}/statuses',
				handler: MastodonAccountStatusesHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Statuses of one local account in the Mastodon shape, with viewer-scoped followers-only visibility.',
			),
			new Route(
				name: 'mastodon.accounts.show',
				method: 'GET',
				path: $mastodon . '/accounts/{id}',
				handler: MastodonAccountHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Public profile of one local account in the Mastodon shape.',
			),
			new Route(
				name: 'mastodon.accounts.followers',
				method: 'GET',
				path: $mastodon . '/accounts/{id}/followers',
				handler: MastodonAccountFollowersHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Public followers of one local account, newest first.',
			),
			new Route(
				name: 'mastodon.accounts.following',
				method: 'GET',
				path: $mastodon . '/accounts/{id}/following',
				handler: MastodonAccountFollowingHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Public accounts followed by one local account, newest first.',
			),
			new Route(
				name: 'mastodon.notifications.list',
				method: 'GET',
				path: $mastodon . '/notifications',
				handler: MastodonNotificationsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:notifications'],
				summary: 'Unread notifications for the signed-in local account, newest first.',
			),
			new Route(
				name: 'mastodon.notifications.grouped',
				method: 'GET',
				path: $mastodonV2 . '/notifications',
				handler: MastodonGroupedNotificationsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:notifications'],
				summary: 'Grouped notifications for the signed-in local account in the Mastodon v2 shape.',
			),
			new Route(
				name: 'mastodon.notifications.grouped_unread_count',
				method: 'GET',
				path: $mastodonV2 . '/notifications/unread_count',
				handler: MastodonGroupedNotificationUnreadCountHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:notifications'],
				summary: 'Count of unread notification groups for the signed-in local account.',
			),
			// The {group_key} routes must stay behind every literal
			// /notifications/* path so `unread_count` and `clear` are never
			// swallowed as a key.
			new Route(
				name: 'mastodon.notifications.grouped_show',
				method: 'GET',
				path: $mastodonV2 . '/notifications/{group_key}',
				handler: MastodonGroupedNotificationHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:notifications'],
				summary: 'One grouped notification group by its derived key.',
			),
			new Route(
				name: 'mastodon.notifications.grouped_dismiss',
				method: 'POST',
				path: $mastodonV2 . '/notifications/{group_key}/dismiss',
				handler: MastodonDismissGroupedNotificationHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:notifications'],
				summary: 'Mark every unread notification of one derived group key read.',
			),
			new Route(
				name: 'mastodon.notifications.grouped_clear',
				method: 'POST',
				path: $mastodonV2 . '/notifications/clear',
				handler: MastodonClearNotificationsHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:notifications'],
				summary: 'Mark every unread notification of the signed-in account read (v2 alias).',
			),
			new Route(
				name: 'mastodon.notifications.unread_count',
				method: 'GET',
				path: $mastodon . '/notifications/unread_count',
				handler: MastodonNotificationUnreadCountHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:notifications'],
				summary: 'Capped unread notification count for the signed-in local account.',
			),
			new Route(
				name: 'mastodon.notifications.dismiss',
				method: 'POST',
				path: $mastodon . '/notifications/{id}/dismiss',
				handler: MastodonDismissNotificationHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:notifications'],
				summary: 'Mark one notification of the signed-in account read.',
			),
			new Route(
				name: 'mastodon.notifications.clear',
				method: 'POST',
				path: $mastodon . '/notifications/clear',
				handler: MastodonClearNotificationsHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:notifications'],
				summary: 'Mark every unread notification of the signed-in account read.',
			),
			new Route(
				name: 'mastodon.markers.list',
				method: 'GET',
				path: $mastodon . '/markers',
				handler: MastodonMarkersHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Read anchors of the signed-in account for the supported feeds.',
			),
			new Route(
				name: 'mastodon.markers.update',
				method: 'PUT',
				path: $mastodon . '/markers',
				handler: MastodonUpdateMarkersHandler::class,
				requiresAuth: true,
				rateLimit: '30/60',
				summary: 'Advance or clear read anchors for the supported feeds.',
			),
			new Route(
				name: 'mastodon.conversations.list',
				method: 'GET',
				path: $mastodon . '/conversations',
				handler: MastodonConversationsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:conversations'],
				summary: 'Direct-message threads of the signed-in account as Mastodon Conversation entities.',
			),
			new Route(
				name: 'mastodon.conversations.unread_count',
				method: 'GET',
				path: $mastodon . '/conversations/unread_count',
				handler: MastodonConversationUnreadCountHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:conversations'],
				summary: 'Capped count of unread conversations for the signed-in account.',
			),
			new Route(
				name: 'mastodon.conversations.read_all',
				method: 'POST',
				path: $mastodon . '/conversations/read_all',
				handler: MastodonReadAllConversationsHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:conversations'],
				summary: 'Mark every unread conversation of the signed-in account read.',
			),
			// The {id} routes must stay behind every literal /conversations/*
			// path so `unread_count` and `read_all` are never swallowed as an id.
			new Route(
				name: 'mastodon.conversations.read',
				method: 'POST',
				path: $mastodon . '/conversations/{id}/read',
				handler: MastodonMarkConversationReadHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:conversations'],
				summary: 'Mark one conversation read through its newest message and return the entity.',
			),
			new Route(
				name: 'mastodon.conversations.delete',
				method: 'DELETE',
				path: $mastodon . '/conversations/{id}',
				handler: MastodonDeleteConversationHandler::class,
				requiresAuth: true,
				rateLimit: '30/900',
				requiredScopes: ['write:conversations'],
				summary: 'Remove one conversation from the signed-in account\'s list; no message is deleted.',
			),
			new Route(
				name: 'mastodon.search',
				method: 'GET',
				path: $mastodon . '/search',
				handler: MastodonSearchHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:search'],
				summary: 'Search local data with account scoping and explicitly resolve exact remote handles and status URLs in the Mastodon v2 shape.',
			),
			new Route(
				name: 'mastodon.accounts.verify_credentials',
				method: 'GET',
				path: $mastodon . '/accounts/verify_credentials',
				handler: MastodonVerifyCredentialsHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:accounts'],
				summary: 'The signed-in account in the Mastodon shape.',
			),
			new Route(
				name: 'mastodon.preferences.get',
				method: 'GET',
				path: $mastodon . '/preferences',
				handler: MastodonPreferencesHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['read:accounts'],
				summary: 'The signed-in account\'s posting defaults and reading controls in the Mastodon preference shape.',
			),
			new Route(
				name: 'mastodon.preferences.update',
				method: 'PUT',
				path: $mastodon . '/preferences',
				handler: MastodonUpdatePreferencesHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				requiredScopes: ['write:accounts'],
				summary: 'Update the signed-in account\'s posting defaults and reading controls from a Mastodon-shaped body.',
			),
			new Route(
				name: 'webfinger',
				method: 'GET',
				path: '/.well-known/webfinger',
				handler: WebFingerHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Resolve an acct: handle to the actor document of a local account.',
			),
			new Route(
				name: 'xrpc.identity.createDid',
				method: 'POST',
				path: '/xrpc/com.atproto.identity.createDid',
				handler: PdsXrpcHandler::class,
				requiresAuth: true,
				rateLimit: '10/3600',
				summary: 'Create a DID and repository for the signed-in local account.',
			),
			new Route(
				name: 'xrpc.identity.resolveDid',
				method: 'GET',
				path: '/xrpc/com.atproto.identity.resolveDid',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Resolve a DID hosted by this PDS to its DID document.',
			),
			new Route(
				name: 'xrpc.identity.resolveHandle',
				method: 'GET',
				path: '/xrpc/com.atproto.identity.resolveHandle',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Resolve a handle hosted by this PDS to its DID.',
			),
			new Route(
				name: 'xrpc.identity.resolveIdentity',
				method: 'GET',
				path: '/xrpc/com.atproto.identity.resolveIdentity',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Resolve a locally hosted DID or handle to identity information.',
			),
			new Route(
				name: 'xrpc.identity.rotateKeys',
				method: 'POST',
				path: '/xrpc/com.atproto.identity.rotateKeys',
				handler: PdsXrpcHandler::class,
				requiresAuth: true,
				rateLimit: '5/3600',
				summary: 'Rotate the signing and rotation keys of the signed-in repository.',
			),
			new Route(
				name: 'xrpc.identity.submitPlcOperation',
				method: 'POST',
				path: '/xrpc/com.atproto.identity.submitPlcOperation',
				handler: PdsXrpcHandler::class,
				requiresAuth: true,
				rateLimit: '10/3600',
				summary: 'Re-submit the signed-in account\'s newest signed PLC operation.',
			),
			new Route(
				name: 'xrpc.repo.createRecord',
				method: 'POST',
				path: '/xrpc/com.atproto.repo.createRecord',
				handler: PdsXrpcHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Append a record and a signed repository commit.',
			),
			new Route(
				name: 'xrpc.repo.putRecord',
				method: 'POST',
				path: '/xrpc/com.atproto.repo.putRecord',
				handler: PdsXrpcHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Replace or create a record and append a signed repository commit.',
			),
			new Route(
				name: 'xrpc.repo.deleteRecord',
				method: 'POST',
				path: '/xrpc/com.atproto.repo.deleteRecord',
				handler: PdsXrpcHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'Delete a record and append a signed repository commit.',
			),
			new Route(
				name: 'xrpc.repo.applyWrites',
				method: 'POST',
				path: '/xrpc/com.atproto.repo.applyWrites',
				handler: PdsXrpcHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Apply a batch of record creates, updates and deletes in one commit.',
			),
			new Route(
				name: 'xrpc.repo.uploadBlob',
				method: 'POST',
				path: '/xrpc/com.atproto.repo.uploadBlob',
				handler: PdsXrpcHandler::class,
				requiresAuth: true,
				rateLimit: '60/60',
				summary: 'Store an immutable blob for the signed-in repository.',
			),
			new Route(
				name: 'xrpc.repo.importRepo',
				method: 'POST',
				path: '/xrpc/com.atproto.repo.importRepo',
				handler: PdsXrpcHandler::class,
				requiresAuth: true,
				rateLimit: '5/3600',
				summary: 'Import a CAR archive into the signed-in empty repository.',
			),
			new Route(
				name: 'xrpc.repo.getRecord',
				method: 'GET',
				path: '/xrpc/com.atproto.repo.getRecord',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Read one record from a public repository.',
			),
			new Route(
				name: 'xrpc.repo.listRecords',
				method: 'GET',
				path: '/xrpc/com.atproto.repo.listRecords',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Page through a collection of a public repository.',
			),
			new Route(
				name: 'xrpc.repo.listMissingBlobs',
				method: 'GET',
				path: '/xrpc/com.atproto.repo.listMissingBlobs',
				handler: PdsXrpcHandler::class,
				requiresAuth: true,
				rateLimit: '120/60',
				summary: 'List repository blob references whose bytes are missing at this PDS.',
			),
			new Route(
				name: 'xrpc.repo.describeRepo',
				method: 'GET',
				path: '/xrpc/com.atproto.repo.describeRepo',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Describe a public repository and its collections.',
			),
			new Route(
				name: 'xrpc.server.describeServer',
				method: 'GET',
				path: '/xrpc/com.atproto.server.describeServer',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Describe this PDS and the handle domains it serves.',
			),
			new Route(
				name: 'xrpc.sync.getRepo',
				method: 'GET',
				path: '/xrpc/com.atproto.sync.getRepo',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'Export the full repository as a CAR archive.',
			),
			new Route(
				name: 'xrpc.sync.getBlocks',
				method: 'GET',
				path: '/xrpc/com.atproto.sync.getBlocks',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Export requested repository blocks as CARv1.',
			),
			new Route(
				name: 'xrpc.sync.subscribeRepos',
				method: 'GET',
				path: '/xrpc/com.atproto.sync.subscribeRepos',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '10/60',
				summary: 'WebSocket firehose for repository commits; plain HTTP answers 426.',
			),
			new Route(
				name: 'xrpc.sync.getLatestCommit',
				method: 'GET',
				path: '/xrpc/com.atproto.sync.getLatestCommit',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Read the current commit CID and revision of a repository.',
			),
			new Route(
				name: 'xrpc.sync.getRepoStatus',
				method: 'GET',
				path: '/xrpc/com.atproto.sync.getRepoStatus',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Read the active status and current revision of a hosted repository.',
			),
			new Route(
				name: 'xrpc.sync.getRecord',
				method: 'GET',
				path: '/xrpc/com.atproto.sync.getRecord',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Return a record with the CAR blocks needed to verify its MST proof.',
			),
			new Route(
				name: 'xrpc.sync.listRepos',
				method: 'GET',
				path: '/xrpc/com.atproto.sync.listRepos',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '60/60',
				summary: 'List repositories hosted by this PDS.',
			),
			new Route(
				name: 'xrpc.sync.getBlob',
				method: 'GET',
				path: '/xrpc/com.atproto.sync.getBlob',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Read an immutable blob from a public repository.',
			),
			new Route(
				name: 'xrpc.sync.listBlobs',
				method: 'GET',
				path: '/xrpc/com.atproto.sync.listBlobs',
				handler: PdsXrpcHandler::class,
				requiresAuth: false,
				rateLimit: '120/60',
				summary: 'Page through the blobs of a public repository.',
			),
		];

		return new RouteManifest(...array_merge($routes, self::compatibilityAliases($routes, $base, $mastodon)));
	}

	/**
	 * The Nextcloud Social app and its clients call the Mastodon API under
	 * `/api/v1`, while this contract keeps it under a configurable prefix.
	 *
	 * Every Mastodon route whose native `/api/v1` path is not already taken is
	 * also served at that path. Native routes always win, so the alias layer
	 * cannot change the meaning of an existing endpoint.
	 *
	 * @param list<Route> $routes
	 *
	 * @return list<Route>
	 */
	private static function compatibilityAliases(array $routes, string $base, string $mastodon): array
	{
		$taken = [];
		foreach ($routes as $route) {
			$taken[$route->method . ' ' . $route->path] = true;
		}

		$aliases = [];
		foreach ($routes as $route) {
			if (!str_starts_with($route->path, $mastodon . '/')) {
				continue;
			}

			$path = $base . substr($route->path, strlen($mastodon));
			$key = $route->method . ' ' . $path;
			if (isset($taken[$key])) {
				continue;
			}

			$taken[$key] = true;
			$aliases[] = new Route(
				name: 'compat.' . $route->name,
				method: $route->method,
				path: $path,
				handler: $route->handler,
				requiresAuth: $route->requiresAuth,
				rateLimit: $route->rateLimit,
				summary: 'Nextcloud-compatible alias of ' . $route->name . '.',
				requiredScopes: $route->requiredScopes,
			);
		}

		return $aliases;
	}
}
