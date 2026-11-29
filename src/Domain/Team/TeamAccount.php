<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Team;

use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function filter_var;
use function in_array;
use function mb_strlen;
use function parse_url;
use function trim;

use const FILTER_VALIDATE_URL;
use const PHP_URL_SCHEME;

/**
 * A shared actor identity members may publish as.
 *
 * The core does not own accounts or groups: the host decides which of its
 * groups become team accounts and supplies the id. What the core owns is the
 * membership, the role and the audit trail around delegated publishing, so a
 * host can answer "may this user post as this team right now" without
 * re-implementing the rule.
 *
 * The profile fields are the public projection a host may publish for the
 * team actor; like {@see \AlohaSocial\Core\Domain\Federation\LocalActorProfile}
 * they carry no HTML and no credentials.
 */
final readonly class TeamAccount
{
	public const MAX_ID_LENGTH = 255;

	public const MAX_NAME_LENGTH = 255;

	public const MAX_SUMMARY_LENGTH = 5000;

	public const MAX_URL_LENGTH = 512;

	public function __construct(
		public string $id,
		public string $displayName,
		public string $summary,
		public ?string $avatarUrl,
		public ?string $headerUrl,
		public DateTimeImmutable $createdAt,
	) {
		if (trim($id) === '' || mb_strlen($id) > self::MAX_ID_LENGTH) {
			throw new InvalidArgumentException('A team account needs a bounded id.');
		}

		if (trim($displayName) === '' || mb_strlen($displayName) > self::MAX_NAME_LENGTH) {
			throw new InvalidArgumentException('A team account needs a bounded display name.');
		}

		if (mb_strlen($summary) > self::MAX_SUMMARY_LENGTH) {
			throw new InvalidArgumentException('A team account summary is too long.');
		}

		$this->assertUrl($avatarUrl);
		$this->assertUrl($headerUrl);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'display_name' => $this->displayName,
			'summary' => $this->summary,
			'avatar' => $this->avatarUrl,
			'header' => $this->headerUrl,
			'created_at' => Time::format($this->createdAt),
		];
	}

	private function assertUrl(?string $url): void
	{
		if ($url === null) {
			return;
		}

		if (mb_strlen($url) > self::MAX_URL_LENGTH
			|| filter_var($url, FILTER_VALIDATE_URL) === false
			|| !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
		) {
			throw new InvalidArgumentException('A team account URL must be a bounded http(s) URL.');
		}
	}
}
