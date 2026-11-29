<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Timeline;

use RuntimeException;

/**
 * A list member id is neither a known local account nor a remote actor the
 * owner currently follows, so the membership change is refused as a whole.
 */
final class AccountListMemberNotEligibleException extends RuntimeException
{
	public function __construct(
		public readonly string $accountId,
	) {
		parent::__construct('Account list member is not eligible: ' . $accountId);
	}
}
