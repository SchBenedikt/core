<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain;

use AlohaSocial\Core\Domain\Atproto\AtprotoLabelAction;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelPreference;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelerSubscription;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The contract both labeler trust repositories must satisfy: rows are
 * owner-scoped, keyed by the linked identity's DID, subscriptions list
 * newest-first and preferences list concrete values before the wildcard.
 */
abstract class AtprotoLabelerRepositoryTestCase extends TestCase
{
	abstract protected function repository(): AtprotoLabelerRepository;

	public function testSubscriptionsAreScopedAndOrdered(): void
	{
		$repository = $this->repository();
		$repository->saveSubscription($this->subscription('alice', 'did:plc:a1', 'did:plc:l1', '2026-11-11T10:00:00Z'));
		$repository->saveSubscription($this->subscription('alice', 'did:plc:a1', 'did:plc:l2', '2026-11-11T10:02:00Z'));
		$repository->saveSubscription($this->subscription('alice', 'did:plc:a2', 'did:plc:l3', '2026-11-11T10:01:00Z'));
		$repository->saveSubscription($this->subscription('bob', 'did:plc:b1', 'did:plc:l4', '2026-11-11T10:03:00Z'));

		$all = $repository->subscriptions('alice');
		self::assertSame(
			['did:plc:l2', 'did:plc:l3', 'did:plc:l1'],
			array_map(static fn (AtprotoLabelerSubscription $s): string => $s->labelerDid, $all),
		);

		$first = $repository->subscriptions('alice', 'did:plc:a1');
		self::assertSame(
			['did:plc:l2', 'did:plc:l1'],
			array_map(static fn (AtprotoLabelerSubscription $s): string => $s->labelerDid, $first),
		);

		self::assertCount(1, $repository->subscriptions('bob'));
		self::assertSame([], $repository->subscriptions('carol'));
	}

	public function testSubscriptionFindSaveAndDeleteRoundTrip(): void
	{
		$repository = $this->repository();

		self::assertNull($repository->findSubscription('alice', 'did:plc:a1', 'did:plc:l1'));

		$repository->saveSubscription($this->subscription('alice', 'did:plc:a1', 'did:plc:l1', '2026-11-11T10:00:00Z'));
		$found = $repository->findSubscription('alice', 'did:plc:a1', 'did:plc:l1');
		self::assertNotNull($found);
		self::assertSame('2026-11-11T10:00:00Z', Time::format($found->createdAt));

		// Saving again refreshes the row but keeps the identity key.
		$repository->saveSubscription($this->subscription('alice', 'did:plc:a1', 'did:plc:l1', '2026-11-11T11:00:00Z'));
		$updated = $repository->findSubscription('alice', 'did:plc:a1', 'did:plc:l1');
		self::assertNotNull($updated);
		self::assertSame('2026-11-11T11:00:00Z', Time::format($updated->createdAt));

		$repository->deleteSubscription('alice', 'did:plc:a1', 'did:plc:l1');
		self::assertNull($repository->findSubscription('alice', 'did:plc:a1', 'did:plc:l1'));
	}

	public function testDeleteWithoutAnIdentityClearsEveryLinkedIdentity(): void
	{
		$repository = $this->repository();
		$repository->saveSubscription($this->subscription('alice', 'did:plc:a1', 'did:plc:l1', '2026-11-11T10:00:00Z'));
		$repository->saveSubscription($this->subscription('alice', 'did:plc:a2', 'did:plc:l1', '2026-11-11T10:01:00Z'));

		$repository->deleteSubscription('alice', 'did:plc:a1', 'did:plc:l1');
		self::assertNull($repository->findSubscription('alice', 'did:plc:a1', 'did:plc:l1'));
		self::assertNotNull($repository->findSubscription('alice', 'did:plc:a2', 'did:plc:l1'));

		$repository->deleteSubscription('alice', null, 'did:plc:l1');
		self::assertSame([], $repository->subscriptions('alice'));
	}

	public function testPreferencesListConcreteValuesBeforeTheWildcard(): void
	{
		$repository = $this->repository();
		$repository->savePreference($this->preference('alice', 'did:plc:a1', '*', AtprotoLabelAction::Warn, '2026-11-11T10:00:00Z'));
		$repository->savePreference($this->preference('alice', 'did:plc:a1', 'spam', AtprotoLabelAction::Hide, '2026-11-11T10:02:00Z'));
		$repository->savePreference($this->preference('alice', 'did:plc:a1', 'gore', AtprotoLabelAction::Ignore, '2026-11-11T10:01:00Z'));
		$repository->savePreference($this->preference('alice', 'did:plc:a2', 'spam', AtprotoLabelAction::Hide, '2026-11-11T10:03:00Z'));
		$repository->savePreference($this->preference('bob', 'did:plc:b1', 'spam', AtprotoLabelAction::Hide, '2026-11-11T10:04:00Z'));

		$preferences = $repository->preferences('alice', 'did:plc:a1');
		self::assertSame(
			['spam', 'gore', '*'],
			array_map(static fn (AtprotoLabelPreference $p): string => $p->labelValue, $preferences),
		);
		self::assertSame(AtprotoLabelAction::Hide, $preferences[0]->action);

		$second = $repository->preferences('alice', 'did:plc:a2');
		self::assertSame(
			['spam'],
			array_map(static fn (AtprotoLabelPreference $p): string => $p->labelValue, $second),
		);
		self::assertCount(1, $repository->preferences('bob'));
	}

	public function testPreferenceFindSaveAndDeleteRoundTrip(): void
	{
		$repository = $this->repository();

		self::assertNull($repository->findPreference('alice', 'did:plc:a1', 'spam'));

		$repository->savePreference($this->preference('alice', 'did:plc:a1', 'spam', AtprotoLabelAction::Warn, '2026-11-11T10:00:00Z'));
		$found = $repository->findPreference('alice', 'did:plc:a1', 'spam');
		self::assertNotNull($found);
		self::assertSame(AtprotoLabelAction::Warn, $found->action);

		$repository->savePreference($this->preference('alice', 'did:plc:a1', 'spam', AtprotoLabelAction::Hide, '2026-11-11T11:00:00Z'));
		$updated = $repository->findPreference('alice', 'did:plc:a1', 'spam');
		self::assertNotNull($updated);
		self::assertSame(AtprotoLabelAction::Hide, $updated->action);
		self::assertSame('2026-11-11T11:00:00Z', Time::format($updated->updatedAt));

		$repository->deletePreference('alice', 'did:plc:a1', 'spam');
		self::assertNull($repository->findPreference('alice', 'did:plc:a1', 'spam'));
	}

	public function testDeletePreferenceWithoutAnIdentityClearsEveryLinkedIdentity(): void
	{
		$repository = $this->repository();
		$repository->savePreference($this->preference('alice', 'did:plc:a1', 'spam', AtprotoLabelAction::Warn, '2026-11-11T10:00:00Z'));
		$repository->savePreference($this->preference('alice', 'did:plc:a2', 'spam', AtprotoLabelAction::Warn, '2026-11-11T10:01:00Z'));

		$repository->deletePreference('alice', 'did:plc:a1', 'spam');
		self::assertNull($repository->findPreference('alice', 'did:plc:a1', 'spam'));
		self::assertNotNull($repository->findPreference('alice', 'did:plc:a2', 'spam'));

		$repository->deletePreference('alice', null, 'spam');
		self::assertSame([], $repository->preferences('alice'));
	}

	private function subscription(
		string $userId,
		string $accountDid,
		string $labelerDid,
		string $createdAt,
	): AtprotoLabelerSubscription {
		return new AtprotoLabelerSubscription(
			userId: $userId,
			accountDid: $accountDid,
			labelerDid: $labelerDid,
			createdAt: Time::parse($createdAt),
		);
	}

	private function preference(
		string $userId,
		string $accountDid,
		string $labelValue,
		AtprotoLabelAction $action,
		string $updatedAt,
	): AtprotoLabelPreference {
		return new AtprotoLabelPreference(
			userId: $userId,
			accountDid: $accountDid,
			labelValue: $labelValue,
			action: $action,
			updatedAt: Time::parse($updatedAt),
		);
	}
}
