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
use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelAction;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelVerdict;
use AlohaSocial\Core\Domain\Atproto\AtprotoModerationPolicy;
use AlohaSocial\Core\Domain\Atproto\AtprotoViewerLabelPolicy;
use AlohaSocial\Core\Protocol\Atproto\AtprotoActorSearchPage;
use AlohaSocial\Core\Protocol\Atproto\AtprotoActorSearchResult;
use AlohaSocial\Core\Protocol\Atproto\AtprotoSearchException;
use AlohaSocial\Core\Protocol\Atproto\AtprotoSearchReader;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelineItem;
use AlohaSocial\Core\Protocol\Atproto\AtprotoTimelinePage;

/**
 * The viewer-aware post and actor search over the AppView XRPC search
 * endpoints.
 *
 * `AtprotoSearchReader` stays a raw protocol port: it returns what the
 * AppView sent, labels included, for hosts that want unfiltered data. This
 * service is the moderated read path. It resolves the local user's linked AT
 * identity, fetches one bounded page and applies the host
 * `AtprotoModerationPolicy` plus the viewer's `AtprotoViewerLabelPolicy`
 * once per page: `hide` drops the item, `warn` and `ignore` keep it with the
 * resolved verdict attached for the host to serialize.
 *
 * Like the synced reads in `AtprotoSyncService`, a labelled item fails
 * closed when no viewer context can be resolved — no labeler service wired
 * or the viewer has no linked AT identity — because an unjudged label must
 * not reach the host. Unlabelled items are unaffected.
 */
final class AtprotoSearchService
{
	public function __construct(
		private readonly ?AtprotoAccountResolver $accounts,
		private readonly ?AtprotoSearchReader $reader,
		private readonly ?AtprotoModerationPolicy $moderation,
		private readonly ?AtprotoLabelerService $labelers = null,
	) {
	}

	/**
	 * One bounded page of post search results.
	 *
	 * @throws AtprotoNotConfiguredException when no AppView reader is wired
	 * @throws AtprotoAccountNotConnectedException
	 * @throws AtprotoSearchException
	 */
	public function posts(
		string $localUserId,
		string $query,
		int $limit = AtprotoSearchReader::DEFAULT_LIMIT,
		?string $cursor = null,
		string $sort = AtprotoSearchReader::SORT_TOP,
		?string $accountDid = null,
	): AtprotoTimelinePage {
		$reader = $this->reader();
		$account = $this->account($localUserId, $accountDid);
		$page = $reader->searchPosts($account, $query, $limit, $cursor, $sort);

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
	 * One bounded page of actor search results.
	 *
	 * @throws AtprotoNotConfiguredException when no AppView reader is wired
	 * @throws AtprotoAccountNotConnectedException
	 * @throws AtprotoSearchException
	 */
	public function actors(
		string $localUserId,
		string $query,
		int $limit = AtprotoSearchReader::DEFAULT_LIMIT,
		?string $cursor = null,
		?string $accountDid = null,
	): AtprotoActorSearchPage {
		$reader = $this->reader();
		$account = $this->account($localUserId, $accountDid);
		$page = $reader->searchActors($account, $query, $limit, $cursor);

		$moderation = $this->moderation ?? new AllowAllAtprotoContent();
		$labelPolicy = $this->viewerLabelPolicy($localUserId, $account->did);

		$actors = [];
		foreach ($page->actors as $actor) {
			if (!$moderation->allowsAuthor($actor->did)) {
				continue;
			}

			$verdict = $this->labelVerdict($actor->labels, $actor->did, $actor->did, $labelPolicy, $moderation);
			if ($verdict === false) {
				continue;
			}

			if ($verdict instanceof AtprotoLabelVerdict && $verdict->labels !== []) {
				$actor = $actor->withLabelVerdict($verdict);
			}

			$actors[] = $actor;
		}

		return new AtprotoActorSearchPage($actors, $page->cursor);
	}

	/**
	 * @throws AtprotoNotConfiguredException
	 */
	private function reader(): AtprotoSearchReader
	{
		$reader = $this->reader;
		if ($reader === null) {
			throw new AtprotoNotConfiguredException();
		}

		return $reader;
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
	 * @throws AtprotoAccountNotConnectedException
	 */
	private function account(string $localUserId, ?string $accountDid): AtprotoAccount
	{
		$accounts = $this->accounts;
		if ($accounts === null) {
			throw new AtprotoAccountNotConnectedException();
		}

		if ($accountDid !== null) {
			if ($accounts instanceof AtprotoAccountCollectionResolver) {
				$account = null;
				foreach ($accounts->resolveAll($localUserId) as $candidate) {
					if ($candidate->did === $accountDid) {
						$account = $candidate;
						break;
					}
				}
			} else {
				// Same fallback as publication: a plain resolver that answers
				// with the requested DID serves the explicit-account read.
				$resolved = $accounts->resolve($localUserId);
				$account = $resolved?->did === $accountDid ? $resolved : null;
			}
		} else {
			$account = $accounts->resolve($localUserId);
		}

		if ($account === null) {
			throw new AtprotoAccountNotConnectedException();
		}

		return $account;
	}
}
