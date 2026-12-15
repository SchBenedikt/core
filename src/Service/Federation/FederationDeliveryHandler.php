<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InteractionDeliveryRepository;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobHandler;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Http\BoundedHttpClient;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Protocol\ActivityPub\HttpSignature;
use AlohaSocial\Core\Protocol\ActivityPub\RsaKeyPair;
use AlohaSocial\Core\Support\ErrorRedactor;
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
 * - a target-guard refusal (`ssrf_blocked`/`invalid_url`) on the queued
 *   path → {@see InvalidJobPayloadException}: permanent for this exact
 *   request, dead-lettered immediately instead of burning retry attempts
 *   (DNS failures stay retryable);
 * - a `guard` payload is re-checked against live state before anything is
 *   sent, so a job whose logical work was superseded completes silently
 *   instead of resurrecting it. The `type` key picks the guard: `reaction`
 *   (the default for payloads written before the key existed) checks the
 *   interaction lifecycle, `post` checks the post's revision and deletion;
 * - a `policy` payload re-checks the account's block edges at dispatch
 *   time. A job whose recipient policy changed since enqueue completes
 *   without a request, and a recorded interaction delivery is marked
 *   `dropped` with the stable reason instead of `delivered`.
 */
final class FederationDeliveryHandler implements JobHandler
{
	public function __construct(
		private readonly BoundedHttpClient $http,
		private readonly RsaKeyPair $signingKey,
		private readonly Clock $clock,
		private readonly FederationTargetGuard $targetGuard,
		private readonly ?OutboundInteractionGuard $interactionGuard = null,
		private readonly ?OutboundInteractionGuard $postGuard = null,
		private readonly ?OutboundPolicyGuard $policyGuard = null,
		private readonly ?InteractionDeliveryRepository $interactionDeliveries = null,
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

			if (!$this->guardIsCurrent($guard)) {
				return;
			}
		}

		$policy = $job->payload['policy'] ?? null;
		if ($policy !== null) {
			if (!is_array($policy)) {
				throw new InvalidJobPayloadException('A delivery "policy" must be an object.');
			}

			if ($this->policyGuard === null) {
				// A policy-guarded job without its guard cannot prove the
				// recipient edges still allow the send; delivering anyway
				// could cross a block created after the enqueue.
				throw new InvalidJobPayloadException(
					'A policy-guarded delivery needs a policy guard.',
				);
			}

			$reason = $this->policyGuard->dropReason($policy);
			if ($reason !== null) {
				$this->interactionDeliveries?->markDropped($job->id, $reason, $this->clock->now());

				return;
			}
		}

		try {
			$this->deliver($inbox, $activity, $keyId);
		} catch (RemoteFetchException $exception) {
			// A guard refusal over a blocked or malformed destination is
			// permanent for this exact request: retrying the same signed
			// payload at the same inbox cannot succeed. DNS failures stay
			// retryable — they propagate and the queue backs off.
			if ($exception->reason === 'ssrf_blocked' || $exception->reason === 'invalid_url') {
				throw new InvalidJobPayloadException(
					'The delivery target was refused: ' . ErrorRedactor::text($exception->getMessage(), 300),
					0,
					$exception,
				);
			}
			throw $exception;
		}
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
			throw new InvalidJobPayloadException(
				'Not an absolute http(s) inbox URL: ' . ErrorRedactor::text($inbox, 300),
			);
		}

		// Validate before signing or opening a connection. The guard supplies
		// the addresses the bounded client pins to. With a resolver configured
		// but no usable address, the inbox is unpinnable and the job is
		// terminal — never a reason to ship unchecked. A guard deliberately
		// built without a resolver (fixture/loopback assemblies) validated
		// the literal destination above and opts out of pinning; the body
		// cap still applies, and production `forHost()` always configures a
		// resolver, so it never takes that path.
		$addresses = $this->targetGuard->addressesFor($inbox);
		if ($addresses === [] && $this->targetGuard->hasResolver()) {
			throw new InvalidJobPayloadException('A federation delivery needs a resolver-backed target guard.');
		}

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

		$response = $this->http->requestBounded('POST', $inbox, $headers, $body, 20, 65_536, $addresses);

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
	 * Routes a `guard` descriptor to the guard its `type` names. Payloads
	 * written before the key existed carry no type and are reaction guards.
	 *
	 * @param array<string, mixed> $guard
	 */
	private function guardIsCurrent(array $guard): bool
	{
		$type = $guard['type'] ?? 'reaction';

		return match ($type) {
			'reaction' => $this->checkedGuard($this->interactionGuard, 'interaction')->isCurrent($guard),
			'post' => $this->checkedGuard($this->postGuard, 'post')->isCurrent($guard),
			default => throw new InvalidJobPayloadException('Unknown delivery guard type "' . $type . '".'),
		};
	}

	private function checkedGuard(?OutboundInteractionGuard $guard, string $kind): OutboundInteractionGuard
	{
		if ($guard === null) {
			// A guarded job without its guard cannot prove it is still
			// current; sending anyway could resurrect superseded work.
			throw new InvalidJobPayloadException(
				'A ' . $kind . '-guarded delivery needs its guard.',
			);
		}

		return $guard;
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
