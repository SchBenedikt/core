<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\InboundBlockRepository;
use AlohaSocial\Core\Domain\Federation\LocalActorProfile;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileWriter;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\TimelineCursor;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Search\RemoteActorSearch;
use AlohaSocial\Core\Domain\Search\RemoteHandle;
use AlohaSocial\Core\Domain\Search\RemoteSearchException;
use AlohaSocial\Core\Service\AccountNoteService;
use AlohaSocial\Core\Service\EndorsementService;
use AlohaSocial\Core\Service\FamiliarFollowersService;
use AlohaSocial\Core\Service\LocalRelationshipService;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Service\Federation\ActorProfileUpdateService;
use AlohaSocial\Core\Service\Federation\RemotePostAccess;
use AlohaSocial\Core\Service\MuteService;
use InvalidArgumentException;

/**
 * Account endpoints of the Mastodon compatibility API: local and remote
 * account reads, followers/following, account statuses, notes, pins,
 * endorsements, familiar followers and credential updates. Extracted
 * verbatim from MastodonService; shared plumbing resolves through
 * MastodonSupport, relationship projections through
 * MastodonSocialGraph and media ownership through MastodonMedia.
 */

final class MastodonAccounts
{
	public function __construct(
		private readonly MastodonSupport $support,
		private readonly MastodonSocialGraph $socialGraphEndpoint,
		private readonly MastodonMedia $mediaEndpoint,
		private readonly PostRepository $posts,
		private readonly MastodonPresenter $presenter,
		private readonly ?LocalRelationshipService $relationships,
		private readonly ?RemotePostRepository $remotePosts,
		private readonly ?MuteService $mutes,
		private readonly ?RemotePostAccess $remoteAccess,
		private readonly ?BlockRepository $blocks,
		private readonly ?InboundBlockRepository $inboundBlocks,
		private readonly ?LocalActorDirectory $localActors,
		private readonly ?RemoteActorSearch $remoteAccountSearch,
		private readonly ?LocalActorProfileProvider $profiles,
		private readonly ?AccountNoteService $accountNotes,
		private readonly ?EndorsementService $endorsements,
		private readonly ?FamiliarFollowersService $familiarFollowers,
		private readonly ?LocalActorProfileWriter $profileWriter,
		private readonly ?ActorProfileUpdateService $profileUpdates,
	) {
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function accountStatuses(
		string $accountId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		?string $viewerId = null,
	): array {
		$this->support->requireEnabled();
		if ($this->support->isRemoteActorTarget($accountId)) {
			return $this->remoteAccountStatuses(
				$accountId,
				$limit,
				$maxId,
				$sinceId,
				$minId,
				$viewerId,
			);
		}

		$this->support->requireLocalAccount($accountId);
		[$before, $beforeId, $after, $afterId] = $this->support->cursor($maxId, $sinceId ?? $minId);

		$includeFollowers = $viewerId !== null
			&& ($viewerId === $accountId
				|| $this->relationships?->isLocalFollower($viewerId, $accountId) === true);

		$posts = $this->posts->authorTimeline(
			$accountId,
			$this->support->clamp($limit),
			$before,
			$beforeId,
			$after,
			$afterId,
			$includeFollowers,
		);

		return $this->presenter->statuses($posts, $viewerId);
	}

	/**
	 * `GET /accounts/{id}/statuses` for a remote actor.
	 *
	 * Only cached remote rows are served — the compatibility surface never
	 * fetches an actor's outbox on demand. Each row passes the same
	 * per-viewer read rule remote status reads apply: public and unlisted
	 * content is open, followers-only and unknown audiences need an accepted
	 * follow of the author, direct content is refused, and a block in either
	 * direction hides the entry. Mutes hide the actor's rows the same way
	 * they do on the list timeline. Like the local timeline, replies and
	 * the actor's boosts of other objects are included.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function remoteAccountStatuses(
		string $actorId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		?string $viewerId,
	): array {
		if ($this->remotePosts === null) {
			throw new MastodonRequestException(
				503,
				'timeline_not_configured',
				'Remote timeline storage is not configured.',
			);
		}

		if ($maxId !== null && $maxId !== ''
			&& (($sinceId !== null && $sinceId !== '') || ($minId !== null && $minId !== ''))
		) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'max_id and since_id/min_id cannot be combined.',
			);
		}

		$before = null;
		$after = null;
		if ($maxId !== null && $maxId !== '') {
			$before = $this->remoteStatusCursor($actorId, $maxId);
		}
		$since = $sinceId ?? $minId;
		if ($since !== null && $since !== '') {
			$after = $this->remoteStatusCursor($actorId, $since);
		}

		$scan = max(100, $this->support->clamp($limit) * 4);
		$rows = $this->remotePosts->timelineForActors([$actorId], $scan, $before, $after);

		$muted = $viewerId === null
			? []
			: array_fill_keys($this->mutes?->actorIds($viewerId) ?? [], true);

		// Two passes so every boost target resolves in one bounded read
		// instead of one findPostByObjectId per boost row in the scan.
		$visible = [];
		$boostObjectIds = [];
		foreach ($rows as $remote) {
			if (!$this->remoteTimelineEntryVisible($remote, $viewerId, $muted)) {
				continue;
			}

			$visible[] = $remote;
			if ($remote->isBoost()) {
				$boostObjectIds[] = $remote->objectId;
			}
		}
		$boostObjects = $boostObjectIds === []
			? []
			: $this->remotePosts->findPostsByObjectIds($boostObjectIds);

		$jobs = [];
		$toProject = [];
		foreach ($visible as $remote) {
			if ($remote->isBoost()) {
				$object = $boostObjects[$remote->objectId] ?? null;
				if ($object === null || $object->deletedAt !== null
					|| !$this->remoteTimelineEntryVisible($object, $viewerId, $muted)
				) {
					continue;
				}

				$jobs[] = ['boost' => [$remote, $object]];
				$toProject[$object->activityId] = $object;
				continue;
			}

			$jobs[] = ['post' => $remote];
			$toProject[$remote->activityId] = $remote;
		}

		$statuses = $toProject === []
			? []
			: $this->presenter->remoteStatuses(array_values($toProject), $viewerId);

		$boostAccounts = $this->presenter->actorAccountsFor(array_map(
			static fn (array $job): string => $job['boost'][0]->actorId,
			array_values(array_filter($jobs, static fn (array $job): bool => isset($job['boost']))),
		));

		$result = [];
		foreach ($jobs as $job) {
			if (isset($job['boost'])) {
				[$remote, $object] = $job['boost'];
				$original = $statuses[$object->activityId] ?? null;
				if ($original !== null) {
					$result[] = $this->presenter->remoteBoostStatus(
						$remote,
						$this->support->withRemotePoll($original, $object, $viewerId),
						$boostAccounts[$remote->actorId] ?? null,
					);
				}
				continue;
			}

			$remote = $job['post'];
			$status = $statuses[$remote->activityId] ?? null;
			if ($status !== null) {
				$result[] = $this->support->withRemotePoll($status, $remote, $viewerId);
			}
		}

		return array_slice($result, 0, $this->support->clamp($limit));
	}

	/**
	 * Resolves a remote status id back to the stored row's pagination key for
	 * one actor's timeline. A post projects its object id, a boost projects
	 * its Announce activity id, so each id shape resolves through the lookup
	 * that owns it; the row must still belong to the timeline's actor.
	 */
	private function remoteStatusCursor(string $actorId, string $statusId): TimelineCursor
	{
		$post = $this->remotePosts?->findPostByObjectId($statusId);
		if ($post !== null && $post->actorId === $actorId && $post->deletedAt === null) {
			return new TimelineCursor($post->publishedAt, $post->activityId);
		}

		$boost = $this->remotePosts?->findByActivityId($statusId);
		if ($boost !== null && $boost->isBoost()
			&& $boost->actorId === $actorId && $boost->deletedAt === null
		) {
			return new TimelineCursor($boost->publishedAt, $boost->activityId);
		}

		throw new MastodonRequestException(404, 'not_found', 'Status cursor not found.');
	}

	/**
	 * The per-viewer read rule for one remote timeline row, plus the mute
	 * filter the list timeline applies. `$muted` maps actor ids the viewer
	 * muted; a boost is hidden when either the boosting actor or the
	 * announced author is muted.
	 *
	 * @param array<string, bool> $muted
	 */
	private function remoteTimelineEntryVisible(RemotePost $post, ?string $viewerId, array $muted): bool
	{
		$authorId = $post->objectAuthorId ?? $post->actorId;
		if ($viewerId !== null
			&& (isset($muted[$post->actorId]) || isset($muted[$authorId]))
		) {
			return false;
		}

		if ($this->remoteAccess !== null) {
			return $this->remoteAccess->viewerMayRead($post, $viewerId);
		}

		// Without the shared access policy only openly addressed audiences
		// are safe to enumerate, matching the presenter's reply-parent rule.
		return $post->audience === Visibility::Public || $post->audience === Visibility::Unlisted;
	}

	/**
	 * The public profile of one local account.
	 *
	 * The shape is deliberately the same minimal account used by statuses and
	 * notifications; profile detail fields stay host-owned. Without a local
	 * directory there is no way to tell a local id from a remote one, so the
	 * host has opted out of that check and the projection is returned for the
	 * requested id.
	 *
	 * @return array<string, mixed>
	 */
	public function account(string $accountId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($accountId);

		return $this->presenter->account($accountId);
	}

	/**
	 * Look up a local account or resolve one exact remote Mastodon handle.
	 *
	 * @return array<string, mixed>
	 */
	public function lookupAccount(string $userId, string $acct): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		$acct = trim($acct);
		if (str_starts_with($acct, '@')) {
			$acct = substr($acct, 1);
		}

		$localAccountId = $this->localAccountIdForAcct($acct);
		if ($localAccountId !== null) {
			return $this->presenter->account($localAccountId);
		}

		$handle = RemoteHandle::tryFrom($acct);
		if ($handle === null) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}
		if ($this->remoteAccountSearch === null) {
			throw new MastodonRequestException(
				503,
				'search_not_configured',
				'Remote account lookup is not configured.',
			);
		}

		try {
			$profile = $this->remoteAccountSearch->lookup($handle);
		} catch (RemoteSearchException) {
			throw new MastodonRequestException(503, 'remote_search_failed', 'Remote account lookup failed.');
		}

		if ($profile === null
			|| $this->blocks?->findByActor($userId, $profile->actorId) !== null
			|| $this->inboundBlocks?->isBlocked($userId, $profile->actorId) === true
		) {
			throw new MastodonRequestException(404, 'not_found', 'Account not found.');
		}

		return $this->presenter->remoteAccount($profile);
	}

	private function localAccountIdForAcct(string $acct): ?string
	{
		if (str_contains($acct, '@')) {
			$separator = strrpos($acct, '@');
			$username = substr($acct, 0, $separator);
			$domain = strtolower(substr($acct, $separator + 1));
			$instanceHost = strtolower((string) parse_url($this->presenter->baseUrl(), PHP_URL_HOST));
			if ($domain !== $instanceHost) {
				return null;
			}
			$acct = $username;
		}

		return $acct !== '' && $this->localActors?->has($acct) === true ? $acct : null;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function accountFollowers(
		string $accountId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		?string $viewerId = null,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($accountId);
		$relationships = $this->socialGraphEndpoint->requireRelationships();

		if ($this->profiles?->profile($accountId)?->hideCollections === true && $viewerId !== $accountId) {
			return [];
		}

		return $this->support->accountPage(
			$relationships->followerAccountIds($accountId),
			$limit,
			$maxId,
			$sinceId,
			$minId,
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function accountFollowing(
		string $accountId,
		int $limit,
		?string $maxId,
		?string $sinceId,
		?string $minId,
		?string $viewerId = null,
	): array {
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($accountId);
		$relationships = $this->socialGraphEndpoint->requireRelationships();

		if ($this->profiles?->profile($accountId)?->hideCollections === true && $viewerId !== $accountId) {
			return [];
		}

		return $this->support->accountPage(
			$relationships->followingAccountIds($accountId),
			$limit,
			$maxId,
			$sinceId,
			$minId,
		);
	}

	/**
	 * `POST /accounts/{id}/note` — set or clear the signed-in account's
	 * private note about another account. The note is owner-scoped: it is
	 * readable only through the viewer's own relationship projections and
	 * is never federated. An empty comment clears the note.
	 *
	 * @return array<string, mixed> the updated relationship
	 */
	public function setAccountNote(string $userId, string $targetId, mixed $comment): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$notes = $this->requireAccountNotes();
		$targetId = $this->socialGraphEndpoint->requireAccountTarget($targetId);

		try {
			$notes->set($userId, $targetId, $comment);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->socialGraphEndpoint->accountRelationship($userId, $targetId);
	}

	/**
	 * `POST /accounts/{id}/pin` — feature another account on the signed-in
	 * account's profile. The target must be an account the viewer already
	 * follows with an accepted edge; featuring twice keeps the first
	 * endorsement.
	 *
	 * @return array<string, mixed> the updated relationship
	 */
	public function pinAccount(string $userId, string $targetId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$endorsements = $this->requireEndorsements();
		$targetId = $this->socialGraphEndpoint->requireAccountTarget($targetId);

		try {
			$endorsements->endorse($userId, $targetId);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->socialGraphEndpoint->accountRelationship($userId, $targetId);
	}

	/**
	 * `POST /accounts/{id}/unpin` — stop featuring an account. Unfeaturing
	 * one that was not featured is a successful no-op.
	 *
	 * @return array<string, mixed> the updated relationship
	 */
	public function unpinAccount(string $userId, string $targetId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$endorsements = $this->requireEndorsements();
		$targetId = $this->socialGraphEndpoint->requireAccountTarget($targetId);

		try {
			$endorsements->unendorse($userId, $targetId);
		} catch (ValidationException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		return $this->socialGraphEndpoint->accountRelationship($userId, $targetId);
	}

	/**
	 * `GET /endorsements` — the accounts the signed-in account features,
	 * newest first. Only the viewer's own endorsements are listed.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function endorsements(string $userId, int $limit, int $offset = 0): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$endorsements = $this->requireEndorsements();

		$limit = max(1, min($limit, 80));

		$targetIds = [];
		foreach ($endorsements->list($userId, $limit, $offset) as $endorsement) {
			$targetId = $endorsement->targetId;
			if ($this->localActors?->has($targetId) !== true && !$this->support->isRemoteActorId($targetId)) {
				continue;
			}

			$targetIds[] = $targetId;
		}
		$accounts = $this->presenter->actorAccountsFor($targetIds);

		return array_map(
			fn (string $targetId): array => $accounts[$targetId] ?? $this->presenter->actorAccount($targetId),
			$targetIds,
		);
	}

	/**
	 * `GET /accounts/familiar_followers` — for each requested account, the
	 * accounts the viewer follows that also follow it, capped per target.
	 *
	 * @param list<string> $targetIds
	 *
	 * @return list<array{id: string, accounts: list<array<string, mixed>>}>
	 */
	public function familiarFollowers(string $userId, array $targetIds): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$familiar = $this->requireFamiliarFollowers();

		$byTarget = [];
		$allAccountIds = [];
		foreach (array_slice($targetIds, 0, FamiliarFollowersService::MAX_TARGETS_PER_CALL) as $targetId) {
			$targetId = trim($targetId);
			if ($targetId === '') {
				continue;
			}

			$accountIds = $familiar->familiarFor($userId, $targetId);
			$byTarget[] = [$targetId, $accountIds];
			foreach ($accountIds as $accountId) {
				$allAccountIds[$accountId] = true;
			}
		}
		$accounts = $this->presenter->actorAccountsFor(array_keys($allAccountIds));

		$results = [];
		foreach ($byTarget as [$targetId, $accountIds]) {
			$results[] = [
				'id' => $targetId,
				'accounts' => array_map(
					fn (string $accountId): array => $accounts[$accountId] ?? $this->presenter->actorAccount($accountId),
					$accountIds,
				),
			];
		}

		return $results;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function verifyCredentials(string $userId): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);

		return $this->presenter->account($userId);
	}

	/**
	 * `PUT /accounts/update_credentials` — updates the signed-in account's
	 * public profile fields and returns the account entity.
	 *
	 * Accepted fields are `display_name`, `note` (stored as the plain-text
	 * profile summary), `avatar` and `header` (owned media attachment ids,
	 * resolved to their absolute URLs). Profile data is host-owned: the write
	 * goes through the {@see LocalActorProfileWriter} port, and a host that
	 * does not implement it answers `503 profile_writes_not_configured`
	 * instead of pretending the edit persisted. When the shared profile
	 * update service is wired, a signed `Update(Person)` is queued for the
	 * account's followers.
	 *
	 * @param array<string, mixed> $fields
	 *
	 * @return array<string, mixed>
	 */
	public function updateCredentials(string $userId, array $fields): array
	{
		$this->support->requireEnabled();
		$this->support->requireLocalAccount($userId);
		$writer = $this->profileWriter ?? throw new MastodonRequestException(
			503,
			'profile_writes_not_configured',
			'Profile updates are not configured on this host.',
		);

		$current = $this->profiles?->profile($userId);

		$displayName = $current?->displayName ?? $userId;
		if (array_key_exists('display_name', $fields)) {
			$provided = $fields['display_name'];
			if (!is_string($provided)) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'display_name must be a string.',
				);
			}

			$provided = trim($provided);
			if ($provided !== '') {
				$displayName = $provided;
			}
		}

		$summary = $current?->summary ?? '';
		if (array_key_exists('note', $fields)) {
			$note = $fields['note'];
			if (!is_string($note)) {
				throw new MastodonRequestException(
					422,
					'validation_failed',
					'note must be a string.',
				);
			}

			// The stored summary is plain text; the account projection escapes
			// it again, so incoming Mastodon HTML is reduced to its text.
			$summary = trim(html_entity_decode(strip_tags($note), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		}

		$avatarUrl = $current?->avatarUrl;
		if (array_key_exists('avatar', $fields)) {
			$avatarUrl = $this->credentialMediaUrl($userId, $fields['avatar']);
		}

		$headerUrl = $current?->headerUrl;
		if (array_key_exists('header', $fields)) {
			$headerUrl = $this->credentialMediaUrl($userId, $fields['header']);
		}

		try {
			$writer->save(new LocalActorProfile(
				userId: $userId,
				displayName: $displayName,
				summary: $summary,
				avatarUrl: $avatarUrl,
				headerUrl: $headerUrl,
				attachmentUrls: $current?->attachmentUrls ?? [],
				fields: $current?->fields ?? [],
				locked: $current?->locked ?? false,
				hideCollections: $current?->hideCollections ?? false,
				updatedAt: $this->support->now(),
				createdAt: $current?->createdAt,
			));
		} catch (InvalidArgumentException $exception) {
			throw new MastodonRequestException(422, 'validation_failed', $exception->getMessage());
		}

		$this->profileUpdates?->publish($userId);

		return $this->presenter->account($userId);
	}

	/**
	 * Resolves one `avatar`/`header` media id to the absolute URL the profile
	 * projection requires. The attachment must belong to the caller; a
	 * missing or foreign id is the same 404 Mastodon answers for unknown
	 * media.
	 */
	private function credentialMediaUrl(string $userId, mixed $mediaId): string
	{
		if (!is_string($mediaId) || trim($mediaId) === '') {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'The media id must be a non-empty string.',
			);
		}

		$media = $this->mediaEndpoint->requireMedia();
		$attachment = $media->find(trim($mediaId));
		if ($attachment === null || $attachment->ownerId !== $userId) {
			throw new MastodonRequestException(404, 'not_found', 'Media attachment not found.');
		}

		if (!in_array($attachment->mimeType, Attachment::IMAGE_MIME_TYPES, true)) {
			throw new MastodonRequestException(
				422,
				'validation_failed',
				'Profile media must be an image attachment.',
			);
		}

		return (string) ($media->present($attachment)['url'] ?? '');
	}

	private function requireAccountNotes(): AccountNoteService
	{
		if ($this->accountNotes === null) {
			throw new MastodonRequestException(
				503,
				'account_notes_not_configured',
				'Account note storage is not configured.',
			);
		}

		return $this->accountNotes;
	}

	private function requireEndorsements(): EndorsementService
	{
		if ($this->endorsements === null) {
			throw new MastodonRequestException(
				503,
				'endorsements_not_configured',
				'Account endorsement storage is not configured.',
			);
		}

		return $this->endorsements;
	}

	private function requireFamiliarFollowers(): FamiliarFollowersService
	{
		if ($this->familiarFollowers === null) {
			throw new MastodonRequestException(
				503,
				'familiar_followers_not_configured',
				'Familiar follower storage is not configured.',
			);
		}

		return $this->familiarFollowers;
	}

}
