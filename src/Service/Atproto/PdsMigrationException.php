<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Atproto;

use RuntimeException;

/**
 * A failed PDS migration operation that already knows its HTTP answer.
 *
 * The handler turns these into the documented JSON error shape; the service
 * itself has no dependency on the HTTP layer. Step failures inside a
 * checkpointed migration are recorded on the row before this is thrown, so a
 * retry resumes rather than restarting.
 */
final class PdsMigrationException extends RuntimeException
{
	public function __construct(
		public readonly int $status,
		public readonly string $errorCode,
		string $message,
	) {
		parent::__construct($message);
	}

	public static function notFound(): self
	{
		return new self(404, 'migration_not_found', 'The migration does not exist.');
	}

	public static function invalid(string $message): self
	{
		return new self(400, 'invalid_migration_request', $message);
	}

	public static function conflict(string $message): self
	{
		return new self(409, 'migration_conflict', $message);
	}

	public static function unavailable(string $message): self
	{
		return new self(503, 'migration_unavailable', $message);
	}

	public static function upstream(string $message): self
	{
		return new self(502, 'migration_upstream_error', $message);
	}
}
