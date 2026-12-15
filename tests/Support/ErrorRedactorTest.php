<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Support\ErrorRedactor;
use PHPUnit\Framework\TestCase;

final class ErrorRedactorTest extends TestCase
{
	public function testPlainMessagesPassThrough(): void
	{
		self::assertSame('relay unavailable', ErrorRedactor::text('relay unavailable', 200));
	}

	public function testCredentialedUrlsLoseCredentialsQueryAndFragment(): void
	{
		$redacted = ErrorRedactor::text('POST https://user:hunter2@relay.example/ingest?token=abc123#frag failed', 500);

		self::assertStringNotContainsString('hunter2', $redacted);
		self::assertStringNotContainsString('abc123', $redacted);
		self::assertStringNotContainsString('frag', $redacted);
		self::assertStringContainsString('https://relay.example/ingest', $redacted);
	}

	public function testBearerAndKeyShapedSecretsAreReplaced(): void
	{
		$redacted = ErrorRedactor::text(
			'Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.signaturepart access_token=sekrit',
			500,
		);

		self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $redacted);
		self::assertStringNotContainsString('sekrit', $redacted);
		self::assertStringContainsString('[redacted]', $redacted);
	}

	public function testOutputIsBoundedByTheLimit(): void
	{
		self::assertSame(50, mb_strlen(ErrorRedactor::text(str_repeat('x', 500), 50)));
	}
}
