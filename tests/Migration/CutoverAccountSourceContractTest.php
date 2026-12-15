<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Migration;

use AlohaSocial\Core\Migration\CutoverAccountSource;
use AlohaSocial\Core\Tests\Support\InMemoryCutoverAccountSource;

final class CutoverAccountSourceContractTest extends CutoverAccountSourceContractTestCase
{
	protected function source(): CutoverAccountSource
	{
		$base = rtrim($this->instanceUrl(), '/');

		return new InMemoryCutoverAccountSource([
			[
				'legacy_user_id' => 'alice',
				'local_user_id' => 'alice',
				'actor_url' => $base . '/@alice',
				'key_id' => $base . '/@alice#main-key',
			],
			[
				'legacy_user_id' => 'bob',
				'local_user_id' => 'bob',
				'actor_url' => $base . '/@bob',
				'key_id' => $base . '/@bob#main-key',
			],
		]);
	}

	protected function instanceUrl(): string
	{
		return 'https://social.example';
	}
}
