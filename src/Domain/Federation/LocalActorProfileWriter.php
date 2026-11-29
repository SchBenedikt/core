<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Federation;

/**
 * Host-owned write side of the public local profile projection.
 *
 * {@see LocalActorProfileProvider} only reads the projection the host chose
 * to publish. Hosts that accept profile edits — for example through the
 * Mastodon `update_credentials` compatibility route — implement this port
 * over the same store so the next read sees the saved values. The core
 * validates the {@see LocalActorProfile} shape before calling; the host
 * remains responsible for authorization, persistence and any private
 * metadata the projection does not carry.
 */
interface LocalActorProfileWriter
{
	/**
	 * Persists the public projection for its `userId`.
	 *
	 * Implementations replace the stored profile wholesale; callers always
	 * pass a complete {@see LocalActorProfile}, never a partial patch.
	 */
	public function save(LocalActorProfile $profile): void;
}
