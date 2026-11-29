<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use JsonException;
use RuntimeException;

use function array_key_exists;
use function array_map;
use function array_merge;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_replace_callback;
use function str_replace;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Differential API contract fixtures.
 *
 * Hosts (the standalone server, the Nextcloud app) expose the same route
 * contract through different transports and auth. To let them diff behaviour
 * without copying this repository's tests, the core records canonical
 * request/response exchanges for the essential capabilities as JSON fixtures
 * under `tests/Fixtures/api-contract/`.
 *
 * Each scenario file holds an ordered list of exchanges against one freshly
 * seeded in-memory application. Steps may reference values captured from
 * earlier responses with `{{name}}` tokens; the recorder substitutes the live
 * value before dispatch and writes the token back into the fixture, so the
 * committed file is identifier-agnostic. Any remaining generated id (a
 * 24-char hex token) is rewritten to a deterministic `«gen-N»` placeholder in
 * order of first appearance, which keeps fixtures stable across runs while
 * still pinning structure, ordering and cross-references.
 *
 * Regenerate after an intentional contract change with:
 *
 *     ALOHASOCIAL_CONTRACT_UPDATE=1 vendor/bin/phpunit --filter ApiContractFixtureTest
 */
final class ApiContract
{
	public const UPDATE_ENV = 'ALOHASOCIAL_CONTRACT_UPDATE';

	private const FIXTURE_DIR = __DIR__ . '/../Fixtures/api-contract';

	/**
	 * The canonical fixture graph: three local actors on a frozen clock and
	 * a fixed instance URL, so every run of a scenario is identical apart
	 * from generated identifiers.
	 *
	 * @param array<string, mixed> $overrides extra `Application::inMemory()`
	 *        named arguments (for example a seeded remote post repository);
	 *        they replace the defaults of the same name
	 */
	public static function application(array $overrides = []): Application
	{
		$params = array_merge([
			// A mutable clock advanced once per exchange keeps every created
			// entity on a distinct, deterministic timestamp: with a frozen
			// clock all posts share one instant and list ordering would fall
			// back to random ids.
			'clock' => new MutableClock('2026-11-11T10:00:00Z'),
			'config' => new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					'instance.name' => 'Aloha Social',
					// The Nextcloud-compatible aliases live on the Mastodon
					// surface; the contract covers them, so the canonical app
					// enables it.
					'mastodon.api' => 'true',
					'recommendations.enabled' => 'true',
				],
			]),
			'localActors' => new InMemoryActorDirectory(['alice', 'bob', 'carol']),
		], $overrides);

		return Application::inMemory(...$params);
	}

	/**
	 * Fixture file name (without `.json`) => scenario definition.
	 *
	 * @return array<string, array{steps: list<array<string, mixed>>, app?: callable(): Application}>
	 */
	public static function scenarios(): array
	{
		return ApiContract\Scenarios::all();
	}

	/**
	 * Run one scenario and return the normalized exchanges.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function run(string $scenario, ?Application $application = null): array
	{
		$definition = self::scenarios()[$scenario]
			?? throw new RuntimeException('Unknown contract scenario: ' . $scenario);

		$bindings = [];
		$generated = [];
		$exchanges = [];
		$clock = null;
		if ($application === null) {
			$overrides = isset($definition['app']) ? ($definition['app'])() : [];
			$clock = $overrides['clock'] ?? new MutableClock('2026-11-11T10:00:00Z');
			$app = self::application($overrides + ['clock' => $clock]);
		} else {
			$app = $application;
		}

		foreach ($definition['steps'] as $step) {
			$exchanges[] = self::exchange($app, $step, $bindings, $generated);
			if ($clock instanceof MutableClock) {
				$clock->advance(1);
			}
		}

		return $exchanges;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function fixture(string $scenario): array
	{
		$path = self::fixturePath($scenario);
		$raw = file_get_contents($path);
		if ($raw === false) {
			throw new RuntimeException('Missing contract fixture: ' . $path);
		}

		$decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($decoded) || !isset($decoded['exchanges']) || !is_array($decoded['exchanges'])) {
			throw new RuntimeException('Malformed contract fixture: ' . $path);
		}

		/** @var list<array<string, mixed>> $exchanges */
		$exchanges = $decoded['exchanges'];

		return $exchanges;
	}

	/**
	 * @param list<array<string, mixed>> $exchanges
	 */
	public static function write(string $scenario, array $exchanges): void
	{
		$path = self::fixturePath($scenario);
		$encoded = json_encode(
			[
				'scenario' => $scenario,
				'exchanges' => $exchanges,
			],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
		) . "\n";

		if (file_put_contents($path, $encoded) === false) {
			throw new RuntimeException('Cannot write contract fixture: ' . $path);
		}
	}

	public static function fixturePath(string $scenario): string
	{
		return self::FIXTURE_DIR . '/' . $scenario . '.json';
	}

	/**
	 * Dispatch one step, capture declared values and normalize the record.
	 *
	 * @param array<string, mixed> $step
	 * @param array<string, string> $bindings   capture name => live value
	 * @param array<string, string> $generated  live hex id => placeholder
	 * @return array<string, mixed>
	 */
	private static function exchange(
		Application $app,
		array $step,
		array &$bindings,
		array &$generated,
	): array {
		$request = self::buildRequest($step['request'], $bindings);
		$response = $app->handle($request);

		$body = self::decodeBody($response);
		foreach (($step['capture'] ?? []) as $name => $path) {
			$bindings[$name] = self::capture($body, (string) $path, (string) $name);
		}

		return [
			'name' => (string) $step['name'],
			'request' => self::normalizeRequest($step['request'], $bindings, $generated),
			'response' => [
				'status' => $response->status,
				'headers' => self::normalizeHeaders($response->headers, $bindings, $generated),
				'body' => self::normalize($body, $bindings, $generated),
			],
		];
	}

	/**
	 * @param array<string, mixed> $spec
	 * @param array<string, string> $bindings
	 */
	private static function buildRequest(array $spec, array $bindings): Request
	{
		$body = $spec['body'] ?? null;
		if (is_array($body)) {
			$body = json_encode($body, JSON_THROW_ON_ERROR);
		}

		return new Request(
			method: (string) ($spec['method'] ?? 'GET'),
			path: self::substitute((string) ($spec['path'] ?? '/'), $bindings),
			query: self::substituteDeep(
				(array) ($spec['query'] ?? []),
				$bindings,
			),
			headers: array_map(
				static fn (mixed $value): string => is_string($value)
					? self::substitute($value, $bindings)
					: (string) $value,
				(array) ($spec['headers'] ?? []),
			),
			body: is_string($body) ? self::substitute($body, $bindings) : '',
			userId: isset($spec['user']) ? self::substitute((string) $spec['user'], $bindings) : null,
			scopes: array_map(
				static fn (mixed $scope): string => is_string($scope)
					? self::substitute($scope, $bindings)
					: (string) $scope,
				(array) ($spec['scopes'] ?? []),
			),
		);
	}

	/**
	 * @param array<string, mixed> $spec
	 * @param array<string, string> $bindings
	 * @param array<string, string> $generated
	 * @return array<string, mixed>
	 */
	private static function normalizeRequest(array $spec, array $bindings, array &$generated): array
	{
		$request = [
			'method' => (string) ($spec['method'] ?? 'GET'),
			'path' => (string) ($spec['path'] ?? '/'),
		];
		if (($spec['query'] ?? []) !== []) {
			$request['query'] = self::normalize(
				(array) $spec['query'],
				$bindings,
				$generated,
			);
		}
		if (($spec['headers'] ?? []) !== []) {
			$request['headers'] = self::normalize(
				(array) $spec['headers'],
				$bindings,
				$generated,
			);
		}
		if (array_key_exists('body', $spec) && $spec['body'] !== null) {
			$request['body'] = self::normalize($spec['body'], $bindings, $generated);
		}
		if (isset($spec['user'])) {
			$request['user'] = self::normalize($spec['user'], $bindings, $generated);
		}
		if (($spec['scopes'] ?? []) !== []) {
			$request['scopes'] = self::normalize(
				(array) $spec['scopes'],
				$bindings,
				$generated,
			);
		}

		return $request;
	}

	/**
	 * @param array<string, string> $bindings
	 * @param array<string, string> $generated
	 * @return array<string, string>
	 */
	private static function normalizeHeaders(array $headers, array $bindings, array &$generated): array
	{
		/** @var array<string, string> $normalized */
		$normalized = self::normalize($headers, $bindings, $generated);

		return $normalized;
	}

	/**
	 * Replace captured live values with their `{{name}}` token, then rewrite
	 * any leftover generated hex id to a stable `«gen-N»` placeholder.
	 *
	 * @param array<string, string> $bindings
	 * @param array<string, string> $generated
	 */
	private static function normalize(mixed $value, array $bindings, array &$generated): mixed
	{
		if (is_string($value)) {
			foreach ($bindings as $name => $live) {
				$value = str_replace($live, '{{' . $name . '}}', $value);
			}

			return self::sweepGeneratedIds($value, $generated);
		}
		if (is_array($value)) {
			foreach ($value as $key => $item) {
				$value[$key] = self::normalize($item, $bindings, $generated);
			}
		}

		return $value;
	}

	/**
	 * @param array<string, string> $generated
	 */
	private static function sweepGeneratedIds(string $value, array &$generated): string
	{
		return preg_replace_callback(
			'/\b[0-9a-f]{24,64}\b/',
			static function (array $match) use (&$generated): string {
				$live = $match[0];
				if (!isset($generated[$live])) {
					$generated[$live] = '«gen-' . (count($generated) + 1) . '»';
				}

				return $generated[$live];
			},
			$value,
		) ?? $value;
	}

	/**
	 * @param array<string, string> $bindings
	 */
	private static function substitute(string $value, array $bindings): string
	{
		foreach ($bindings as $name => $live) {
			$value = str_replace('{{' . $name . '}}', $live, $value);
		}

		return $value;
	}

	/**
	 * Substitute `{{name}}` tokens inside query values, which may be lists
	 * (for example Mastodon's repeated `id[]` parameters).
	 *
	 * @param array<array-key, mixed> $values
	 * @param array<string, string> $bindings
	 * @return array<array-key, mixed>
	 */
	private static function substituteDeep(array $values, array $bindings): array
	{
		foreach ($values as $key => $value) {
			if (is_string($value)) {
				$values[$key] = self::substitute($value, $bindings);
			} elseif (is_array($value)) {
				$values[$key] = self::substituteDeep($value, $bindings);
			} elseif (is_int($value) || is_float($value) || is_bool($value)) {
				$values[$key] = $value;
			} else {
				$values[$key] = (string) $value;
			}
		}

		return $values;
	}

	/**
	 * @return array<mixed>|null
	 */
	private static function decodeBody(Response $response): mixed
	{
		$body = $response->body;
		if ($body === '') {
			return null;
		}
		if (preg_match('/^\s*[[{]/', $body) !== 1) {
			return $body;
		}

		try {
			return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return $body;
		}
	}

	/**
	 * Read a dot-separated path (`post.id`, `items.0.id`) out of a decoded
	 * body. Only scalar results may be captured.
	 */
	private static function capture(mixed $body, string $path, string $name): string
	{
		$current = $body;
		foreach (explode('.', $path) as $segment) {
			// Numeric string keys index into JSON lists; PHP casts them to int.
			if (is_array($current) && array_key_exists($segment, $current)) {
				$current = $current[$segment];
			} else {
				throw new RuntimeException("Contract capture '{$name}' failed at '{$path}'.");
			}
		}
		if (!is_string($current) && !is_int($current)) {
			throw new RuntimeException("Contract capture '{$name}' at '{$path}' is not scalar.");
		}

		return (string) $current;
	}
}
