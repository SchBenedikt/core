<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

use AlohaSocial\Core\Domain\Atproto\Pds\PdsDirectory;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcOperation;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcReader;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;
use JsonException;
use RuntimeException;

/**
 * Submits signed PLC operations to a PLC directory over the host's HTTP port.
 *
 * The directory endpoint is unauthenticated by design: the operation's
 * rotation signature is the authorization. The client validates the HTTP
 * status but never retries a rejected operation; a retry belongs to the
 * account owner and is exposed as `identity.submitPlcOperation`.
 */
final readonly class PlcDirectoryClient implements PdsDirectory, PdsPlcReader
{
	private const MAX_RESPONSE_BYTES = 262_144;

	/**
	 * The guard is appended as an optional parameter so existing host
	 * constructions keep compiling; without it (or without a bounded client)
	 * every request fails closed instead of fetching unpinned.
	 */
	public function __construct(
		private HttpClient $http,
		private string $baseUrl = 'https://plc.directory',
		private int $timeoutSeconds = 10,
		private ?FederationTargetGuard $targetGuard = null,
	) {
		if (rtrim(trim($baseUrl), '/') === '') {
			throw new \InvalidArgumentException('A PLC directory URL is required.');
		}
	}

	public function submit(PdsPlcOperation $operation): void
	{
		try {
			$body = json_encode($operation->json(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		} catch (JsonException $e) {
			throw new RuntimeException('The PLC operation could not be serialized: ' . $e->getMessage(), 0, $e);
		}

		$url = rtrim($this->baseUrl, '/') . '/' . rawurlencode($operation->did);
		$http = $this->http;
		if (!$http instanceof BoundedHttpClient) {
			throw new RuntimeException('The PLC directory transport is not configured for guarded requests.');
		}
		$addresses = $this->pinnedAddresses($url);

		try {
			$response = $http->requestBounded(
				'POST',
				$url,
				[
					'Content-Type' => 'application/json',
					'Accept' => 'application/json',
				],
				$body,
				$this->timeoutSeconds,
				self::MAX_RESPONSE_BYTES,
				$addresses,
			);
		} catch (HttpClientException $exception) {
			throw new RuntimeException('The PLC directory could not be reached.', 0, $exception);
		}

		if (!$response->isSuccessful()) {
			throw new RuntimeException(
				'The PLC directory rejected the operation with HTTP ' . $response->status . '.',
			);
		}
	}

	/**
	 * The DID document the directory currently resolves for a DID.
	 *
	 * Used to verify a move-in cutover: after the rotation-signed
	 * operation is accepted, the document must name this PDS and the new
	 * signing key before the migration may complete.
	 */
	public function document(string $did): ?array
	{
		$url = rtrim($this->baseUrl, '/') . '/' . rawurlencode($did);
		$http = $this->http;
		if (!$http instanceof BoundedHttpClient) {
			throw new RuntimeException('The PLC directory transport is not configured for guarded requests.');
		}
		$addresses = $this->pinnedAddresses($url);

		try {
			$response = $http->requestBounded(
				'GET',
				$url,
				['Accept' => 'application/json'],
				'',
				$this->timeoutSeconds,
				self::MAX_RESPONSE_BYTES,
				$addresses,
			);
		} catch (HttpClientException $exception) {
			throw new RuntimeException('The PLC directory could not be reached.', 0, $exception);
		}

		if ($response->status === 404) {
			return null;
		}

		if (!$response->isSuccessful()) {
			throw new RuntimeException(
				'The PLC directory answered HTTP ' . $response->status . ' for ' . $did . '.',
			);
		}

		try {
			$document = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new RuntimeException('The PLC directory returned an unreadable DID document.', 0, $e);
		}

		return is_array($document) && !array_is_list($document) ? $document : null;
	}

	/**
	 * Validated addresses to pin both requests to. Messages stay generic:
	 * callers surface them in upstream-failure errors, and a peer URL or
	 * resolved address must never ride along.
	 *
	 * @return list<string>
	 */
	private function pinnedAddresses(string $url): array
	{
		if (!$this->http instanceof BoundedHttpClient || $this->targetGuard === null) {
			throw new RuntimeException('The PLC directory transport is not configured for guarded requests.');
		}

		try {
			$addresses = $this->targetGuard->addressesFor($url);
		} catch (RemoteFetchException $exception) {
			throw new RuntimeException('The PLC directory destination is not allowed.', 0, $exception);
		}

		if ($addresses === []) {
			throw new RuntimeException('The PLC directory destination could not be pinned safely.');
		}

		return $addresses;
	}
}
