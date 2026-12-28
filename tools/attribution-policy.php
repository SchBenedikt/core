<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The repository requires this exact co-author trailer for Junie-authored
 * commits; all other AI/tool attribution remains rejected by the history guard.
 */
function isAllowedJunieCoauthor(string $line): bool
{
	return preg_match('/^\s*Co-authored-by:\s*Junie <junie@jetbrains\.com>\s*$/i', $line) === 1;
}

/**
 * @param list<string> $terms
 *
 * @return list<string>
 */
function attributionTermsForMessage(array $terms, bool $hasAllowedJunieCoauthor): array
{
	if (!$hasAllowedJunieCoauthor) {
		return $terms;
	}

	return array_values(array_filter($terms, static fn (string $term): bool => $term !== 'co-author'));
}