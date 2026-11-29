<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function mb_strlen;
use function trim;

/**
 * One local user's saved subscription to an AT Protocol feed generator.
 *
 * The subscription is keyed by the local user, the DID of the linked AT
 * identity that saved it and the generator's AT URI: two linked identities
 * on one account keep independent subscriptions, and switching the active
 * identity never leaks another identity's list. The display fields are the
 * snapshot taken when the feed was saved; the AppView stays the authority
 * for the generator's current metadata.
 */
final readonly class AtprotoFeedSubscription
{
	public function __construct(
		public string $userId,
		public string $accountDid,
		public string $feedUri,
		public string $cid,
		public ?string $name,
		public ?string $description,
		public ?string $avatar,
		public ?string $creatorHandle,
		public ?string $creatorDid,
		public bool $pinned,
		public DateTimeImmutable $createdAt,
	) {
		if ($userId === '') {
			throw new InvalidArgumentException('A feed subscription needs a user.');
		}

		if (!AtprotoIdentifiers::isDid($accountDid)) {
			throw new InvalidArgumentException('A feed subscription needs a valid account DID.');
		}

		if (!AtprotoFeedGenerator::isGeneratorUri($feedUri)) {
			throw new InvalidArgumentException('A feed subscription needs a valid generator URI.');
		}

		if ($cid === '' || trim($cid) !== $cid || mb_strlen($cid) > AtprotoFeedGenerator::MAX_CID_LENGTH) {
			throw new InvalidArgumentException('A feed subscription needs a valid generator CID.');
		}

		foreach (['name' => $name, 'description' => $description, 'avatar' => $avatar] as $field => $value) {
			if ($value !== null && mb_strlen($value) > AtprotoFeedGenerator::MAX_TEXT_LENGTH) {
				throw new InvalidArgumentException('A feed subscription ' . $field . ' is too long.');
			}
		}

		if ($creatorHandle !== null && $creatorHandle !== '' && !AtprotoIdentifiers::isHandle($creatorHandle)) {
			throw new InvalidArgumentException('A feed subscription creator handle is invalid.');
		}

		if ($creatorDid !== null && !AtprotoIdentifiers::isDid($creatorDid)) {
			throw new InvalidArgumentException('A feed subscription creator DID is invalid.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'uri' => $this->feedUri,
			'cid' => $this->cid,
			'type' => 'feed',
			'name' => $this->name,
			'description' => $this->description,
			'avatar' => $this->avatar,
			'creator' => $this->creatorHandle,
			'creator_did' => $this->creatorDid,
			'account_did' => $this->accountDid,
			'pinned' => $this->pinned,
			'created_at' => Time::format($this->createdAt),
		];
	}

	/**
	 * Re-subscribing the same generator refreshes the snapshot and the pin
	 * flag without changing the original save time.
	 */
	public function refreshed(
		string $cid,
		?string $name,
		?string $description,
		?string $avatar,
		?string $creatorHandle,
		?string $creatorDid,
		bool $pinned,
	): self {
		return new self(
			userId: $this->userId,
			accountDid: $this->accountDid,
			feedUri: $this->feedUri,
			cid: $cid,
			name: $name,
			description: $description,
			avatar: $avatar,
			creatorHandle: $creatorHandle,
			creatorDid: $creatorDid,
			pinned: $pinned,
			createdAt: $this->createdAt,
		);
	}
}
