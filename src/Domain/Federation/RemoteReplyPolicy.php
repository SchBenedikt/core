<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

use InvalidArgumentException;

use function array_filter;
use function array_values;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_strlen;

use const JSON_THROW_ON_ERROR;

/**
 * The reply clause of a remote object's `interactionPolicy`.
 *
 * GoToSocial and Mastodon 4.5 publish `interactionPolicy.canReply` with an
 * `automaticApproval` list naming who may reply without asking: the public
 * collection, actor ids and the author's `followers`/`following` collections.
 * `manualApproval` names who may reply after the author approves; this core
 * cannot wait for that answer, so only `automaticApproval` grants anything.
 *
 * An object without the clause carries no policy at all (`null` on the post)
 * and stays replyable — the same reading the reference implementation gives
 * an absent key. A clause that is present but names nobody grants nothing:
 * an unrecognized restriction must never widen into permission.
 */
final readonly class RemoteReplyPolicy
{
	public const MAX_ENTRIES = 200;

	public const MAX_ENTRY_LENGTH = 1024;

	/**
	 * @param list<string> $automaticApproval actor ids and collection urls
	 * @param list<string> $manualApproval   actors needing the author's approval
	 */
	public function __construct(
		public array $automaticApproval = [],
		public array $manualApproval = [],
	) {
		foreach (['automaticApproval' => $automaticApproval, 'manualApproval' => $manualApproval] as $name => $entries) {
			if (!array_is_list($entries) || count($entries) > self::MAX_ENTRIES) {
				throw new InvalidArgumentException('A remote reply policy has too many entries.');
			}

			foreach ($entries as $entry) {
				if (!is_string($entry) || $entry === '' || mb_strlen($entry) > self::MAX_ENTRY_LENGTH) {
					throw new InvalidArgumentException('A remote reply policy entry is invalid.');
				}
			}
		}
	}

	/**
	 * Reads the `canReply` clause off a wire object, or null when the object
	 * states no reply policy at all.
	 *
	 * @param array<string, mixed> $object
	 */
	public static function fromObject(array $object): ?self
	{
		$policy = $object['interactionPolicy']['canReply'] ?? null;
		if (!is_array($policy)) {
			return null;
		}

		return new self(
			automaticApproval: self::entries($policy['automaticApproval'] ?? []),
			manualApproval: self::entries($policy['manualApproval'] ?? []),
		);
	}

	/**
	 * @return list<string>
	 */
	private static function entries(mixed $value): array
	{
		if (is_string($value)) {
			$value = [$value];
		}
		if (!is_array($value)) {
			return [];
		}

		$entries = [];
		foreach ($value as $entry) {
			if (is_string($entry) && $entry !== '') {
				$entries[] = $entry;
			}
		}

		return array_values(array_filter($entries, static fn (string $entry): bool => mb_strlen($entry) <= self::MAX_ENTRY_LENGTH));
	}

	/**
	 * @return array{automaticApproval: list<string>, manualApproval: list<string>}|null
	 */
	public function toArray(): array
	{
		return [
			'automaticApproval' => $this->automaticApproval,
			'manualApproval' => $this->manualApproval,
		];
	}

	public function toJson(): string
	{
		return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
	}

	public static function fromJson(?string $json): ?self
	{
		if ($json === null || $json === '') {
			return null;
		}

		$decoded = json_decode($json, true);
		if (!is_array($decoded)) {
			return null;
		}

		return new self(
			automaticApproval: self::entries($decoded['automaticApproval'] ?? []),
			manualApproval: self::entries($decoded['manualApproval'] ?? []),
		);
	}
}
