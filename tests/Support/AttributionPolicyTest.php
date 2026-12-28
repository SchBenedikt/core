<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tools/attribution-policy.php';

final class AttributionPolicyTest extends TestCase
{
	public function testOnlyTheRequiredJunieCoauthorTrailerIsAllowed(): void
	{
		self::assertTrue(isAllowedJunieCoauthor('Co-authored-by: Junie <junie@jetbrains.com>'));

		foreach ([
			'Co-authored-by: Junie <junie@example.com>',
			'Co-authored-by: Cursor <cursor@example.com>',
			'Tool: Junie <junie@jetbrains.com>',
			'Prose mentioning Co-authored-by: Junie <junie@jetbrains.com> is not a trailer.',
		] as $attribution) {
			self::assertFalse(isAllowedJunieCoauthor($attribution), $attribution);
		}

		$terms = ['co-author', 'co-authored-by', 'cursor'];
		self::assertSame($terms, attributionTermsForMessage($terms, false));
		self::assertSame(['co-authored-by', 'cursor'], attributionTermsForMessage($terms, true));
	}
}