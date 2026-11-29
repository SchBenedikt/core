<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Tests\Support\ApiContract;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function getenv;

/**
 * Differential API contract fixtures.
 *
 * Every essential capability has a recorded request/response exchange under
 * `tests/Fixtures/api-contract/` so hosts (the standalone server, the
 * Nextcloud app) can diff their own behaviour against the core contract
 * without copying the test-suite internals. Identifiers generated at runtime
 * are normalized to `{{capture}}` tokens and `«gen-N»` placeholders, so the
 * fixtures pin structure and semantics rather than random values.
 *
 * After an intentional contract change regenerate the fixtures with:
 *
 *     ALOHASOCIAL_CONTRACT_UPDATE=1 vendor/bin/phpunit --filter ApiContractFixtureTest
 */
final class ApiContractFixtureTest extends TestCase
{
	/**
	 * @return array<string, array{string}>
	 */
	public static function scenarios(): array
	{
		$names = [];
		foreach (array_keys(ApiContract::scenarios()) as $name) {
			$names[$name] = [$name];
		}

		return $names;
	}

	#[DataProvider('scenarios')]
	public function testScenarioMatchesTheRecordedContract(string $scenario): void
	{
		$actual = ApiContract::run($scenario);

		if (getenv(ApiContract::UPDATE_ENV) === '1') {
			ApiContract::write($scenario, $actual);
			self::markTestSkipped('Contract fixture regenerated.');
		}

		self::assertSame(
			ApiContract::fixture($scenario),
			$actual,
			'Contract drift in scenario "' . $scenario . '". If the change is '
			. 'intentional, regenerate with ' . ApiContract::UPDATE_ENV . '=1.',
		);
	}
}
