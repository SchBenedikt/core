<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Migration;

use AlohaSocial\Core\Domain\Atproto\AtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Collection\MediaCollectionRepository;
use AlohaSocial\Core\Domain\Federation\AccountMoveRepository;
use AlohaSocial\Core\Domain\Federation\ActivityLog;
use AlohaSocial\Core\Domain\Federation\RemotePollRepository;
use AlohaSocial\Core\Domain\Federation\RemotePollVoteRepository;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\Federation\BlockRepository;
use AlohaSocial\Core\Domain\Federation\FollowerRepository;
use AlohaSocial\Core\Domain\Federation\FollowingRepository;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileProvider;
use AlohaSocial\Core\Domain\Federation\LocalActorProfileWriter;
use AlohaSocial\Core\Domain\Federation\MuteRepository;
use AlohaSocial\Core\Domain\Filter\FilterRuleRepository;
use AlohaSocial\Core\Domain\Interaction\ReactionRepository;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Moderation\HeldPostRepository;
use AlohaSocial\Core\Domain\Moderation\ModerationActionRepository;
use AlohaSocial\Core\Domain\Moderation\ReportRepository;
use AlohaSocial\Core\Domain\Notification\NotificationRepository;
use AlohaSocial\Core\Domain\Post\BookmarkRepository;
use AlohaSocial\Core\Domain\Post\BoostRepository;
use AlohaSocial\Core\Domain\Post\FavouriteRepository;
use AlohaSocial\Core\Domain\Post\PostPinRepository;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\PostRevisionRepository;
use AlohaSocial\Core\Domain\Recommendation\RecommendationRepository;
use AlohaSocial\Core\Domain\Scheduling\ScheduledPostRepository;
use AlohaSocial\Core\Domain\Story\StoryRepository;
use AlohaSocial\Core\Domain\Timeline\AccountListRepository;
use AlohaSocial\Core\Domain\Timeline\FollowedHashtagRepository;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Platform\Db\TransactionRunner;
use DateTimeImmutable;
use JsonException;

/**
 * The host-facing cutover facade: one port set, three operations.
 *
 * A host (the standalone server, later the Nextcloud bridge) wires
 * its repositories once and calls export/validate/import without
 * knowing the section plumbing. Accounts stay host-supplied (the
 * core never owns them); every repository port is optional and a
 * missing port reports its sections as deferred on import and
 * omitted on export — never silently dropped.
 */
final class CutoverRunner
{
	private readonly CutoverValidator $validator;

	private readonly CutoverImporter $importer;

	private readonly CutoverExporter $exporter;

	/**
	 * @param list<array<string, mixed>>|CutoverAccountSource $accounts host-owned
	 *        account rows, or a host source projecting them (the bridge seam)
	 * @param ?list<string> $localUserIds derived from $accounts when null
	 * @param list<string> $atprotoSources inbound sync sources whose checkpoints export
	 */
	public function __construct(
		string $instanceUrl,
		array|CutoverAccountSource $accounts,
		PdsRepository $pds,
		?array $localUserIds = null,
		array $atprotoSources = [],
		?TransactionRunner $transactions = null,
		?PostRepository $posts = null,
		?FollowerRepository $followers = null,
		?FollowingRepository $following = null,
		?ActivityLog $activityLog = null,
		?JobQueue $queue = null,
		?PostRevisionRepository $revisions = null,
		?AttachmentRepository $media = null,
		?ReactionRepository $reactions = null,
		?FavouriteRepository $favourites = null,
		?BoostRepository $boosts = null,
		?BookmarkRepository $bookmarks = null,
		?PostPinRepository $postPins = null,
		?BlockRepository $blocks = null,
		?MuteRepository $mutes = null,
		?AccountListRepository $accountLists = null,
		?FollowedHashtagRepository $followedHashtags = null,
		?NotificationRepository $notifications = null,
		?ScheduledPostRepository $scheduledPosts = null,
		?StoryRepository $stories = null,
		?MediaCollectionRepository $mediaCollections = null,
		?FilterRuleRepository $filterRules = null,
		?ReportRepository $reports = null,
		?ModerationActionRepository $moderationActions = null,
		?HeldPostRepository $heldPosts = null,
		?LocalActorProfileProvider $profileProvider = null,
		?LocalActorProfileWriter $profileWriter = null,
		?RecommendationRepository $recommendations = null,
		?AtprotoPublicationRepository $atprotoPublications = null,
		?AtprotoInboundRepository $atprotoInbound = null,
		?AccountMoveRepository $accountMoves = null,
		?RemotePostRepository $remotePosts = null,
		?RemotePollRepository $remotePolls = null,
		?RemotePollVoteRepository $remotePollVotes = null,
	) {
		if ($accounts instanceof CutoverAccountSource) {
			$localUserIds ??= $accounts->localUserIds();
			$accounts = $accounts->accountRows();
		}
		$this->validator = new CutoverValidator();
		$this->importer = new CutoverImporter(
			$this->validator,
			$pds,
			$transactions,
			$posts,
			$followers,
			$following,
			$activityLog,
			$queue,
			$revisions,
			$media,
			$reactions,
			$favourites,
			$boosts,
			$bookmarks,
			$postPins,
			$blocks,
			$mutes,
			$accountLists,
			$followedHashtags,
			$notifications,
			$scheduledPosts,
			$stories,
			$mediaCollections,
			$filterRules,
			$accountMoves,
			$reports,
			$moderationActions,
			$heldPosts,
			$profileProvider,
			$profileWriter,
			$recommendations,
			$atprotoPublications,
			$atprotoInbound,
			$remotePosts,
			$remotePolls,
			$remotePollVotes,
		);
		$this->exporter = new CutoverExporter(
			$instanceUrl,
			$accounts,
			$localUserIds,
			$atprotoSources,
			$posts,
			$followers,
			$following,
			$revisions,
			$media,
			$reactions,
			$favourites,
			$boosts,
			$bookmarks,
			$postPins,
			$blocks,
			$mutes,
			$accountLists,
			$followedHashtags,
			$notifications,
			$scheduledPosts,
			$stories,
			$mediaCollections,
			$filterRules,
			$reports,
			$moderationActions,
			$heldPosts,
			$profileProvider,
			$recommendations,
			$atprotoPublications,
			$pds,
			$atprotoInbound,
			$accountMoves,
			$activityLog,
			$queue,
			$remotePosts,
			$remotePolls,
			$remotePollVotes,
		);
	}

	public function export(DateTimeImmutable $now): CutoverExportReport
	{
		return $this->exporter->export($now);
	}

	/**
	 * @throws JsonException
	 */
	public function exportJson(DateTimeImmutable $now): string
	{
		return $this->exporter->exportJson($now);
	}

	/**
	 * @throws InvalidMigrationDatasetException on schema-level export errors
	 */
	public function validate(string $json, string $source = '<memory>'): MigrationReport
	{
		return $this->validator->validateJson($json, $source);
	}

	/**
	 * Validate-first, restartable import (see {@see CutoverImporter}).
	 *
	 * @throws JsonException on malformed JSON (via the validator)
	 * @throws InvalidMigrationDatasetException on schema-level export errors
	 */
	public function import(string $json, string $source = '<memory>'): CutoverImportReport
	{
		return $this->importer->importJson($json, $source);
	}

	/**
	 * Export this instance, validate the result, and import it back
	 * into the same repositories: every section must come back
	 * skipped (or deferred/omitted where the port set cannot
	 * enumerate it), which is the cheapest end-to-end sanity check
	 * a host can run before a real cutover.
	 *
	 * @throws JsonException
	 */
	public function verifyRoundTrip(DateTimeImmutable $now): CutoverRoundTripReport
	{
		$export = $this->exporter->export($now);
		$json = $this->exporter->exportJson($now);
		$validation = $this->validator->validateJson($json, '<round-trip>');

		return new CutoverRoundTripReport(
			$export,
			$validation,
			$this->importer->importJson($json, '<round-trip>'),
		);
	}
}
