<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Recommendation;

use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\HiddenDomainRepository;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationPolicy;
use AlohaSocial\Core\Domain\Moderation\StoredModerationPolicy;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Recommendation\RecommendationCandidate;
use AlohaSocial\Core\Domain\Recommendation\RecommendationEligibility;
use AlohaSocial\Core\Domain\Recommendation\RecommendationPreference;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Service\AiContentService;
use AlohaSocial\Core\Service\UserPreferenceService;

use function array_fill_keys;
use function array_values;
use function in_array;

/**
 * The fail-closed per-reader filter for ranked candidates.
 *
 * The candidate source already limits itself to public rows; this class
 * re-checks visibility, excludes sensitive content and the reader's own posts,
 * applies the reader's blocks/mutes, the instance moderation policy, the
 * reader's hide-AI switch and the optional language preference. Unknown
 * language rows are excluded when the reader asked for specific languages.
 */
final class StoredRecommendationEligibility implements RecommendationEligibility
{
	public function __construct(
		private readonly BlockRepository $blocks,
		private readonly MuteRepository $mutes,
		private readonly ModerationPolicy $moderation,
		private readonly Clock $clock,
		private readonly ?HiddenDomainRepository $hiddenDomains = null,
		private readonly ?UserPreferenceService $userPreferences = null,
		private readonly ?AiContentService $aiContent = null,
	) {
	}

	public function filter(
		string $viewerId,
		array $candidates,
		RecommendationPreference $preference,
	): array {
		$blocked = array_fill_keys($this->blocks->actorIds($viewerId), true);
		$muted = array_fill_keys($this->mutes->actorIds($viewerId, $this->clock->now()), true);
		$hidden = array_fill_keys($this->hiddenDomains?->domainsFor($viewerId) ?? [], true);
		// The reader's own hide-AI switch applies here exactly as it does on
		// the timelines: only a declared AI label hides, and only when both
		// halves of the check are wired.
		$hideAi = $this->userPreferences !== null
			&& $this->aiContent !== null
			&& $this->userPreferences->preference($viewerId)->hideAi
			? $this->aiContent
			: null;
		$allowed = [];

		foreach ($candidates as $candidate) {
			if ($candidate->visibility !== Visibility::Public
				|| $candidate->authorId === $viewerId
				|| $candidate->contentWarning !== null
				|| ($hideAi !== null && $hideAi->isAiGenerated($candidate->content))
				|| isset($blocked[$candidate->authorId])
				|| isset($muted[$candidate->authorId])
				|| ($candidate->objectAuthorId !== null && isset($blocked[$candidate->objectAuthorId]))
				|| ($candidate->objectAuthorId !== null && isset($muted[$candidate->objectAuthorId]))
				|| !$this->moderation->allowsActor($candidate->authorId)
				|| ($candidate->objectAuthorId !== null && !$this->moderation->allowsActor($candidate->objectAuthorId))
				|| $this->domainHidden($hidden, $candidate->authorId)
				|| ($candidate->objectAuthorId !== null && $this->domainHidden($hidden, $candidate->objectAuthorId))
			) {
				continue;
			}

			if ($preference->languages !== [] && !$candidate->sharesLanguage($preference->languages)) {
				continue;
			}

			$allowed[] = $candidate;
		}

		return $allowed;
	}

	/**
	 * Personal domain hides suppress candidates authored on the domain,
	 * including a boosted object's original author. Author ids without a
	 * host (local actors) can never match.
	 *
	 * @param array<string, true> $hidden
	 */
	private function domainHidden(array $hidden, string $actorId): bool
	{
		if ($hidden === []) {
			return false;
		}

		$domain = StoredModerationPolicy::domainOf($actorId);

		return $domain !== null && isset($hidden[$domain]);
	}
}
