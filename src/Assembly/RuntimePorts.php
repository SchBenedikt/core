<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Assembly;

use AlohaSocial\Core\Domain\Federation\ActivityLog;
use AlohaSocial\Core\Domain\Federation\ActorInboxResolver;
use AlohaSocial\Core\Domain\Federation\ActorResolver;
use AlohaSocial\Core\Domain\Federation\BlockedActorPolicy;
use AlohaSocial\Core\Domain\Federation\FollowPolicy;
use AlohaSocial\Core\Domain\Federation\InboxResolver;
use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileWriter;
use AlohaSocial\Core\Domain\Federation\MentionResolver;
use AlohaSocial\Core\Domain\Recommendation\RecommendationSnapshotCache;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemotePostImporter;
use AlohaSocial\Core\Domain\Notification\NotificationEventSink;
use AlohaSocial\Core\Domain\Notification\NotificationPolicy;
use AlohaSocial\Core\Domain\Notification\NotificationRelationshipReader;
use AlohaSocial\Core\Domain\Notification\NotificationSenderAge;
use AlohaSocial\Core\Domain\Notification\NotificationThreadResolver;
use AlohaSocial\Core\Domain\Notification\NotificationTypePolicy;
use AlohaSocial\Core\Domain\Post\DirectMessagePolicy;
use AlohaSocial\Core\Domain\Post\QuotePolicy;
use AlohaSocial\Core\Domain\Moderation\PostHoldPolicy;
use AlohaSocial\Core\Domain\Search\RemoteActorSearch;
use AlohaSocial\Core\Domain\Translation\TranslationProvider;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use AlohaSocial\Core\Platform\Events\EventBroker;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Media\MediaProbe;
use AlohaSocial\Core\Platform\Media\MediaProcessor;
use AlohaSocial\Core\Platform\Media\MediaTranscoder;
use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Core\Platform\Image\ImageProcessor;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Platform\Moderation\AdminAuthorization;
use AlohaSocial\Core\Support\IdGenerator;
use Psr\Log\LoggerInterface;

/**
 * Runtime/platform ports for the application assembly: clock, config, identity, policies, resolvers and other non-repository collaborators.
 */

final readonly class RuntimePorts
{

	public function __construct(

		public Clock $clock,

		public Config $config,

		public ?BlockedActorPolicy $blockedActors,

		public ?FollowPolicy $followPolicy,

		public ?DirectMessagePolicy $directMessagePolicy,

		public ?QuotePolicy $quotePolicy,

		public ?NotificationTypePolicy $notificationTypePolicy,

		public ?NotificationRelationshipReader $notificationRelationships,

		public ?NotificationSenderAge $notificationSenderAge,

		public ?NotificationEventSink $notificationEventSink,

		public ?NotificationThreadResolver $notificationThreadResolver,

		public ?NotificationPolicy $notificationDefaultPolicy,

		public ImageProcessor $imageProcessor,

		public ?HostResolver $hostResolver,

		public InboxResolver $inboxResolver,

		public ?HttpClient $httpClient,

		public ?RsaKeyPair $signingKey,

		public ?ActorResolver $actorResolver,

		public ?MentionResolver $mentionResolver,

		public ActivityLog $activityLog,

		public ?LocalActorDirectory $localActors,

		public JobQueue $queue,

		public IdGenerator $ids,

		public ?LoggerInterface $logger,

		public bool $debug,

		public ?TransactionRunner $transactions = null,

		public ?MediaProbe $mediaProbe = null,

		public ?MediaTranscoder $mediaTranscoder = null,

		public ?MediaProcessor $mediaProcessor = null,

		public ?AdminAuthorization $adminAuthorization = null,

		public ?PostHoldPolicy $postHoldPolicy = null,

		public ?RemoteActorSearch $remoteActorSearch = null,

		public ?LocalActorProfileProvider $localProfiles = null,

		public ?LocalActorProfileWriter $profileWriter = null,

		public ?RemoteActorFetcher $remoteActors = null,

		public ?ActorInboxResolver $actorInboxResolver = null,

		public ?RemotePostImporter $remotePostImporter = null,

		public ?RecommendationSnapshotCache $recommendationSnapshots = null,

		public ?EventBroker $eventBroker = null,

		public ?TranslationProvider $translationProvider = null,

	) {
	}

}
