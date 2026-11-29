<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Atproto;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountCollectionResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoIdentifiers;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelAction;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelPreference;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerSubscription;
use AlohaSocial\Core\Domain\Atproto\AtprotoViewerLabelPolicy;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use InvalidArgumentException;

/**
 * Per-viewer AT Protocol labeler subscriptions and label preferences.
 *
 * Every write acts as one linked AT identity, exactly like feed
 * subscriptions: the local user plus the identity DID scope each row, so
 * identities on one account never share trust settings. Reads resolve the
 * effective {@see AtprotoViewerLabelPolicy} once per page; the policy itself
 * is pure and lives in the domain.
 */
final class AtprotoLabelerService
{
	public function __construct(
		private readonly ?AtprotoAccountResolver $accounts,
		private readonly AtprotoLabelerRepository $labelers,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Subscribes the resolved identity to one labeler. Idempotent: a repeated
	 * subscribe keeps the original save time.
	 *
	 * @throws AtprotoAccountNotConnectedException
	 */
	public function subscribe(
		string $localUserId,
		string $labelerDid,
		?string $accountDid = null,
	): AtprotoLabelerSubscription {
		$account = $this->account($localUserId, $accountDid);
		$this->assertDid($labelerDid, 'labeler_did');

		$existing = $this->labelers->findSubscription($localUserId, $account->did, $labelerDid);
		$subscription = $existing ?? new AtprotoLabelerSubscription(
			userId: $localUserId,
			accountDid: $account->did,
			labelerDid: $labelerDid,
			createdAt: Time::toSecondPrecision($this->clock->now()),
		);

		$this->labelers->saveSubscription($subscription);

		return $subscription;
	}

	/**
	 * Removes the subscription. Idempotent, and a null `accountDid` clears
	 * the labeler under every linked identity of the user.
	 *
	 * @throws AtprotoAccountNotConnectedException
	 */
	public function unsubscribe(string $localUserId, string $labelerDid, ?string $accountDid = null): void
	{
		// A null account DID still asserts the user has a linked identity;
		// the delete then clears the labeler under every identity of that user.
		$this->account($localUserId, $accountDid);

		if ($accountDid !== null) {
			$accountDid = $this->account($localUserId, $accountDid)->did;
		}

		$this->labelers->deleteSubscription($localUserId, $accountDid, $labelerDid);
	}

	/**
	 * The identity's subscribed labelers.
	 *
	 * @return list<AtprotoLabelerSubscription>
	 *
	 * @throws AtprotoAccountNotConnectedException
	 */
	public function subscriptions(string $localUserId, ?string $accountDid = null): array
	{
		$account = $this->account($localUserId, $accountDid);

		return $this->labelers->subscriptions($localUserId, $account->did);
	}

	/**
	 * Sets or replaces the action for one label value (`*` is the wildcard).
	 *
	 * @throws AtprotoAccountNotConnectedException
	 * @throws ValidationException
	 */
	public function setPreference(
		string $localUserId,
		string $labelValue,
		string $action,
		?string $accountDid = null,
	): AtprotoLabelPreference {
		$account = $this->account($localUserId, $accountDid);

		try {
			$resolved = AtprotoLabelAction::from($action);
			$preference = new AtprotoLabelPreference(
				userId: $localUserId,
				accountDid: $account->did,
				labelValue: $labelValue,
				action: $resolved,
				updatedAt: Time::toSecondPrecision($this->clock->now()),
			);
		} catch (InvalidArgumentException | \ValueError $exception) {
			throw new ValidationException(['preference' => $exception->getMessage()]);
		}

		$this->labelers->savePreference($preference);

		return $preference;
	}

	/**
	 * Removes one label preference. Idempotent.
	 *
	 * @throws AtprotoAccountNotConnectedException
	 */
	public function removePreference(string $localUserId, string $labelValue, ?string $accountDid = null): void
	{
		$this->account($localUserId, $accountDid);

		if ($accountDid !== null) {
			$accountDid = $this->account($localUserId, $accountDid)->did;
		}

		$this->labelers->deletePreference($localUserId, $accountDid, $labelValue);
	}

	/**
	 * The identity's label preferences.
	 *
	 * @return list<AtprotoLabelPreference>
	 *
	 * @throws AtprotoAccountNotConnectedException
	 */
	public function preferences(string $localUserId, ?string $accountDid = null): array
	{
		$account = $this->account($localUserId, $accountDid);

		return $this->labelers->preferences($localUserId, $account->did);
	}

	/**
	 * The resolved viewer policy for one linked identity, loaded once so a
	 * read page does not query storage per item.
	 *
	 * @throws AtprotoAccountNotConnectedException
	 */
	public function viewerPolicy(string $localUserId, ?string $accountDid = null): AtprotoViewerLabelPolicy
	{
		$account = $this->account($localUserId, $accountDid);

		$labelerDids = [];
		foreach ($this->labelers->subscriptions($localUserId, $account->did) as $subscription) {
			$labelerDids[$subscription->labelerDid] = true;
		}

		$preferences = [];
		foreach ($this->labelers->preferences($localUserId, $account->did) as $preference) {
			$preferences[$preference->labelValue] = $preference->action;
		}

		return new AtprotoViewerLabelPolicy($labelerDids, $preferences, Time::toSecondPrecision($this->clock->now()));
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
				// A single-identity resolver can still prove the DID belongs to
				// the user: it is the identity `resolve` returns.
				$candidate = $accounts->resolve($localUserId);
				$account = $candidate !== null && $candidate->did === $accountDid ? $candidate : null;
			}
		} else {
			$account = $accounts->resolve($localUserId);
		}

		if ($account === null) {
			throw new AtprotoAccountNotConnectedException();
		}

		return $account;
	}

	/**
	 * @throws ValidationException
	 */
	private function assertDid(string $did, string $field): void
	{
		if (!AtprotoIdentifiers::isDid($did)) {
			throw new ValidationException([$field => 'Expected a valid did: identifier.']);
		}
	}
}
