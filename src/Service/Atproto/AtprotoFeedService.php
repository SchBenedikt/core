<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Atproto;

use AlohaSocial\Core\Domain\Atproto\AllowAllAtprotoContent;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountCollectionResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedGenerator;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscription;
use AlohaSocial\Core\Domain\Atproto\AtprotoFeedSubscriptionRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelAction;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelVerdict;
use AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy;
use AlohaSocial\Core\Domain\Atproto\AtprotoViewerLabelPolicy;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Protocol\Atproto\AtprotoFeedException;
use AlohaSocial\Core\Protocol\Atproto\AtprotoFeedReader;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelinePage;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineReader;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;

use function array_values;

/**
 * Saved subscriptions and reads for AT Protocol custom feed generators.
 *
 * Subscriptions are persisted per local user and per linked AT identity;
 * reads always run as the resolved identity, so the AppView applies that
 * identity's own blocks and mutes server-side. Labels on returned posts are
 * filtered through the host's `AtprotoModerationPolicy` plus the viewer's
 * `AtprotoViewerLabelPolicy`: `hide` drops the item, `warn` and `ignore`
 * keep it with the resolved verdict attached. Like the timeline and search
 * reads, a labelled item fails closed when no viewer context can be
 * resolved — a custom feed must not serve labels the viewer never judged.
 * The provider's cursor passes through unchanged so pagination stays
 * bounded by the AppView.
 */
final class AtprotoFeedService
{
	public function __construct(
		private readonly ?AtprotoAccountResolver $accounts,
		private readonly ?AtprotoFeedReader $reader,
		private readonly AtprotoFeedSubscriptionRepository $subscriptions,
		private readonly ?AtprotoModerationPolicy $moderation,
		private readonly Clock $clock,
		private readonly ?AtprotoLabelerService $labelers = null,
	) {
	}

	/**
	 * Saves `feedUri` for the resolved identity. The generator must exist on
	 * the AppView at subscribe time: a feed that cannot be resolved is
	 * rejected rather than stored as a dead subscription.
	 *
	 * @throws AtprotoNotConfiguredException when no AppView reader is wired
	 * @throws AtprotoAccountNotConnectedException
	 * @throws ValidationException when `feedUri` is not a generator URI
	 * @throws AtprotoFeedException when the AppView cannot resolve the feed
	 */
	public function subscribe(
		string $localUserId,
		string $feedUri,
		?string $accountDid = null,
		bool $pinned = false,
	): AtprotoFeedSubscription {
		$reader = $this->reader();
		$this->assertGeneratorUri($feedUri);

		$account = $this->account($localUserId, $accountDid);
		$generator = $reader->getFeedGenerator($account, $feedUri);

		$existing = $this->subscriptions->find($localUserId, $account->did, $feedUri);
		$now = Time::toSecondPrecision($this->clock->now());

		$subscription = $existing === null
			? new AtprotoFeedSubscription(
				userId: $localUserId,
				accountDid: $account->did,
				feedUri: $feedUri,
				cid: $generator->cid,
				name: $generator->displayName,
				description: $generator->description,
				avatar: $generator->avatar,
				creatorHandle: $generator->creatorHandle,
				creatorDid: $generator->did,
				pinned: $pinned,
				createdAt: $now,
			)
			: $existing->refreshed(
				cid: $generator->cid,
				name: $generator->displayName,
				description: $generator->description,
				avatar: $generator->avatar,
				creatorHandle: $generator->creatorHandle,
				creatorDid: $generator->did,
				pinned: $existing->pinned || $pinned,
			);

		$this->subscriptions->save($subscription);

		return $subscription;
	}

	/**
	 * Stops keeping the feed. Idempotent: removing a feed that is not
	 * subscribed is a no-op, and a null `accountDid` clears the feed under
	 * every linked identity of the user.
	 *
	 * @throws AtprotoNotConfiguredException
	 * @throws AtprotoAccountNotConnectedException
	 */
	public function unsubscribe(string $localUserId, string $feedUri, ?string $accountDid = null): void
	{
		$this->reader();

		// A null account DID still asserts the user has a linked identity;
		// the delete then clears the feed under every identity of that user.
		$this->account($localUserId, $accountDid);

		if ($accountDid !== null) {
			$accountDid = $this->account($localUserId, $accountDid)->did;
		}

		$this->subscriptions->delete($localUserId, $accountDid, $feedUri);
	}

	/**
	 * The user's saved feeds. With `accountDid` only that identity's
	 * subscriptions are returned; without it every linked identity's rows
	 * are listed so the host can group them.
	 *
	 * @return list<AtprotoFeedSubscription>
	 *
	 * @throws AtprotoNotConfiguredException
	 * @throws AtprotoAccountNotConnectedException when the user has no linked AT identity
	 */
	public function subscriptions(string $localUserId, ?string $accountDid = null): array
	{
		$this->reader();

		// Listing still requires a linked identity: subscriptions only exist
		// for one, and an unlinked viewer gets the same refusal as a read.
		$this->account($localUserId, $accountDid);

		if ($accountDid !== null) {
			$accountDid = $this->account($localUserId, $accountDid)->did;
		}

		return $this->subscriptions->subscriptions($localUserId, $accountDid);
	}

	/**
	 * Resolves one generator without subscribing — the preview a client
	 * shows before saving.
	 *
	 * @throws AtprotoNotConfiguredException
	 * @throws AtprotoAccountNotConnectedException
	 * @throws ValidationException
	 * @throws AtprotoFeedException
	 */
	public function generator(
		string $localUserId,
		string $feedUri,
		?string $accountDid = null,
	): AtprotoFeedGenerator {
		$reader = $this->reader();
		$this->assertGeneratorUri($feedUri);

		$account = $this->account($localUserId, $accountDid);

		return $reader->getFeedGenerator($account, $feedUri);
	}

	/**
	 * The feeds the AppView suggests to the resolved identity.
	 *
	 * @return list<AtprotoFeedGenerator>
	 *
	 * @throws AtprotoNotConfiguredException
	 * @throws AtprotoAccountNotConnectedException
	 * @throws AtprotoFeedException
	 */
	public function suggested(string $localUserId, ?string $accountDid = null): array
	{
		$reader = $this->reader();

		$account = $this->account($localUserId, $accountDid);
		$generators = $reader->getSuggestedFeeds($account);

		$moderation = $this->moderation ?? new AllowAllAtprotoContent();

		return array_values(array_filter(
			$generators,
			static fn (AtprotoFeedGenerator $generator): bool => $moderation->allowsAuthor($generator->did),
		));
	}

	/**
	 * One bounded page of a generator's posts. The AppView cursor passes
	 * through unchanged; posts the host's moderation policy refuses — by
	 * author or by label — are removed from the page, never rewritten.
	 *
	 * @throws AtprotoNotConfiguredException
	 * @throws AtprotoAccountNotConnectedException
	 * @throws ValidationException
	 * @throws AtprotoFeedException
	 */
	public function feed(
		string $localUserId,
		string $feedUri,
		int $limit = AtprotoTimelineReader::DEFAULT_LIMIT,
		?string $cursor = null,
		?string $accountDid = null,
	): AtprotoTimelinePage {
		$reader = $this->reader();
		$this->assertGeneratorUri($feedUri);

		$account = $this->account($localUserId, $accountDid);
		$page = $reader->getFeed($account, $feedUri, $limit, $cursor);

		$moderation = $this->moderation ?? new AllowAllAtprotoContent();
		$labelPolicy = $this->viewerLabelPolicy($localUserId, $account->did);
		$items = [];
		foreach ($page->items as $item) {
			if (!$moderation->allowsAuthor($item->authorDid)) {
				continue;
			}

			$verdict = $this->labelVerdict($item->labels, $item->uri, $item->authorDid, $labelPolicy, $moderation);
			if ($verdict === false) {
				continue;
			}

			if ($verdict instanceof AtprotoLabelVerdict && $verdict->labels !== []) {
				$item = $item->withLabelVerdict($verdict);
			}

			$items[] = $item;
		}

		return new AtprotoTimelinePage($items, $page->cursor);
	}

	/**
	 * The viewer's resolved label policy, or `null` when no viewer context
	 * exists. A `null` policy fails closed for labelled items.
	 */
	private function viewerLabelPolicy(string $localUserId, string $accountDid): ?AtprotoViewerLabelPolicy
	{
		$labelers = $this->labelers;
		if ($labelers === null) {
			return null;
		}

		try {
			return $labelers->viewerPolicy($localUserId, $accountDid);
		} catch (AtprotoAccountNotConnectedException) {
			return null;
		}
	}

	/**
	 * Judges one item's labels for a read.
	 *
	 * @param list<AtprotoLabel> $labels
	 *
	 * @return AtprotoLabelVerdict|false|null the verdict to attach, `false`
	 *         when the item must be hidden, `null` when there is nothing to judge
	 */
	private function labelVerdict(
		array $labels,
		string $subjectUri,
		string $authorDid,
		?AtprotoViewerLabelPolicy $policy,
		AtprotoModerationPolicy $moderation,
	): AtprotoLabelVerdict|false|null {
		if ($labels === []) {
			return null;
		}

		// The host policy is re-checked at read so a labeler blocked after the
		// page was fetched cannot resurface through it.
		foreach ($labels as $label) {
			if (!$moderation->allowsLabel($label)) {
				return false;
			}
		}

		if ($policy === null) {
			// No viewer context: the verdict cannot be computed, so the
			// labelled item fails closed rather than being served unjudged.
			return false;
		}

		$verdict = $policy->verdict($labels, $subjectUri, $authorDid);

		return $verdict->action === AtprotoLabelAction::Hide ? false : $verdict;
	}

	/**
	 * @throws AtprotoNotConfiguredException
	 */
	private function reader(): AtprotoFeedReader
	{
		$reader = $this->reader;
		if ($reader === null) {
			throw new AtprotoNotConfiguredException();
		}

		return $reader;
	}

	/**
	 * @throws ValidationException
	 */
	private function assertGeneratorUri(string $feedUri): void
	{
		if (!AtprotoFeedGenerator::isGeneratorUri($feedUri)) {
			throw new ValidationException(['feed' => 'Expected an app.bsky.feed.generator at:// URI.']);
		}
	}

	/**
	 * @throws AtprotoAccountNotConnectedException
	 */
	private function account(string $localUserId, ?string $accountDid): AtprotoAccount
	{
		$accounts = $this->accounts;
		if ($accountDid !== null) {
			if (!$accounts instanceof AtprotoAccountCollectionResolver) {
				throw new AtprotoAccountNotConnectedException();
			}

			$account = null;
			foreach ($accounts->resolveAll($localUserId) as $candidate) {
				if ($candidate->did === $accountDid) {
					$account = $candidate;
					break;
				}
			}
		} else {
			$account = $accounts?->resolve($localUserId);
		}

		if ($account === null) {
			throw new AtprotoAccountNotConnectedException();
		}

		return $account;
	}
}
