<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core;

use AlohaSocial\Core\Domain\Account\AccountDataRepository;
use AlohaSocial\Core\Domain\Account\AccountEndorsementRepository;
use AlohaSocial\Core\Domain\Account\AccountNoteRepository;
use AlohaSocial\Core\Domain\Account\FeaturedTagRepository;
use AlohaSocial\Core\Domain\Account\InMemoryAccountEndorsementRepository;
use AlohaSocial\Core\Domain\Account\InMemoryAccountNoteRepository;
use AlohaSocial\Core\Domain\Account\InMemoryFeaturedTagRepository;
use AlohaSocial\Core\Domain\Account\PdoAccountEndorsementRepository;
use AlohaSocial\Core\Domain\Account\PdoAccountNoteRepository;
use AlohaSocial\Core\Domain\Account\PdoFeaturedTagRepository;
use AlohaSocial\Core\Domain\Account\PdoAccountDataRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoBlobUrlBuilder;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventSource;
use AlohaSocial\Core\Domain\Atproto\AtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoInteractionRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoInteractionTargetPolicy;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoDestructiveVerifier;
use AlohaSocial\Core\Domain\Atproto\AtprotoFollowRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingEventRepository;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoFollowRepository;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoLabelerRepository;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoPendingEventRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoFollowRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoLabelerRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoPendingEventRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublisher;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoInteractionRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInteractionRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsMigrationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsMigrationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsConfig;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsDirectory;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcReader;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Federation\ActivityLog;
use AlohaSocial\Core\Domain\Federation\ActorInboxResolver;
use AlohaSocial\Core\Domain\Federation\ActorResolver;
use AlohaSocial\Core\Domain\Federation\BlockedActorPolicy;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\EmptyInboxResolver;
use AlohaSocial\Core\Domain\Federation\FollowPolicy;
use AlohaSocial\Core\Domain\Federation\FollowerInboxResolver;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryActivityLog;
use AlohaSocial\Core\Domain\Federation\InMemoryBlockRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\PdoInboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowerRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryMuteRepository;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryHiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteThreadRepository;
use AlohaSocial\Core\Domain\Federation\InboxResolver;
use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileWriter;
use AlohaSocial\Core\Domain\Federation\MentionResolver;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Recommendation\InMemoryRecommendationSnapshotCache;
use AlohaSocial\Core\Domain\Recommendation\PdoRecommendationCandidateSource;
use AlohaSocial\Core\Domain\Recommendation\PdoRecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidateSource;
use AlohaSocial\Core\Domain\Recommendation\RecommendationRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSnapshotCache;
use AlohaSocial\Core\Domain\Story\PdoStoryRepository;
use AlohaSocial\Core\Domain\Story\StoryRepository;
use AlohaSocial\Core\Domain\Filter\FilterRuleRepository;
use AlohaSocial\Core\Domain\Filter\InMemoryFilterRuleRepository;
use AlohaSocial\Core\Domain\Filter\PdoFilterRuleRepository;
use AlohaSocial\Core\Domain\Federation\PdoBlockRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowerRepository;
use AlohaSocial\Core\Domain\Federation\PdoAccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\PdoFollowingRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryAccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\AccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\PdoMuteRepository;
use AlohaSocial\Core\Domain\Federation\PdoHiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\PdoRemotePostRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryPendingRemoteUpdateStore;
use AlohaSocial\Core\Domain\Federation\InMemoryInteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryPostDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteBackfillCheckpointStore;
use AlohaSocial\Core\Domain\Federation\InMemoryRemoteObjectTombstoneStore;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePollRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryPeerCapabilityStore;
use AlohaSocial\Core\Domain\Federation\InMemoryRemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\PeerCapabilityStore;
use AlohaSocial\Core\Domain\Federation\PendingRemoteUpdateStore;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PostDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PdoPeerCapabilityStore;
use AlohaSocial\Core\Domain\Federation\PdoPendingRemoteUpdateStore;
use AlohaSocial\Core\Domain\Federation\PdoPostDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PdoInteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemoteBackfillCheckpointStore;
use AlohaSocial\Core\Domain\Federation\PdoRemoteObjectTombstoneStore;
use AlohaSocial\Core\Domain\Federation\PdoRemotePollRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillCheckpointStore;
use AlohaSocial\Core\Domain\Federation\RemoteObjectTombstoneStore;
use AlohaSocial\Core\Domain\Federation\RemotePollRepository;
use AlohaSocial\Core\Domain\Federation\RemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\PdoRemoteThreadRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\RemotePostImporter;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteThreadRepository;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\InMemoryAttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaRenditionRepository;
use AlohaSocial\Core\Domain\Media\PdoAttachmentRepository;
use AlohaSocial\Core\Domain\Media\PdoMediaRenditionRepository;
use AlohaSocial\Core\Domain\Notification\InMemoryNotificationRepository;
use AlohaSocial\Core\Domain\Notification\ConversationMuteRepository;
use AlohaSocial\Core\Domain\Conversation\ConversationMarkerRepository;
use AlohaSocial\Core\Domain\Conversation\InMemoryConversationMarkerRepository;
use AlohaSocial\Core\Domain\Conversation\PdoConversationMarkerRepository;
use AlohaSocial\Core\Domain\Notification\NotificationEventSink;
use AlohaSocial\Core\Domain\Notification\NotificationPolicy;
use AlohaSocial\Core\Domain\Notification\NotificationPolicyRepository;
use AlohaSocial\Core\Domain\Notification\NotificationRelationshipReader;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Notification\NotificationSenderAge;
use AlohaSocial\Core\Domain\Notification\NotificationSenderRepository;
use AlohaSocial\Core\Domain\Notification\NotificationThreadResolver;
use AlohaSocial\Core\Domain\Notification\NotificationTypePolicy;
use AlohaSocial\Core\Domain\Notification\PdoConversationMuteRepository;
use AlohaSocial\Core\Domain\Notification\PdoNotificationPolicyRepository;
use AlohaSocial\Core\Domain\Notification\PdoNotificationSenderRepository;
use AlohaSocial\Core\Domain\Notification\PdoNotificationRepository;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\DirectMessagePolicy;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Interaction\InMemoryReactionRepository;
use AlohaSocial\Core\Domain\Interaction\PdoReactionRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryBookmarkRepository;
use AlohaSocial\Core\Domain\Post\InMemoryBoostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryFavouriteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPollVoteRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\PdoBookmarkRepository;
use AlohaSocial\Core\Domain\Post\PdoBoostRepository;
use AlohaSocial\Core\Domain\Post\PdoFavouriteRepository;
use AlohaSocial\Core\Domain\Post\PdoPollVoteRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRevisionRepository;
use AlohaSocial\Core\Domain\Post\InMemoryQuoteGrantRepository;
use AlohaSocial\Core\Domain\Post\InMemoryReplyGrantRepository;
use AlohaSocial\Core\Domain\Post\PdoQuoteGrantRepository;
use AlohaSocial\Core\Domain\Post\PdoReplyGrantRepository;
use AlohaSocial\Core\Domain\Post\QuoteGrantRepository;
use AlohaSocial\Core\Domain\Post\QuotePolicy;
use AlohaSocial\Core\Domain\Post\ReplyGrantRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRevisionRepository;
use AlohaSocial\Core\Domain\Post\PostRevisionRepository;
use AlohaSocial\Core\Domain\Post\PollVoteCounter;
use AlohaSocial\Core\Domain\Post\PollVoteRepository;
use AlohaSocial\Core\Domain\Moderation\HeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\PdoHeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\PdoModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\PdoReportRepository;
use AlohaSocial\Core\Domain\Moderation\PostHoldPolicy;
use AlohaSocial\Core\Domain\Moderation\ReportRepository;
use AlohaSocial\Core\Domain\Search\PdoSearchIndex;
use AlohaSocial\Core\Domain\Search\PdoTrendRepository;
use AlohaSocial\Core\Domain\Search\RemoteActorSearch;
use AlohaSocial\Core\Domain\Search\SearchIndex;
use AlohaSocial\Core\Domain\Search\TrendRepository;
use AlohaSocial\Core\Domain\Scheduling\InMemoryScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\PdoScheduledPostRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostRepository;
use AlohaSocial\Core\Domain\Timeline\AccountListRepository;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagRepository;
use AlohaSocial\Core\Domain\Timeline\InMemoryAccountListRepository;
use AlohaSocial\Core\Domain\Timeline\InMemoryFollowedHashtagRepository;
use AlohaSocial\Core\Domain\Timeline\InMemoryHomeTimelineRepository;
use AlohaSocial\Core\Domain\Timeline\FeedMarkerRepository;
use AlohaSocial\Core\Domain\Timeline\FeedPreferenceRepository;
use AlohaSocial\Core\Domain\Timeline\InMemoryFeedMarkerRepository;
use AlohaSocial\Core\Domain\Preference\InMemoryUserPreferenceRepository;
use AlohaSocial\Core\Domain\Preference\PdoUserPreferenceRepository;
use AlohaSocial\Core\Domain\Preference\UserPreferenceRepository;
use AlohaSocial\Core\Domain\Timeline\InMemoryFeedPreferenceRepository;
use AlohaSocial\Core\Domain\Timeline\PdoAccountListRepository;
use AlohaSocial\Core\Domain\Timeline\PdoFollowedHashtagRepository;
use AlohaSocial\Core\Domain\Timeline\PdoFeedMarkerRepository;
use AlohaSocial\Core\Domain\Timeline\PdoFeedPreferenceRepository;
use AlohaSocial\Core\Domain\Timeline\PdoHomeTimelineRepository;
use AlohaSocial\Core\Domain\Collection\MediaCollectionRepository;
use AlohaSocial\Core\Domain\Collection\PdoMediaCollectionRepository;
use AlohaSocial\Core\Domain\Emoji\EmojiCatalog;
use AlohaSocial\Core\Domain\Emoji\PdoEmojiCatalog;
use AlohaSocial\Core\Domain\Gif\GifCatalog;
use AlohaSocial\Core\Domain\Gif\PdoGifCatalog;
use AlohaSocial\Core\Domain\Federation\PdoRemoteEmojiRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkCardRepository;
use AlohaSocial\Core\Domain\LinkCard\PdoLinkCardRepository;
use AlohaSocial\Core\Domain\Discovery\DiscoverableAccountSource;
use AlohaSocial\Core\Domain\Discovery\DismissedSuggestionRepository;
use AlohaSocial\Core\Domain\Discovery\InMemoryDismissedSuggestionRepository;
use AlohaSocial\Core\Domain\Discovery\PdoDismissedSuggestionRepository;
use AlohaSocial\Core\Domain\Post\PdoPostPinRepository;
use AlohaSocial\Core\Domain\Post\PostPinRepository;
use AlohaSocial\Core\Domain\Translation\TranslationProvider;
use AlohaSocial\Core\Domain\Tagging\InMemoryPhotoTagRepository;
use AlohaSocial\Core\Domain\Tagging\PhotoTagRepository;
use AlohaSocial\Core\Domain\Tagging\PdoPhotoTagRepository;
use AlohaSocial\Core\Domain\Team\InMemoryTeamRepository;
use AlohaSocial\Core\Domain\Team\PdoTeamRepository;
use AlohaSocial\Core\Domain\Team\TeamRepository;
use AlohaSocial\Core\Service\Collection\MediaCollectionService;
use AlohaSocial\Core\Service\PinService;
use AlohaSocial\Core\Http\Kernel;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Http\RouteManifest;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobWorker;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Clock\SystemClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Platform\Events\EventBroker;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Image\GdImageProcessor;
use AlohaSocial\Core\Platform\Media\MediaProbe;
use AlohaSocial\Core\Platform\Media\MediaProcessor;
use AlohaSocial\Core\Platform\Media\MediaTranscoder;
use AlohaSocial\Core\Platform\Network\DnsHostResolver;
use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Core\Platform\Image\ImageProcessor;
use AlohaSocial\Core\Platform\Storage\BlobStore;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Protocol\Atproto\DpopResourceProofProvider;
use AlohaSocial\Core\Protocol\Atproto\XrpcAtprotoPublisher;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineReader;
use AlohaSocial\Core\Protocol\Atproto\AtprotoSearchReader;
use AlohaSocial\Core\Service\Account\AccountDataService;
use AlohaSocial\Core\Service\Atproto\AtprotoInteractionService;
use AlohaSocial\Core\Service\Atproto\AtprotoProfileService;
use AlohaSocial\Core\Service\Atproto\AtprotoPublishService;
use AlohaSocial\Core\Service\Atproto\AtprotoFeedService;
use AlohaSocial\Core\Service\Atproto\AtprotoLabelerService;
use AlohaSocial\Core\Service\Atproto\AtprotoFollowService;
use AlohaSocial\Core\Service\Atproto\AtprotoSyncService;
use AlohaSocial\Core\Service\Atproto\AtprotoTimelineService;
use AlohaSocial\Core\Service\Atproto\AtprotoSearchService;
use AlohaSocial\Core\Service\Atproto\PdsMigrationService;
use AlohaSocial\Core\Service\Federation\ActorProfileUpdateService;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\Federation\InboxService;
use AlohaSocial\Core\Service\Search\SearchService;
use AlohaSocial\Core\Service\Federation\RemoteBackfillScheduler;
use AlohaSocial\Core\Service\Federation\RemoteOutboxBackfill;
use AlohaSocial\Core\Service\Federation\RemoteEngagementTotalsRefresher;
use AlohaSocial\Core\Service\Federation\RemoteThreadService;
use AlohaSocial\Core\Service\Federation\PeerCapabilityRefresher;
use AlohaSocial\Core\Service\BlockService;
use AlohaSocial\Core\Service\BoostService;
use AlohaSocial\Core\Service\Capabilities\CapabilityManifest;
use AlohaSocial\Core\Service\Cleanup\CleanupService;
use AlohaSocial\Core\Service\DiscoveryService;
use AlohaSocial\Core\Service\FollowerService;
use AlohaSocial\Core\Service\AccountMoveService;
use AlohaSocial\Core\Service\FollowRequestService;
use AlohaSocial\Core\Service\FollowingService;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Service\NotificationService;
use AlohaSocial\Core\Service\ReactionService;
use AlohaSocial\Core\Service\GifService;
use AlohaSocial\Core\Service\Recommendation\RecommendationService;
use AlohaSocial\Core\Service\Story\StoryService;
use AlohaSocial\Core\Service\Mastodon\MastodonService;
use AlohaSocial\Core\Service\MediaService;
use AlohaSocial\Core\Platform\Moderation\AdminAuthorization;
use AlohaSocial\Core\Service\Moderation\HeldPostService;
use AlohaSocial\Core\Service\Moderation\ModerationService;
use AlohaSocial\Core\Service\PhotoTagService;
use AlohaSocial\Core\Service\PostService;
use AlohaSocial\Core\Service\TimelineService;
use AlohaSocial\Core\Service\Team\TeamService;
use AlohaSocial\Core\Security\SecretBox;
use AlohaSocial\Core\Support\RandomIdGenerator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * A complete core wired to a set of ports.
 *
 * `inMemory()` is the reference assembly for the demo, tools and tests.
 * `forHost()` is the production composition root: it takes the host's real
 * ports and uses the SQL repositories, so a host does not have to copy the
 * service wiring. Both share one assembly path, which keeps them from drifting.
 *
 * This is still a library: the host owns authentication, its HTTP controller,
 * rate limiting, migrations, the durable queue and the key at rest. The core
 * owns the route contract and everything behind the handlers.
 */
final readonly class Application
{
	public function __construct(
		public RouteManifest $routes,
		public Kernel $kernel,
		public PostService $posts,
		public TimelineService $timelines,
		public FollowerService $followers,
		public ?InboxService $inbox,
		public JobWorker $worker,
		public JobQueue $queue,
		public FollowingService $following,
		public BlockService $blocks,
		public ?RemoteOutboxBackfill $backfill,
		public ?MediaService $media,
		public ?RemoteThreadService $threads,
		public ?AtprotoPublishService $atproto = null,
		public ?MastodonService $mastodon = null,
		public ?CleanupService $cleanup = null,
		public ?AtprotoInteractionService $atprotoInteractions = null,
		public ?AtprotoProfileService $atprotoProfiles = null,
		public ?AtprotoTimelineReader $atprotoTimeline = null,
		public ?AtprotoTimelineService $atprotoTimelines = null,
		public ?ModerationService $moderation = null,
		public ?HeldPostService $heldPosts = null,
		public ?NotificationService $notifications = null,
		public ?SearchService $search = null,
		public ?FollowRequestService $followRequests = null,
		public ?ActorProfileUpdateService $profileUpdates = null,
		public ?AccountMoveService $accountMoves = null,
		public ?AtprotoSyncService $atprotoSync = null,
		public ?RecommendationService $recommendations = null,
		public ?StoryService $stories = null,
		public ?PinService $pins = null,
		public ?MediaCollectionService $collections = null,
		public ?NativePdsService $pds = null,
		public ?PdsMigrationService $pdsMigrations = null,
		public ?AccountDataService $accountData = null,
		public ?AtprotoFollowService $atprotoFollows = null,
		public ?ReactionService $reactions = null,
		public ?BoostService $boosts = null,
		public ?EventBroker $eventBroker = null,
		public ?AtprotoFeedService $atprotoFeeds = null,
		public ?AtprotoLabelerService $atprotoLabelers = null,
		public ?DiscoveryService $discovery = null,
		public ?PeerCapabilityRefresher $peerCapabilityRefresher = null,
		public ?RemoteEngagementTotalsRefresher $remoteEngagementTotalsRefresher = null,
		public ?RemoteBackfillScheduler $backfillScheduler = null,
		public CapabilityManifest $capabilities = new CapabilityManifest([]),
		public ?GifService $gifs = null,
		public ?TeamService $teams = null,
		public ?PhotoTagService $photoTags = null,
		public ?AtprotoSearchReader $atprotoSearchReader = null,
		public ?AtprotoSearchService $atprotoSearch = null,
	) {
	}

	public static function inMemory(
		?Clock $clock = null,
		?Config $config = null,
		?HttpClient $httpClient = null,
		?RsaKeyPair $signingKey = null,
		?InboxResolver $inboxResolver = null,
		?ActorResolver $actorResolver = null,
		?MentionResolver $mentionResolver = null,
		?ActivityLog $activityLog = null,
		?LocalActorDirectory $localActors = null,
		?FollowingRepository $followingRepository = null,
		?LoggerInterface $logger = null,
		bool $debug = false,
		?RemotePostRepository $remotePostRepository = null,
		?BlockedActorPolicy $blockedActors = null,
		?BlockRepository $blockRepository = null,
		?FollowPolicy $followPolicy = null,
		?DirectMessagePolicy $directMessagePolicy = null,
		?QuotePolicy $quotePolicy = null,
		?NotificationTypePolicy $notificationTypePolicy = null,
		?AttachmentRepository $attachmentRepository = null,
		?FavouriteRepository $favouriteRepository = null,
		?ReactionRepository $reactionRepository = null,
		?PollVoteRepository $pollVoteRepository = null,
		?BlobStore $blobStore = null,
		?ImageProcessor $imageProcessor = null,
		?HostResolver $hostResolver = null,
		?RemoteThreadRepository $remoteThreadRepository = null,
		?AtprotoAccountResolver $atprotoAccounts = null,
		?AtprotoPublisher $atprotoPublisher = null,
		?AtprotoPublicationRepository $atprotoPublications = null,
		?NotificationRepository $notificationRepository = null,
		?NotificationPolicyRepository $notificationPolicies = null,
		?NotificationSenderRepository $notificationSenders = null,
		?ConversationMuteRepository $conversationMutes = null,
		?NotificationRelationshipReader $notificationRelationships = null,
		?NotificationSenderAge $notificationSenderAge = null,
		?NotificationEventSink $notificationEventSink = null,
		?NotificationThreadResolver $notificationThreadResolver = null,
		?NotificationPolicy $notificationDefaultPolicy = null,
		?BoostRepository $boostRepository = null,
		?BookmarkRepository $bookmarkRepository = null,
		?MuteRepository $muteRepository = null,
		?HiddenDomainRepository $hiddenDomainRepository = null,
		?AccountListRepository $accountListRepository = null,
		?FollowedHashtagRepository $followedHashtagRepository = null,
		?PostRevisionRepository $postRevisions = null,
		?PendingRemoteUpdateStore $pendingRemoteUpdates = null,
		?RemoteObjectTombstoneStore $remoteObjectTombstones = null,
		?DpopResourceProofProvider $atprotoDpop = null,
		?ScheduledPostRepository $scheduledPostRepository = null,
		?FilterRuleRepository $filterRuleRepository = null,
		?RemotePollRepository $remotePollRepository = null,
		?RemotePollVoteRepository $remotePollVoteRepository = null,
		?QuoteGrantRepository $quoteGrantRepository = null,
		?ReplyGrantRepository $replyGrantRepository = null,
		?MediaProbe $mediaProbe = null,
		?MediaTranscoder $mediaTranscoder = null,
		?MediaProcessor $mediaProcessor = null,
		?MediaRenditionRepository $mediaRenditions = null,
		?ReportRepository $reportRepository = null,
		?ModerationActionRepository $moderationActions = null,
		?HeldPostRepository $heldPostRepository = null,
		?AdminAuthorization $adminAuthorization = null,
		?PostHoldPolicy $postHoldPolicy = null,
		?SearchIndex $searchIndex = null,
		?TrendRepository $trends = null,
		?RemoteActorSearch $remoteActorSearch = null,
		?SearchService $search = null,
		?LocalActorProfileProvider $localProfiles = null,
		?LocalActorProfileWriter $profileWriter = null,
		?FollowRequestService $followRequests = null,
		?ActorProfileUpdateService $profileUpdates = null,
		?AccountMoveRepository $accountMoveRepository = null,
		?RemoteActorFetcher $remoteActors = null,
		?ActorInboxResolver $actorInboxResolver = null,
		?RemotePostImporter $remotePostImporter = null,
		?AtprotoEventSource $atprotoEventSource = null,
		?AtprotoInboundRepository $atprotoInbound = null,
		?AtprotoModerationPolicy $atprotoModeration = null,
		?AtprotoBlobUrlBuilder $atprotoBlobs = null,
		?AtprotoFeedSubscriptionRepository $atprotoFeedSubscriptions = null,
		?AtprotoLabelerRepository $atprotoLabelers = null,
		?AtprotoPendingEventRepository $atprotoPendingEvents = null,
		?AtprotoDestructiveVerifier $atprotoVerifier = null,
		?RecommendationRepository $recommendationRepository = null,
		?RecommendationCandidateSource $recommendationCandidates = null,
		?RecommendationSnapshotCache $recommendationSnapshots = null,
		?RecommendationService $recommendationService = null,
		?StoryRepository $storyRepository = null,
		?StoryService $storyService = null,
		?PostPinRepository $pinRepository = null,
		?MediaCollectionRepository $mediaCollectionRepository = null,
		?PinService $pinService = null,
		?MediaCollectionService $mediaCollectionService = null,
		?PdsRepository $pdsRepository = null,
		?SecretBox $pdsSecrets = null,
		?PdsDirectory $pdsDirectory = null,
		?PdsMigrationRepository $pdsMigrationRepository = null,
		?PdsPlcReader $pdsPlcReader = null,
		?InboundBlockRepository $inboundBlocks = null,
		?AtprotoFollowRepository $atprotoFollowRepository = null,
		?AtprotoInteractionRepository $atprotoInteractionRepository = null,
		?EventBroker $eventBroker = null,
		?ConversationMarkerRepository $conversationMarkers = null,
		?FeedMarkerRepository $feedMarkers = null,
		?FeedPreferenceRepository $feedPreferences = null,
		?UserPreferenceRepository $userPreferences = null,
		?TranslationProvider $translationProvider = null,
		?PostDeliveryRepository $postDeliveries = null,
		?InteractionDeliveryRepository $interactionDeliveries = null,
		?LinkCardRepository $linkCardRepository = null,
		?EmojiCatalog $emojiCatalog = null,
		?GifCatalog $gifCatalog = null,
		?RemoteEmojiRepository $remoteEmojiRepository = null,
		?DiscoverableAccountSource $discoverableAccounts = null,
		?DismissedSuggestionRepository $dismissedSuggestions = null,
		?PeerCapabilityStore $peerCapabilities = null,
		?RemoteEngagementTotalsStore $engagementTotals = null,
		?RemoteBackfillCheckpointStore $remoteBackfillCheckpoints = null,
		?FeaturedTagRepository $featuredTagRepository = null,
		?AccountNoteRepository $accountNoteRepository = null,
		?AccountEndorsementRepository $accountEndorsementRepository = null,
		?TeamRepository $teamRepository = null,
		?PhotoTagRepository $photoTagRepository = null,
	): self {
		$clock ??= new SystemClock();
		$config ??= new ArrayConfig([
			InstanceInfo::CONFIG_APP => [
				'instance.url' => 'https://localhost:8080',
				'instance.name' => 'Aloha Social',
			],
		]);
		$blobStore ??= new InMemoryBlobStore();
		$pds = PdsConfig::enabled($config)
			? Assembly\PdsAssembly::assemblePds($config, $clock, $pdsRepository ?? new InMemoryPdsRepository(), $pdsSecrets, $blobStore, $pdsDirectory)
			: null;
		$pdsMigrations = Assembly\PdsAssembly::assemblePdsMigrations(
			$config,
			$clock,
			$pds,
			$pdsMigrationRepository ?? new InMemoryPdsMigrationRepository(),
			$pdsPlcReader ?? ($pdsDirectory instanceof PdsPlcReader ? $pdsDirectory : null),
			$httpClient,
			$blobStore,
			$hostResolver,
		);
		$logger ??= new NullLogger();
		$activityLog ??= new InMemoryActivityLog();
		$accountMoveRepository ??= new InMemoryAccountMoveRepository();
		$ids = new RandomIdGenerator();

		$posts = new InMemoryPostRepository();
		$followers = new InMemoryFollowerRepository();
		$followingRepository ??= new InMemoryFollowingRepository();
		$remotePostRepository ??= new InMemoryRemotePostRepository();
		$remoteThreadRepository ??= new InMemoryRemoteThreadRepository();
		$atprotoPublications ??= new InMemoryAtprotoPublicationRepository();
		$atprotoInteractionRepository ??= new InMemoryAtprotoInteractionRepository();
		$atprotoPublisher ??= $httpClient === null ? null : new XrpcAtprotoPublisher($httpClient, $atprotoDpop, new FederationTargetGuard($hostResolver));
		$blockRepository ??= new InMemoryBlockRepository();
		$attachmentRepository ??= new InMemoryAttachmentRepository($posts, $remotePostRepository);
		$posts->setAttachmentRepository($attachmentRepository);
		$favouriteRepository ??= new InMemoryFavouriteRepository();
		$reactionRepository ??= new InMemoryReactionRepository();
		$pollVoteRepository ??= new InMemoryPollVoteRepository(
			$posts instanceof PollVoteCounter ? $posts : null,
		);
		$notificationRepository ??= new InMemoryNotificationRepository();
		$boostRepository ??= new InMemoryBoostRepository();
		$bookmarkRepository ??= new InMemoryBookmarkRepository();
		$muteRepository ??= new InMemoryMuteRepository();
		$hiddenDomainRepository ??= new InMemoryHiddenDomainRepository();
		$accountListRepository ??= new InMemoryAccountListRepository();
		$followedHashtagRepository ??= new InMemoryFollowedHashtagRepository();
		$featuredTagRepository ??= new InMemoryFeaturedTagRepository();
		$accountNoteRepository ??= new InMemoryAccountNoteRepository();
		$accountEndorsementRepository ??= new InMemoryAccountEndorsementRepository();
		$postRevisions ??= new InMemoryPostRevisionRepository();
		$pendingRemoteUpdates ??= new InMemoryPendingRemoteUpdateStore();
		$remoteObjectTombstones ??= new InMemoryRemoteObjectTombstoneStore();
		$remoteBackfillCheckpoints ??= new InMemoryRemoteBackfillCheckpointStore();
		$teamRepository ??= new InMemoryTeamRepository();
		$photoTagRepository ??= new InMemoryPhotoTagRepository();
		$postDeliveries ??= new InMemoryPostDeliveryRepository();
		$interactionDeliveries ??= new InMemoryInteractionDeliveryRepository();
		// No default discoverable source here: a null flows into assemble(),
		// which substitutes the empty source for serving but reports the
		// discovery capability as not configured — the directory would be
		// empty, and the manifest must not claim otherwise.
		$dismissedSuggestions ??= new InMemoryDismissedSuggestionRepository();
		$peerCapabilities ??= new InMemoryPeerCapabilityStore();
		$engagementTotals ??= new InMemoryRemoteEngagementTotalsStore();
		$scheduledPostRepository ??= new InMemoryScheduledPostRepository();
		$filterRuleRepository ??= new InMemoryFilterRuleRepository();
		$remotePollRepository ??= new InMemoryRemotePollRepository();
		$remotePollVoteRepository ??= new InMemoryRemotePollVoteRepository();
		$quoteGrantRepository ??= new InMemoryQuoteGrantRepository();
		$replyGrantRepository ??= new InMemoryReplyGrantRepository();
		$imageProcessor ??= new GdImageProcessor(MediaService::configuredMaxDimension($config), MediaService::configuredMaxPixels($config));
		$homeTimeline = new InMemoryHomeTimelineRepository(
			$posts,
			$remotePostRepository,
			$followingRepository,
			$blockRepository,
			$muteRepository,
			$clock,
			$boostRepository,
			$accountListRepository,
		);

		if ($inboxResolver === null) {
			$inboxResolver = ($httpClient !== null && $signingKey !== null)
				? new FollowerInboxResolver($followers)
				: new EmptyInboxResolver();
		}

		$queue = new InMemoryJobQueue($clock, $ids);

		return Assembly\ApplicationAssembler::assemble(new Assembly\ApplicationPorts(
			repositoryPorts: new Assembly\RepositoryPorts(
				posts: $posts,
				followers: $followers,
				followingRepository: $followingRepository,
				remotePosts: $remotePostRepository,
				threadRepository: $remoteThreadRepository,
				homeTimeline: $homeTimeline,
				blockRepository: $blockRepository,
				attachmentRepository: $attachmentRepository,
				favouriteRepository: $favouriteRepository,
				reactionRepository: $reactionRepository,
				pollVoteRepository: $pollVoteRepository,
				notificationRepository: $notificationRepository,
				notificationPolicies: $notificationPolicies,
				notificationSenders: $notificationSenders,
				conversationMutes: $conversationMutes,
				conversationMarkers: $conversationMarkers ?? new InMemoryConversationMarkerRepository(),
				feedMarkers: $feedMarkers ?? new InMemoryFeedMarkerRepository(),
				feedPreferences: $feedPreferences ?? new InMemoryFeedPreferenceRepository(),
				userPreferences: $userPreferences ?? new InMemoryUserPreferenceRepository(),
				boostRepository: $boostRepository,
				bookmarkRepository: $bookmarkRepository,
				muteRepository: $muteRepository,
				hiddenDomainRepository: $hiddenDomainRepository,
				accountListRepository: $accountListRepository,
				followedHashtagRepository: $followedHashtagRepository,
				featuredTagRepository: $featuredTagRepository,
				accountNoteRepository: $accountNoteRepository,
				accountEndorsementRepository: $accountEndorsementRepository,
				postRevisions: $postRevisions,
				pendingRemoteUpdates: $pendingRemoteUpdates,
				remoteObjectTombstones: $remoteObjectTombstones,
				scheduledPostRepository: $scheduledPostRepository,
				filterRuleRepository: $filterRuleRepository,
				remotePollRepository: $remotePollRepository,
				remotePollVoteRepository: $remotePollVoteRepository,
				quoteGrantRepository: $quoteGrantRepository,
				replyGrantRepository: $replyGrantRepository,
				mediaRenditions: $mediaRenditions,
				reportRepository: $reportRepository,
				moderationActions: $moderationActions,
				heldPostRepository: $heldPostRepository,
				searchIndex: $searchIndex,
				trends: $trends,
				accountMoveRepository: $accountMoveRepository,
				atprotoEventSource: $atprotoEventSource,
				atprotoInbound: $atprotoInbound,
				atprotoFeedSubscriptions: $atprotoFeedSubscriptions ?? new InMemoryAtprotoFeedSubscriptionRepository(),
				atprotoLabelers: $atprotoLabelers ?? new InMemoryAtprotoLabelerRepository(),
				atprotoPendingEvents: $atprotoPendingEvents ?? new InMemoryAtprotoPendingEventRepository(),
				recommendationRepository: $recommendationRepository,
				recommendationCandidates: $recommendationCandidates,
				storyRepository: $storyRepository,
				pinRepository: $pinRepository,
				mediaCollectionRepository: $mediaCollectionRepository,
				blobStore: $blobStore,
				atprotoPublications: $atprotoPublications,
				atprotoInteractionRepository: $atprotoInteractionRepository,
				atprotoFollowRepository: $atprotoFollowRepository ?? new InMemoryAtprotoFollowRepository(),
				inboundBlocks: $inboundBlocks,
				postDeliveries: $postDeliveries,
				interactionDeliveries: $interactionDeliveries,
				linkCardRepository: $linkCardRepository,
				emojiCatalog: $emojiCatalog,
				gifCatalog: $gifCatalog,
				remoteEmojiRepository: $remoteEmojiRepository,
				remoteBackfillCheckpoints: $remoteBackfillCheckpoints,
				discoverableAccounts: $discoverableAccounts,
				dismissedSuggestions: $dismissedSuggestions,
				teamRepository: $teamRepository,
				photoTagRepository: $photoTagRepository,
				peerCapabilities: $peerCapabilities,
				engagementTotals: $engagementTotals,
			),
			runtimePorts: new Assembly\RuntimePorts(
				clock: $clock,
				config: $config,
				blockedActors: $blockedActors,
				followPolicy: $followPolicy,
				directMessagePolicy: $directMessagePolicy,
				quotePolicy: $quotePolicy,
				notificationTypePolicy: $notificationTypePolicy,
				notificationRelationships: $notificationRelationships,
				notificationSenderAge: $notificationSenderAge,
				notificationEventSink: $notificationEventSink,
				notificationThreadResolver: $notificationThreadResolver,
				notificationDefaultPolicy: $notificationDefaultPolicy,
				mediaProbe: $mediaProbe,
				mediaTranscoder: $mediaTranscoder,
				mediaProcessor: $mediaProcessor,
				adminAuthorization: $adminAuthorization,
				postHoldPolicy: $postHoldPolicy,
				remoteActorSearch: $remoteActorSearch,
				localProfiles: $localProfiles,
				profileWriter: $profileWriter,
				remoteActors: $remoteActors,
				actorInboxResolver: $actorInboxResolver,
				remotePostImporter: $remotePostImporter,
				recommendationSnapshots: $recommendationSnapshots,
				imageProcessor: $imageProcessor,
				hostResolver: $hostResolver,
				eventBroker: $eventBroker,
				inboxResolver: $inboxResolver,
				httpClient: $httpClient,
				signingKey: $signingKey,
				actorResolver: $actorResolver,
				mentionResolver: $mentionResolver,
				activityLog: $activityLog,
				localActors: $localActors,
				queue: $queue,
				ids: $ids,
				logger: $logger,
				debug: $debug,
				translationProvider: $translationProvider,
			),
			atprotoPorts: new Assembly\AtprotoPorts(
				atprotoModeration: $atprotoModeration,
				atprotoBlobs: $atprotoBlobs,
				atprotoVerifier: $atprotoVerifier,
				atprotoAccounts: $atprotoAccounts,
				atprotoPublisher: $atprotoPublisher,
				atprotoDpop: $atprotoDpop,
			),
			servicePorts: new Assembly\ServicePorts(
				search: $search,
				followRequests: $followRequests,
				profileUpdates: $profileUpdates,
				recommendationService: $recommendationService,
				storyService: $storyService,
				pinService: $pinService,
				mediaCollectionService: $mediaCollectionService,
				pds: $pds,
				pdsMigrations: $pdsMigrations,
			),
		));
	}

	/**
	 * The production assembly for a host.
	 *
	 * The host supplies its ports and a durable queue and activity log; the
	 * repositories are the SQL adapters. A host that cannot provide the actor
	 * resolver still gets the local API and outbound delivery, while the inbox
	 * honestly answers 503.
	 *
	 * The queue and activity log are required rather than defaulted: an
	 * in-memory retry queue or replay guard loses work when the process
	 * restarts, and a production host should have to choose them explicitly.
	 */
	public static function forHost(
		Config $config,
		Connection $database,
		HttpClient $httpClient,
		RsaKeyPair $signingKey,
		LocalActorDirectory $localActors,
		JobQueue $queue,
		ActivityLog $activityLog,
		?ActorResolver $actorResolver = null,
		?MentionResolver $mentionResolver = null,
		?InboxResolver $inboxResolver = null,
		?Clock $clock = null,
		?LoggerInterface $logger = null,
		bool $debug = false,
		?BlockedActorPolicy $blockedActors = null,
		?BlockRepository $blockRepository = null,
		?FollowPolicy $followPolicy = null,
		?DirectMessagePolicy $directMessagePolicy = null,
		?QuotePolicy $quotePolicy = null,
		?NotificationTypePolicy $notificationTypePolicy = null,
		?AttachmentRepository $attachmentRepository = null,
		?FavouriteRepository $favouriteRepository = null,
		?ReactionRepository $reactionRepository = null,
		?PollVoteRepository $pollVoteRepository = null,
		?BlobStore $blobStore = null,
		?ImageProcessor $imageProcessor = null,
		?HostResolver $hostResolver = null,
		?AtprotoAccountResolver $atprotoAccounts = null,
		?AtprotoPublisher $atprotoPublisher = null,
		?AtprotoPublicationRepository $atprotoPublications = null,
		?NotificationRepository $notificationRepository = null,
		?NotificationPolicyRepository $notificationPolicies = null,
		?NotificationSenderRepository $notificationSenders = null,
		?ConversationMuteRepository $conversationMutes = null,
		?NotificationRelationshipReader $notificationRelationships = null,
		?NotificationSenderAge $notificationSenderAge = null,
		?NotificationEventSink $notificationEventSink = null,
		?NotificationThreadResolver $notificationThreadResolver = null,
		?NotificationPolicy $notificationDefaultPolicy = null,
		?BoostRepository $boostRepository = null,
		?BookmarkRepository $bookmarkRepository = null,
		?MuteRepository $muteRepository = null,
		?HiddenDomainRepository $hiddenDomainRepository = null,
		?AccountListRepository $accountListRepository = null,
		?FollowedHashtagRepository $followedHashtagRepository = null,
		?TransactionRunner $transactions = null,
		?PostRevisionRepository $postRevisions = null,
		?PendingRemoteUpdateStore $pendingRemoteUpdates = null,
		?RemoteObjectTombstoneStore $remoteObjectTombstones = null,
		?DpopResourceProofProvider $atprotoDpop = null,
		?ReportRepository $reportRepository = null,
		?ModerationActionRepository $moderationActions = null,
		?HeldPostRepository $heldPostRepository = null,
		?AdminAuthorization $adminAuthorization = null,
		?PostHoldPolicy $postHoldPolicy = null,
		?SearchIndex $searchIndex = null,
		?TrendRepository $trends = null,
		?RemoteActorSearch $remoteActorSearch = null,
		?SearchService $search = null,
		?LocalActorProfileProvider $localProfiles = null,
		?LocalActorProfileWriter $profileWriter = null,
		?FollowRequestService $followRequests = null,
		?ActorProfileUpdateService $profileUpdates = null,
		?AccountMoveRepository $accountMoveRepository = null,
		?RemoteActorFetcher $remoteActors = null,
		?ActorInboxResolver $actorInboxResolver = null,
		?RemotePostImporter $remotePostImporter = null,
		?AtprotoEventSource $atprotoEventSource = null,
		?AtprotoInboundRepository $atprotoInbound = null,
		?AtprotoModerationPolicy $atprotoModeration = null,
		?AtprotoBlobUrlBuilder $atprotoBlobs = null,
		?AtprotoFeedSubscriptionRepository $atprotoFeedSubscriptions = null,
		?AtprotoLabelerRepository $atprotoLabelers = null,
		?AtprotoPendingEventRepository $atprotoPendingEvents = null,
		?AtprotoDestructiveVerifier $atprotoVerifier = null,
		?PdsRepository $pdsRepository = null,
		?SecretBox $pdsSecrets = null,
		?PdsDirectory $pdsDirectory = null,
		?PdsMigrationRepository $pdsMigrationRepository = null,
		?PdsPlcReader $pdsPlcReader = null,
		?InboundBlockRepository $inboundBlocks = null,
		?AtprotoFollowRepository $atprotoFollowRepository = null,
		?AtprotoInteractionRepository $atprotoInteractionRepository = null,
		?AtprotoInteractionTargetPolicy $atprotoRemoteTargetPolicy = null,
		?EventBroker $eventBroker = null,
		?ConversationMarkerRepository $conversationMarkers = null,
		?FeedMarkerRepository $feedMarkers = null,
		?FeedPreferenceRepository $feedPreferences = null,
		?UserPreferenceRepository $userPreferences = null,
		?TranslationProvider $translationProvider = null,
		?PostDeliveryRepository $postDeliveries = null,
		?InteractionDeliveryRepository $interactionDeliveries = null,
		?LinkCardRepository $linkCardRepository = null,
		?EmojiCatalog $emojiCatalog = null,
		?GifCatalog $gifCatalog = null,
		?RemoteEmojiRepository $remoteEmojiRepository = null,
		?DiscoverableAccountSource $discoverableAccounts = null,
		?DismissedSuggestionRepository $dismissedSuggestions = null,
		?PeerCapabilityStore $peerCapabilities = null,
		?RemoteEngagementTotalsStore $engagementTotals = null,
		?RemoteBackfillCheckpointStore $remoteBackfillCheckpoints = null,
		?FeaturedTagRepository $featuredTagRepository = null,
		?AccountNoteRepository $accountNoteRepository = null,
		?AccountEndorsementRepository $accountEndorsementRepository = null,
		?TeamRepository $teamRepository = null,
		?PhotoTagRepository $photoTagRepository = null,
		?MediaProcessor $mediaProcessor = null,
		?MediaRenditionRepository $mediaRenditions = null,
		?StoryRepository $storyRepository = null,
		?ScheduledPostRepository $scheduledPostRepository = null,
		?FilterRuleRepository $filterRuleRepository = null,
		?RemotePollRepository $remotePollRepository = null,
		?RemotePollVoteRepository $remotePollVoteRepository = null,
		?QuoteGrantRepository $quoteGrantRepository = null,
		?ReplyGrantRepository $replyGrantRepository = null,
		?MediaProbe $mediaProbe = null,
		?MediaTranscoder $mediaTranscoder = null,
		?RecommendationRepository $recommendationRepository = null,
		?RecommendationCandidateSource $recommendationCandidates = null,
		?RecommendationSnapshotCache $recommendationSnapshots = null,
		?RecommendationService $recommendationService = null,
		?StoryService $storyService = null,
		?PostPinRepository $pinRepository = null,
		?MediaCollectionRepository $mediaCollectionRepository = null,
		?PinService $pinService = null,
		?MediaCollectionService $mediaCollectionService = null,
		?AccountDataRepository $accountDataRepository = null,
	): self {
		$clock ??= new SystemClock();
		$pds = PdsConfig::enabled($config)
			? Assembly\PdsAssembly::assemblePds($config, $clock, $pdsRepository ?? new PdoPdsRepository($database), $pdsSecrets, $blobStore, $pdsDirectory)
			: null;
		$pdsMigrations = Assembly\PdsAssembly::assemblePdsMigrations(
			$config,
			$clock,
			$pds,
			$pdsMigrationRepository ?? new PdoPdsMigrationRepository($database),
			$pdsPlcReader ?? ($pdsDirectory instanceof PdsPlcReader ? $pdsDirectory : null),
			$httpClient,
			$blobStore,
			$hostResolver,
		);
		$logger ??= new NullLogger();
		$ids = new RandomIdGenerator();
		// A production host must not let a peer point delivery or actor
		// discovery at a private address. In-memory callers keep the option to
		// supply a deterministic resolver without forcing DNS on fixtures.
		$hostResolver ??= new DnsHostResolver();

		$followers = new PdoFollowerRepository($database);
		$inboxResolver ??= new FollowerInboxResolver($followers);
		$remotePosts = new PdoRemotePostRepository($database);
		$blockRepository ??= new PdoBlockRepository($database);
		$inboundBlocks ??= new PdoInboundBlockRepository($database);
		$muteRepository ??= new PdoMuteRepository($database);
		$hiddenDomainRepository ??= new PdoHiddenDomainRepository($database);
		$accountListRepository ??= new PdoAccountListRepository($database);
		$followedHashtagRepository ??= new PdoFollowedHashtagRepository($database);
		$featuredTagRepository ??= new PdoFeaturedTagRepository($database);
		$accountNoteRepository ??= new PdoAccountNoteRepository($database);
		$accountEndorsementRepository ??= new PdoAccountEndorsementRepository($database);
		$postRevisions ??= new PdoPostRevisionRepository($database);
		$pendingRemoteUpdates ??= new PdoPendingRemoteUpdateStore($database);
		$remoteObjectTombstones ??= new PdoRemoteObjectTombstoneStore($database);
		$remoteBackfillCheckpoints ??= new PdoRemoteBackfillCheckpointStore($database);
		$postDeliveries ??= new PdoPostDeliveryRepository($database);
		$interactionDeliveries ??= new PdoInteractionDeliveryRepository($database);
		$dismissedSuggestions ??= new PdoDismissedSuggestionRepository($database);
		$teamRepository ??= new PdoTeamRepository($database);
		$photoTagRepository ??= new PdoPhotoTagRepository($database);
		$peerCapabilities ??= new PdoPeerCapabilityStore($database);
		$engagementTotals ??= new PdoRemoteEngagementTotalsStore($database);

		return Assembly\ApplicationAssembler::assemble(new Assembly\ApplicationPorts(
			repositoryPorts: new Assembly\RepositoryPorts(
				posts: new PdoPostRepository($database),
				followers: $followers,
				followingRepository: new PdoFollowingRepository($database),
				remotePosts: $remotePosts,
				threadRepository: new PdoRemoteThreadRepository($database),
				homeTimeline: new PdoHomeTimelineRepository($database, $clock),
				blockRepository: $blockRepository,
				attachmentRepository: $attachmentRepository ?? new PdoAttachmentRepository($database),
				favouriteRepository: $favouriteRepository ?? new PdoFavouriteRepository($database),
				reactionRepository: $reactionRepository ?? new PdoReactionRepository($database),
				pollVoteRepository: $pollVoteRepository ?? new PdoPollVoteRepository($database),
				notificationRepository: $notificationRepository ?? new PdoNotificationRepository($database),
				notificationPolicies: $notificationPolicies ?? new PdoNotificationPolicyRepository($database),
				notificationSenders: $notificationSenders ?? new PdoNotificationSenderRepository($database),
				conversationMutes: $conversationMutes ?? new PdoConversationMuteRepository($database),
				conversationMarkers: $conversationMarkers ?? new PdoConversationMarkerRepository($database),
				feedMarkers: $feedMarkers ?? new PdoFeedMarkerRepository($database),
				feedPreferences: $feedPreferences ?? new PdoFeedPreferenceRepository($database),
				userPreferences: $userPreferences ?? new PdoUserPreferenceRepository($database),
				boostRepository: $boostRepository ?? new PdoBoostRepository($database),
				bookmarkRepository: $bookmarkRepository ?? new PdoBookmarkRepository($database),
				muteRepository: $muteRepository,
				hiddenDomainRepository: $hiddenDomainRepository,
				accountListRepository: $accountListRepository,
				followedHashtagRepository: $followedHashtagRepository,
				featuredTagRepository: $featuredTagRepository,
				accountNoteRepository: $accountNoteRepository,
				accountEndorsementRepository: $accountEndorsementRepository,
				postRevisions: $postRevisions,
				pendingRemoteUpdates: $pendingRemoteUpdates,
				remoteObjectTombstones: $remoteObjectTombstones,
				reportRepository: $reportRepository ?? new PdoReportRepository($database),
				moderationActions: $moderationActions ?? new PdoModerationActionRepository($database),
				heldPostRepository: $heldPostRepository ?? new PdoHeldPostRepository($database),
				searchIndex: $searchIndex ?? new PdoSearchIndex($database),
				trends: $trends ?? new PdoTrendRepository($database),
				accountMoveRepository: $accountMoveRepository ?? new PdoAccountMoveRepository($database),
				atprotoEventSource: $atprotoEventSource,
				atprotoInbound: $atprotoInbound ?? new PdoAtprotoInboundRepository($database),
				atprotoFeedSubscriptions: $atprotoFeedSubscriptions ?? new PdoAtprotoFeedSubscriptionRepository($database),
				atprotoLabelers: $atprotoLabelers ?? new PdoAtprotoLabelerRepository($database),
				atprotoPendingEvents: $atprotoPendingEvents ?? new PdoAtprotoPendingEventRepository($database),
				recommendationRepository: $recommendationRepository ?? new PdoRecommendationRepository($database),
				recommendationCandidates: $recommendationCandidates ?? new PdoRecommendationCandidateSource($database),
				storyRepository: $storyRepository ?? new PdoStoryRepository($database),
				pinRepository: $pinRepository ?? new PdoPostPinRepository($database),
				mediaCollectionRepository: $mediaCollectionRepository ?? new PdoMediaCollectionRepository($database),
				linkCardRepository: $linkCardRepository ?? new PdoLinkCardRepository($database),
				emojiCatalog: $emojiCatalog ?? new PdoEmojiCatalog($database),
				gifCatalog: $gifCatalog ?? new PdoGifCatalog($database),
				remoteEmojiRepository: $remoteEmojiRepository ?? new PdoRemoteEmojiRepository($database),
				scheduledPostRepository: $scheduledPostRepository ?? new PdoScheduledPostRepository($database),
				filterRuleRepository: $filterRuleRepository ?? new PdoFilterRuleRepository($database),
				remotePollRepository: $remotePollRepository ?? new PdoRemotePollRepository($database),
				remotePollVoteRepository: $remotePollVoteRepository ?? new PdoRemotePollVoteRepository($database),
				quoteGrantRepository: $quoteGrantRepository ?? new PdoQuoteGrantRepository($database),
				replyGrantRepository: $replyGrantRepository ?? new PdoReplyGrantRepository($database),
				mediaRenditions: $mediaRenditions ?? new PdoMediaRenditionRepository($database),
				blobStore: $blobStore,
				atprotoPublications: $atprotoPublications ?? new PdoAtprotoPublicationRepository($database),
				atprotoInteractionRepository: $atprotoInteractionRepository ?? new PdoAtprotoInteractionRepository($database),
				atprotoFollowRepository: $atprotoFollowRepository ?? new PdoAtprotoFollowRepository($database),
				accountDataRepository: $accountDataRepository ?? new PdoAccountDataRepository($database),
				inboundBlocks: $inboundBlocks,
				postDeliveries: $postDeliveries,
				interactionDeliveries: $interactionDeliveries,
				remoteBackfillCheckpoints: $remoteBackfillCheckpoints,
				discoverableAccounts: $discoverableAccounts,
				dismissedSuggestions: $dismissedSuggestions,
				teamRepository: $teamRepository,
				photoTagRepository: $photoTagRepository,
				peerCapabilities: $peerCapabilities,
				engagementTotals: $engagementTotals,
			),
			runtimePorts: new Assembly\RuntimePorts(
				clock: $clock,
				config: $config,
				blockedActors: $blockedActors,
				followPolicy: $followPolicy,
				directMessagePolicy: $directMessagePolicy,
				quotePolicy: $quotePolicy,
				notificationTypePolicy: $notificationTypePolicy,
				notificationRelationships: $notificationRelationships,
				notificationSenderAge: $notificationSenderAge,
				notificationEventSink: $notificationEventSink,
				notificationThreadResolver: $notificationThreadResolver,
				notificationDefaultPolicy: $notificationDefaultPolicy,
				adminAuthorization: $adminAuthorization,
				postHoldPolicy: $postHoldPolicy,
				remoteActorSearch: $remoteActorSearch,
				localProfiles: $localProfiles,
				profileWriter: $profileWriter,
				remoteActors: $remoteActors,
				actorInboxResolver: $actorInboxResolver,
				remotePostImporter: $remotePostImporter,
				recommendationSnapshots: $recommendationSnapshots ?? new InMemoryRecommendationSnapshotCache(),
				mediaProbe: $mediaProbe,
				mediaTranscoder: $mediaTranscoder,
				mediaProcessor: $mediaProcessor,
				imageProcessor: $imageProcessor ?? new GdImageProcessor(MediaService::configuredMaxDimension($config), MediaService::configuredMaxPixels($config)),
				hostResolver: $hostResolver,
				eventBroker: $eventBroker,
				inboxResolver: $inboxResolver,
				httpClient: $httpClient,
				signingKey: $signingKey,
				actorResolver: $actorResolver,
				mentionResolver: $mentionResolver,
				activityLog: $activityLog,
				localActors: $localActors,
				queue: $queue,
				ids: $ids,
				logger: $logger,
				debug: $debug,
				transactions: $transactions ?? ($database instanceof TransactionRunner ? $database : null),
				translationProvider: $translationProvider,
			),
			atprotoPorts: new Assembly\AtprotoPorts(
				atprotoModeration: $atprotoModeration,
				atprotoBlobs: $atprotoBlobs,
				atprotoVerifier: $atprotoVerifier,
				atprotoAccounts: $atprotoAccounts,
				atprotoPublisher: $atprotoPublisher ?? new XrpcAtprotoPublisher($httpClient, $atprotoDpop, new FederationTargetGuard($hostResolver)),
				atprotoRemoteTargetPolicy: $atprotoRemoteTargetPolicy,
				atprotoDpop: $atprotoDpop,
			),
			servicePorts: new Assembly\ServicePorts(
				search: $search,
				followRequests: $followRequests,
				profileUpdates: $profileUpdates,
				recommendationService: $recommendationService,
				storyService: $storyService,
				pinService: $pinService,
				mediaCollectionService: $mediaCollectionService,
				pds: $pds,
				pdsMigrations: $pdsMigrations,
			),
		));
	}

	public function handle(Request $request): Response
	{
		return $this->kernel->handle($request);
	}
}
