<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Assembly;

use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Service\Collection\MediaCollectionService;
use AlohaSocial\Core\Service\PinService;
use AlohaSocial\Core\Service\Atproto\PdsMigrationService;
use AlohaSocial\Core\Service\Federation\ActorProfileUpdateService;
use AlohaSocial\Core\Service\Search\SearchService;
use AlohaSocial\Core\Service\FollowRequestService;
use AlohaSocial\Core\Service\Recommendation\RecommendationService;
use AlohaSocial\Core\Service\Story\StoryService;

/**
 * Pre-built services a host may inject into the assembly instead of the defaults the assembler constructs.
 */

final readonly class ServicePorts
{

	public function __construct(

		public ?SearchService $search = null,

		public ?FollowRequestService $followRequests = null,

		public ?ActorProfileUpdateService $profileUpdates = null,

		public ?RecommendationService $recommendationService = null,

		public ?StoryService $storyService = null,

		public ?PinService $pinService = null,

		public ?MediaCollectionService $mediaCollectionService = null,

		public ?NativePdsService $pds = null,

		public ?PdsMigrationService $pdsMigrations = null,

	) {
	}

}
