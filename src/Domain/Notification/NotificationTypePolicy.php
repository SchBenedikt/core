<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Notification;

/**
 * Host-provided decision whether a notification of a given type may be
 * recorded for a recipient.
 *
 * A refusal suppresses the notification entirely — no row, no event and no
 * push — matching a per-type mute in the host's settings. Sender-category
 * review is a separate concern handled by {@see NotificationPolicyService}.
 */
interface NotificationTypePolicy
{
	public function allows(string $recipientId, NotificationType $type): bool;
}
