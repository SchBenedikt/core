<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Assembly;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoBlobUrlBuilder;
use AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy;
use AlohaSocial\Core\Domain\Atproto\AtprotoInteractionTargetPolicy;
use AlohaSocial\Core\Domain\Atproto\AtprotoDestructiveVerifier;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublisher;
use AlohaSocial\Core\Protocol\Atproto\DpopResourceProofProvider;

/**
 * AT Protocol ports for the application assembly that are not repositories (account resolution, publishing, discovery, verification).
 */

final readonly class AtprotoPorts
{

	public function __construct(

		public ?AtprotoAccountResolver $atprotoAccounts,

		public ?AtprotoPublisher $atprotoPublisher,

		public ?DpopResourceProofProvider $atprotoDpop = null,

		public ?AtprotoModerationPolicy $atprotoModeration = null,

		public ?AtprotoBlobUrlBuilder $atprotoBlobs = null,

		public ?AtprotoDestructiveVerifier $atprotoVerifier = null,

		public ?AtprotoInteractionTargetPolicy $atprotoRemoteTargetPolicy = null,

	) {
	}

}
