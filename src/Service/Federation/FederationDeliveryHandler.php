<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobHandler;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Protocol\ActivityPub\HttpSignature;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use JsonException;

use function ctype_digit;
use function is_array;
use function is_string;
use function max;
use function strtotime;
use function trim;

/**
 * Delivers one ActivityPub activity to one inbox.
 *
 * The activity travels exactly as it was built when the post was written —
 * re-building it here would let a later edit change what a retry sends. The
 * request is signed with the actor's key over the exact host and target that
 * are on the wire.
 *
 * The peer's answer is classified, not just counted:
 *
 * - transport failure, 408, 425, 429, 5xx and unexpected 1xx/0 answers →
 *   {@see DeliveryFailedException}: the queue retries with backoff, and a
 *   `Retry-After` header rides on the exception so the queue honours it;
 * - 3xx and every other 4xx → {@see DeliveryRejectedException}: permanent,
 *   the job dead-letters at once with the status as its reason;
 * - a `guard` payload is re-checked against live state before anything is
 *   sent, so a job whose logical work was superseded completes silently
 *   instead of resurrecting it.
 */
final class FederationDeliveryHandler implements JobHandler
{
	public function __construct(
		private readonly HttpClient $http,
		private readonly RsaKeyPair $signingKey,
		private readonly Clock $clock,
		private readonly ?FederationTargetGuard $targetGuard = null,
		private readonly ?OutboundInteractionGuard $interactionGuard = null,
	) {
	}

	/**
	 * @throws DeliveryFailedException on a retryable answer
	 * @throws DeliveryRejectedException on a permanent refusal
	 * @throws InvalidJobPayloadException when the payload or its guard is malformed
	 * @throws JsonException when the activity cannot be encoded
	 */
	public function handle(Job $job): void
	{
		$inbox = $job->payload['inbox'] ?? null;
		$activity = $job->payload['activity'] ?? null;
		$keyId = $job->payload['key_id'] ?? null;
		$guard = $job->payload['guard'] ?? null;

		if (!is_string($inbox) || !is_array($activity) || !is_string($keyId)) {
			throw new InvalidJobPayloadException(
				'A delivery job needs "inbox", "activity" and "key_id".',
			);
		}

		if ($guard !== null) {
			if (!is_array($guard)) {
				throw new InvalidJobPayloadException('A delivery "guard" must be an object.');
			}

			if ($this->interactionGuard === null) {
				// A guarded job without its guard cannot prove it is still
				// current; sending anyway could resurrect superseded work.
				throw new InvalidJobPayloadException(
					'A guarded delivery needs an interaction guard.',
				);
			}

			if (!$this->interactionGuard->isCurrent($guard)) {
				return;
			}
		}

		$this->deliver($inbox, $activity, $keyId);
	}

	/**
	 * Synchronous variant for use cases whose local state depends on the
	 * answer, such as a Follow that is rolled back when the peer refuses it.
	 * It never consults the interaction guard: callers that need a freshness
	 * check hold their own row lock.
	 *
	 * @param array<string, mixed> $activity
	 *
	 * @throws DeliveryFailedException on a retryable answer
	 * @throws DeliveryRejectedException on a permanent refusal
	 * @throws InvalidJobPayloadException when the inbox is not an absolute http(s) URL
	 * @throws RemoteFetchException when the target is not a public http(s) destination
	 * @throws JsonException when the activity cannot be encoded
	 */
	public function deliver(string $inbox, array $activity, string $keyId): void
	{
		$parts = parse_url($inbox);
		$host = $parts['host'] ?? null;
		$scheme = $parts['scheme'] ?? null;
		if (!is_string($host) || ($scheme !== 'https' && $scheme !== 'http')) {
			throw new InvalidJobPayloadException('Not an absolute http(s) inbox URL: ' . $inbox);
		}

		// Validate before signing or opening a connection. With a resolver this
		// also supplies the addresses a bounded client can pin the request to.
		$addresses = $this->targetGuard?->addressesFor($inbox) ?? [];

		$hostHeader = $host;
		if (isset($parts['port'])) {
			$hostHeader .= ':' . $parts['port'];
		}

		$target = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

		$body = json_encode(
			$activity,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
		);

		$headers = HttpSignature::sign(
			$this->signingKey,
			$keyId,
			'POST',
			$target,
			$hostHeader,
			$body,
			$this->clock->now(),
		);
		$headers['Content-Type'] = 'application/activity+json';

		$response = $this->http instanceof BoundedHttpClient && $addresses !== []
			? $this->http->requestBounded('POST', $inbox, $headers, $body, 20, 65_536, $addresses)
			: $this->http->request('POST', $inbox, $headers, $body, 20);

		if ($response->isSuccessful()) {
			return;
		}

		$status = $response->status;
		if ($this->isRetryable($status)) {
			throw new DeliveryFailedException($inbox, $status, $this->retryAfter($response));
		}

		throw new DeliveryRejectedException($inbox, $status);
	}

	/**
	 * Retryable answers: explicit "try later" codes, server errors and
	 * anything below a real HTTP status. Everything else non-2xx — a
	 * redirect the client deliberately does not follow, or a 4xx refusal —
	 * is permanent for this exact signed request.
	 */
	private function isRetryable(int $status): bool
	{
		return $status < 200
			|| $status === 408
			|| $status === 425
			|| $status === 429
			|| $status >= 500;
	}

	/**
	 * The peer's `Retry-After` in whole seconds, or 0 when absent or
	 * unreadable. Delta-seconds and IMF-fixdate are both honoured; the queue
	 * caps the value it actually waits.
	 */
	private function retryAfter(HttpResponse $response): int
	{
		$value = $response->header('retry-after');
		if ($value === null) {
			return 0;
		}

		$value = trim($value);
		if ($value === '') {
			return 0;
		}

		if (ctype_digit($value)) {
			return (int) $value;
		}

		$timestamp = strtotime($value);
		if ($timestamp === false) {
			return 0;
		}

		return max(0, $timestamp - $this->clock->now()->getTimestamp());
	}
}
