<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Notification;

/**
 * The default policy: every notification type is recorded.
 *
 * A host that exposes per-type notification toggles supplies its own policy
 * instead.
 */
final class AcceptAllNotificationTypes implements NotificationTypePolicy
{
	public function allows(string $recipientId, NotificationType $type): bool
	{
		return true;
	}
}
