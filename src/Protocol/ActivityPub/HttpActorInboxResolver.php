<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\ActivityPub;

use AlohaSocial\Core\Domain\Federation\ActorInboxResolver;
use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\Federation\RemoteFetchException;
use JsonException;

use function is_array;
use function is_string;

/**
 * Looks up the individual inbox from a remote actor document.
 *
 * A missing, malformed or mismatching document is a normal "cannot deliver"
 * result, not an exception: the local block is still valid and must not fail
 * because a peer is offline. The actor id in the document has to match the
 * requested URL, otherwise a redirect or stale document could direct the
 * block to an unrelated account.
 */
final class HttpActorInboxResolver implements ActorInboxResolver
{
	/**
	 * Both dependencies are required: the fetch is pinned to guard-validated
	 * addresses over a bounded client. There is no unbounded fallback — a
	 * resolver-less guard yields no addresses for a hostname, and guessing
	 * would reopen the SSRF/rebinding window the guard exists to close.
	 * Callers that cannot provide both must not construct this resolver.
	 */
	public function __construct(
		private readonly BoundedHttpClient $http,
		private readonly FederationTargetGuard $targetGuard,
	) {
	}

	public function inboxFor(string $actorId): ?string
	{
		$actorId = trim($actorId);
		if (!self::isHttpUrl($actorId)) {
			return null;
		}

		try {
			$addresses = $this->targetGuard->addressesFor($actorId);
		} catch (RemoteFetchException) {
			return null;
		}

		// With a resolver configured, no usable address means no fetch (see
		// FederationTargetGuard::hasResolver()). Without one, the guard has
		// still vetted literal destinations and the bounded fetch proceeds
		// unpinned — the fixture/loopback opt-out.
		if ($addresses === [] && $this->targetGuard->hasResolver()) {
			return null;
		}

		try {
			$response = $this->http->requestBounded(
				'GET',
				$actorId,
				['Accept' => HttpActorResolver::ACCEPT],
				'',
				10,
				1_048_576,
				$addresses,
			);
		} catch (HttpClientException) {
			return null;
		}

		if (!$response->isSuccessful()) {
			return null;
		}

		try {
			$document = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return null;
		}

		if (!is_array($document)) {
			return null;
		}

		$id = $document['id'] ?? null;
		if (!is_string($id) || rtrim($id, '/') !== rtrim($actorId, '/')) {
			return null;
		}

		$inbox = $document['inbox'] ?? null;

		return is_string($inbox) && self::isHttpUrl($inbox) && mb_strlen($inbox) <= RemoteActor::MAX_URL_LENGTH
			? $inbox
			: null;
	}

	private static function isHttpUrl(string $value): bool
	{
		if ($value === '' || trim($value) !== $value) {
			return false;
		}

		if (filter_var($value, FILTER_VALIDATE_URL) === false) {
			return false;
		}

		$scheme = parse_url($value, PHP_URL_SCHEME);
		$host = parse_url($value, PHP_URL_HOST);

		return is_string($scheme)
			&& in_array(strtolower($scheme), ['http', 'https'], true)
			&& is_string($host)
			&& $host !== '';
	}
}
