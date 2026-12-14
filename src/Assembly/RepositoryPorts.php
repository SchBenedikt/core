<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Assembly;

use AlohaSocial\Core\Domain\Account\AccountDataRepository;
use AlohaSocial\Core\Domain\Account\AccountEndorsementRepository;
use AlohaSocial\Core\Domain\Account\AccountNoteRepository;
use AlohaSocial\Core\Domain\Account\FeaturedTagRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoEventSource;
use AlohaSocial\Core\Domain\Atproto\AtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoInteractionRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoFollowRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPendingEventRepository;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidateSource;
use AlohaSocial\Core\Domain\Recommendation\RecommendationRepository;
use AlohaSocial\Core\Domain\Story\StoryRepository;
use AlohaSocial\Core\Domain\Filter\FilterRuleRepository;
use AlohaSocial\Core\Domain\Federation\AccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\PeerCapabilityStore;
use AlohaSocial\Core\Domain\Federation\PendingRemoteUpdateStore;
use AlohaSocial\Core\Domain\Federation\InteractionDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\PostDeliveryRepository;
use AlohaSocial\Core\Domain\Federation\RemoteBackfillCheckpointStore;
use AlohaSocial\Core\Domain\Federation\RemoteObjectTombstoneStore;
use AlohaSocial\Core\Domain\Federation\RemotePollRepository;
use AlohaSocial\Core\Domain\Federation\RemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\RemoteEngagementTotalsStore;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\RemoteThreadRepository;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaRenditionRepository;
use AlohaSocial\Core\Domain\Notification\ConversationMuteRepository;
use AlohaSocial\Core\Domain\Conversation\ConversationMarkerRepository;
use AlohaSocial\Core\Domain\Notification\NotificationPolicyRepository;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Notification\NotificationSenderRepository;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\QuoteGrantRepository;
use AlohaSocial\Core\Domain\Post\ReplyGrantRepository;
use AlohaSocial\Core\Domain\Post\PostRevisionRepository;
use AlohaSocial\Core\Domain\Post\PollVoteRepository;
use AlohaSocial\Core\Domain\Moderation\HeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\ReportRepository;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Search\SearchIndex;
use AlohaSocial\Core\Domain\Search\TrendRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostRepository;
use AlohaSocial\Core\Domain\Timeline\AccountListRepository;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagRepository;
use AlohaSocial\Core\Domain\Timeline\HomeTimelineRepository;
use AlohaSocial\Core\Domain\Timeline\FeedMarkerRepository;
use AlohaSocial\Core\Domain\Timeline\FeedPreferenceRepository;
use AlohaSocial\Core\Domain\Preference\UserPreferenceRepository;
use AlohaSocial\Core\Domain\Collection\MediaCollectionRepository;
use AlohaSocial\Core\Domain\Emoji\EmojiCatalog;
use AlohaSocial\Core\Domain\Gif\GifCatalog;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkCardRepository;
use AlohaSocial\Core\Domain\Discovery\DiscoverableAccountSource;
use AlohaSocial\Core\Domain\Discovery\DismissedSuggestionRepository;
use AlohaSocial\Core\Domain\Post\PostPinRepository;
use AlohaSocial\Core\Domain\Tagging\PhotoTagRepository;
use AlohaSocial\Core\Domain\Team\TeamRepository;
use AlohaSocial\Core\Platform\Storage\BlobStore;

/**
 * Persistence ports for the application assembly: every repository and store the services read and write through.
 */

final readonly class RepositoryPorts
{

	public function __construct(

		public PostRepository $posts,

		public FollowerRepository $followers,

		public FollowingRepository $followingRepository,

		public RemotePostRepository $remotePosts,

		public RemoteThreadRepository $threadRepository,

		public HomeTimelineRepository $homeTimeline,

		public BlockRepository $blockRepository,

		public AttachmentRepository $attachmentRepository,

		public FavouriteRepository $favouriteRepository,

		public ReactionRepository $reactionRepository,

		public PollVoteRepository $pollVoteRepository,

		public NotificationRepository $notificationRepository,

		public ?NotificationPolicyRepository $notificationPolicies,

		public ?NotificationSenderRepository $notificationSenders,

		public ?ConversationMuteRepository $conversationMutes,

		public ConversationMarkerRepository $conversationMarkers,

		public FeedMarkerRepository $feedMarkers,

		public FeedPreferenceRepository $feedPreferences,

		public UserPreferenceRepository $userPreferences,

		public BoostRepository $boostRepository,

		public BookmarkRepository $bookmarkRepository,

		public MuteRepository $muteRepository,

		public ?HiddenDomainRepository $hiddenDomainRepository,

		public AccountListRepository $accountListRepository,

		public FollowedHashtagRepository $followedHashtagRepository,

		public PostRevisionRepository $postRevisions,

		public PendingRemoteUpdateStore $pendingRemoteUpdates,

		public RemoteObjectTombstoneStore $remoteObjectTombstones,

		public ?BlobStore $blobStore,

		public AtprotoPublicationRepository $atprotoPublications,

		public AtprotoInteractionRepository $atprotoInteractionRepository,

		public ?ScheduledPostRepository $scheduledPostRepository = null,

		public ?FilterRuleRepository $filterRuleRepository = null,

		public ?RemotePollRepository $remotePollRepository = null,

		public ?RemotePollVoteRepository $remotePollVoteRepository = null,

		public ?QuoteGrantRepository $quoteGrantRepository = null,

		public ?ReplyGrantRepository $replyGrantRepository = null,

		public ?MediaRenditionRepository $mediaRenditions = null,

		public ?ReportRepository $reportRepository = null,

		public ?ModerationActionRepository $moderationActions = null,

		public ?HeldPostRepository $heldPostRepository = null,

		public ?SearchIndex $searchIndex = null,

		public ?TrendRepository $trends = null,

		public ?AccountMoveRepository $accountMoveRepository = null,

		public ?AtprotoEventSource $atprotoEventSource = null,

		public ?AtprotoInboundRepository $atprotoInbound = null,

		public ?AtprotoFeedSubscriptionRepository $atprotoFeedSubscriptions = null,

		public ?AtprotoLabelerRepository $atprotoLabelers = null,

		public ?AtprotoPendingEventRepository $atprotoPendingEvents = null,

		public ?RecommendationRepository $recommendationRepository = null,

		public ?RecommendationCandidateSource $recommendationCandidates = null,

		public ?StoryRepository $storyRepository = null,

		public ?PostPinRepository $pinRepository = null,

		public ?MediaCollectionRepository $mediaCollectionRepository = null,

		public ?AccountDataRepository $accountDataRepository = null,

		public ?InboundBlockRepository $inboundBlocks = null,

		public ?AtprotoFollowRepository $atprotoFollowRepository = null,

		public ?PostDeliveryRepository $postDeliveries = null,

		public ?InteractionDeliveryRepository $interactionDeliveries = null,

		public ?LinkCardRepository $linkCardRepository = null,

		public ?EmojiCatalog $emojiCatalog = null,

		public ?GifCatalog $gifCatalog = null,

		public ?RemoteEmojiRepository $remoteEmojiRepository = null,

		public ?DiscoverableAccountSource $discoverableAccounts = null,

		public ?DismissedSuggestionRepository $dismissedSuggestions = null,

		public ?PeerCapabilityStore $peerCapabilities = null,

		public ?RemoteEngagementTotalsStore $engagementTotals = null,

		public ?RemoteBackfillCheckpointStore $remoteBackfillCheckpoints = null,

		public ?FeaturedTagRepository $featuredTagRepository = null,

		public ?AccountNoteRepository $accountNoteRepository = null,

		public ?AccountEndorsementRepository $accountEndorsementRepository = null,

		public ?TeamRepository $teamRepository = null,

		public ?PhotoTagRepository $photoTagRepository = null,

	) {
	}

}
