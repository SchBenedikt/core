<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoAccountCollectionResolver;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabel;
use AlohaSocial\Core\Domain\Atproto\AtprotoLabelAction;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoLabelerRepository;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoLabelerService;
use AlohaSocial\Core\Service\ValidationException;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Per-viewer labeler trust: subscriptions and preferences stay scoped to one
 * linked AT identity, and the resolved viewer policy only honours subscribed
 * labelers, unexpired in-scope labels and explicit negations.
 */
final class AtprotoLabelerServiceTest extends TestCase
{
	private const LABELER = 'did:plc:labeler';

	private const OTHER_LABELER = 'did:plc:other-labeler';

	private const DID = 'did:plc:alice';

	private const SECOND_DID = 'did:plc:alice2';

	private const AUTHOR = 'did:plc:bob';

	private const URI = 'at://did:plc:bob/app.bsky.feed.post/abc';

	private FrozenClock $clock;

	private InMemoryAtprotoLabelerRepository $labelers;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->labelers = new InMemoryAtprotoLabelerRepository();
	}

	public function testSubscribeListAndUnsubscribe(): void
	{
		$service = $this->service();

		$subscription = $service->subscribe('alice', self::LABELER);
		self::assertSame(self::DID, $subscription->accountDid);
		self::assertSame(self::LABELER, $subscription->labelerDid);

		// Idempotent: a repeated subscribe keeps the original save time.
		$again = $service->subscribe('alice', self::LABELER);
		self::assertSame(Time::format($subscription->createdAt), Time::format($again->createdAt));

		$list = $service->subscriptions('alice');
		self::assertCount(1, $list);
		self::assertSame(self::LABELER, $list[0]->labelerDid);

		$service->unsubscribe('alice', self::LABELER);
		self::assertSame([], $service->subscriptions('alice'));

		// Unsubscribing an unknown labeler is a no-op.
		$service->unsubscribe('alice', self::OTHER_LABELER);
	}

	public function testSubscriptionsAreScopedPerUserAndIdentity(): void
	{
		$service = $this->service($this->twoIdentities());

		$service->subscribe('alice', self::LABELER);
		$service->subscribe('alice', self::OTHER_LABELER, accountDid: self::SECOND_DID);
		$service->subscribe('bob', self::OTHER_LABELER);

		$first = $service->subscriptions('alice');
		self::assertSame([self::LABELER], array_map(static fn ($s): string => $s->labelerDid, $first));

		$second = $service->subscriptions('alice', self::SECOND_DID);
		self::assertSame([self::OTHER_LABELER], array_map(static fn ($s): string => $s->labelerDid, $second));

		// Without an identity the delete clears the labeler under every identity.
		$service->unsubscribe('alice', self::OTHER_LABELER);
		self::assertSame([], $service->subscriptions('alice', self::SECOND_DID));
		self::assertCount(1, $service->subscriptions('alice'));
		self::assertCount(1, $service->subscriptions('bob'));
	}

	public function testAnUnlinkedUserCannotManageLabelers(): void
	{
		$this->expectException(AtprotoAccountNotConnectedException::class);

		$this->service()->subscriptions('mallory');
	}

	public function testAnInvalidLabelerDidIsRejected(): void
	{
		$this->expectException(ValidationException::class);

		$this->service()->subscribe('alice', 'not-a-did');
	}

	public function testPreferencesRoundTripAndValidate(): void
	{
		$service = $this->service();

		$preference = $service->setPreference('alice', 'spam', 'hide');
		self::assertSame('spam', $preference->labelValue);
		self::assertSame(AtprotoLabelAction::Hide, $preference->action);

		// The wildcard is a valid label value.
		$service->setPreference('alice', '*', 'warn');
		$labels = array_map(
			static fn ($p): string => $p->labelValue,
			$service->preferences('alice'),
		);
		sort($labels);
		self::assertSame(['*', 'spam'], $labels);

		$service->removePreference('alice', 'spam');
		self::assertSame(['*'], array_map(
			static fn ($p): string => $p->labelValue,
			$service->preferences('alice'),
		));

		$this->expectException(ValidationException::class);
		$service->setPreference('alice', 'spam', 'destroy');
	}

	public function testTheViewerPolicyOnlyHonoursSubscribedLabelers(): void
	{
		$service = $this->service();
		$service->subscribe('alice', self::LABELER);
		$policy = $service->viewerPolicy('alice');

		$labelled = [new AtprotoLabel('spam', self::LABELER)];
		$verdict = $policy->verdict($labelled, self::URI, self::AUTHOR);
		self::assertSame(AtprotoLabelAction::Warn, $verdict->action);
		self::assertCount(1, $verdict->labels);

		// A labeler the viewer did not subscribe to produces no verdict.
		$unsubscribed = $policy->verdict([new AtprotoLabel('spam', self::OTHER_LABELER)], self::URI, self::AUTHOR);
		self::assertSame(AtprotoLabelAction::Ignore, $unsubscribed->action);
		self::assertSame([], $unsubscribed->labels);

		// Another user's subscription does not leak into alice's policy.
		$service->subscribe('bob', self::OTHER_LABELER);
		self::assertSame(AtprotoLabelAction::Ignore, $policy->verdict(
			[new AtprotoLabel('spam', self::OTHER_LABELER)],
			self::URI,
			self::AUTHOR,
		)->action);
	}

	public function testExpiredLabelsAndOutOfScopeSubjectsAreIgnored(): void
	{
		$service = $this->service();
		$service->subscribe('alice', self::LABELER);
		$policy = $service->viewerPolicy('alice');

		$expired = new AtprotoLabel('spam', self::LABELER, expiresAt: new DateTimeImmutable('2026-11-11T09:00:00Z'));
		$verdict = $policy->verdict([$expired], self::URI, self::AUTHOR);
		self::assertSame(AtprotoLabelAction::Ignore, $verdict->action);

		$elsewhere = new AtprotoLabel('spam', self::LABELER, subject: 'at://did:plc:bob/app.bsky.feed.post/other');
		$verdict = $policy->verdict([$elsewhere], self::URI, self::AUTHOR);
		self::assertSame(AtprotoLabelAction::Ignore, $verdict->action);

		// An account-scoped label applies to every record of that author.
		$account = new AtprotoLabel('spam', self::LABELER, subject: self::AUTHOR);
		$verdict = $policy->verdict([$account], self::URI, self::AUTHOR);
		self::assertSame(AtprotoLabelAction::Warn, $verdict->action);

		$otherAuthor = $policy->verdict([$account], self::URI, 'did:plc:carol');
		self::assertSame(AtprotoLabelAction::Ignore, $otherAuthor->action);
	}

	public function testNegationsAndPreferencesResolveTheAction(): void
	{
		$service = $this->service();
		$service->subscribe('alice', self::LABELER);

		// A negation from the same labeler cancels the positive label.
		$negated = [
			new AtprotoLabel('spam', self::LABELER),
			new AtprotoLabel('spam', self::LABELER, negated: true),
		];
		$policy = $service->viewerPolicy('alice');
		$verdict = $policy->verdict($negated, self::URI, self::AUTHOR);
		self::assertSame(AtprotoLabelAction::Ignore, $verdict->action);
		self::assertSame([], $verdict->labels);

		// A negation for a different subject does not cancel.
		$scoped = [
			new AtprotoLabel('spam', self::LABELER),
			new AtprotoLabel('spam', self::LABELER, negated: true, subject: 'at://did:plc:bob/app.bsky.feed.post/other'),
		];
		$verdict = $policy->verdict($scoped, self::URI, self::AUTHOR);
		self::assertSame(AtprotoLabelAction::Warn, $verdict->action);

		// A concrete preference beats the wildcard; the strictest action wins.
		$service->setPreference('alice', '*', 'ignore');
		$service->setPreference('alice', 'spam', 'hide');
		$policy = $service->viewerPolicy('alice');
		$verdict = $policy->verdict([new AtprotoLabel('spam', self::LABELER)], self::URI, self::AUTHOR);
		self::assertSame(AtprotoLabelAction::Hide, $verdict->action);

		// An unlisted label falls back to the wildcard.
		$verdict = $policy->verdict([new AtprotoLabel('gore', self::LABELER)], self::URI, self::AUTHOR);
		self::assertSame(AtprotoLabelAction::Ignore, $verdict->action);

		// Two surviving labels take the strictest preference.
		$service->setPreference('alice', 'gore', 'warn');
		$policy = $service->viewerPolicy('alice');
		$verdict = $policy->verdict(
			[new AtprotoLabel('spam', self::LABELER), new AtprotoLabel('gore', self::LABELER)],
			self::URI,
			self::AUTHOR,
		);
		self::assertSame(AtprotoLabelAction::Hide, $verdict->action);
		self::assertCount(2, $verdict->labels);
	}

	private function service(?AtprotoAccountCollectionResolver $accounts = null): AtprotoLabelerService
	{
		$accounts ??= new InMemoryAtprotoAccountResolver([
			'alice' => new AtprotoAccount(self::DID, 'alice.test', 'https://pds.example', 'token'),
			'bob' => new AtprotoAccount('did:plc:bob-viewer', 'bob.test', 'https://pds.example', 'token'),
		]);

		return new AtprotoLabelerService($accounts, $this->labelers, $this->clock);
	}

	private function twoIdentities(): AtprotoAccountCollectionResolver
	{
		$first = new AtprotoAccount(self::DID, 'alice.test', 'https://pds.example', 'token');
		$second = new AtprotoAccount(self::SECOND_DID, 'alice-two.test', 'https://pds2.example', 'token2');

		return new class($first, $second) implements AtprotoAccountCollectionResolver {
			public function __construct(private readonly AtprotoAccount $first, private readonly AtprotoAccount $second) {}

			public function resolve(string $localUserId): ?AtprotoAccount
			{
				return $this->first;
			}

			public function resolveAll(string $localUserId): array
			{
				return [$this->first, $this->second];
			}
		};
	}
}
