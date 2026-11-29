<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemoteActor;
use AlohaSocial\Core\Domain\Federation\RemoteActorFetcher;
use AlohaSocial\Core\Domain\Federation\RemoteFollowIntent;
use AlohaSocial\Core\Domain\Federation\UnknownActorException;
use AlohaSocial\Core\Domain\Search\RemoteActorSearch;
use AlohaSocial\Core\Domain\Search\RemoteHandle;
use AlohaSocial\Core\Domain\Search\RemoteSearchException;
use AlohaSocial\Core\Support\HttpUrl;

use function mb_strlen;
use function str_starts_with;
use function stripos;
use function substr;
use function trim;

/**
 * Resolves a FEP-3b86 follow intent into a confirmation target.
 *
 * A remote server advertises this instance's follow page through a WebFinger
 * `Follow` link; the page hands the `uri` parameter here. The lookup only
 * reads: it never stores an edge or queues a delivery. An unknown or
 * unresolvable actor answers null so the page can refuse instead of offering
 * a follow nobody verified. The actual follow still goes through the
 * authenticated follow API once a signed-in person confirms, which keeps
 * "open the link" and "follow the account" separate actions.
 *
 * The optional `next` parameter is a post-confirmation redirect. Only an
 * absolute http(s) URL or a site-relative path survives; anything else —
 * `javascript:`, protocol-relative URLs, bare relatives — is dropped rather
 * than echoed back, so the intent cannot become an open redirect.
 */
final class RemoteFollowIntentService
{
	/** The largest redirect target carried through an intent. */
	public const MAX_NEXT_LENGTH = 512;

	public function __construct(
		private readonly ?RemoteActorFetcher $actors = null,
		private readonly ?RemoteActorSearch $search = null,
	) {
	}

	/**
	 * The confirmed follow target for `$resource`, or null when the actor
	 * cannot be verified. `$resource` is an `acct:` URI, a bare `user@host`
	 * handle, or an absolute actor URL.
	 */
	public function inspect(string $resource, ?string $next = null): ?RemoteFollowIntent
	{
		$nextUrl = self::safeNextUrl($next);
		$target = trim($resource);
		if ($target === '') {
			return null;
		}

		$handle = $this->handle($target);
		if ($handle !== null) {
			return $this->fromHandle($handle, $nextUrl);
		}

		return $this->fromActorUrl($target, $nextUrl);
	}

	/**
	 * The redirect an intent may carry back to the caller: an absolute
	 * http(s) URL or a same-site absolute path. Everything else is unsafe and
	 * answers null so the confirmation falls back to its default target.
	 */
	public static function safeNextUrl(?string $next): ?string
	{
		if ($next === null) {
			return null;
		}

		$next = trim($next);
		if ($next === '' || mb_strlen($next) > self::MAX_NEXT_LENGTH) {
			return null;
		}

		// A site-relative path stays on this instance; `//host` would not.
		if (str_starts_with($next, '/') && !str_starts_with($next, '//')) {
			return $next;
		}

		return HttpUrl::isHttpUrl($next) ? $next : null;
	}

	private function handle(string $target): ?RemoteHandle
	{
		if (stripos($target, 'acct:') === 0) {
			return RemoteHandle::tryFrom(substr($target, 5));
		}

		// A bare `user@host` (or `@user@host`) names the same account; anything
		// containing `://` is a URL and is handled below instead.
		return RemoteHandle::tryFrom($target);
	}

	private function fromHandle(RemoteHandle $handle, ?string $nextUrl): ?RemoteFollowIntent
	{
		if ($this->search === null) {
			return null;
		}

		try {
			$profile = $this->search->lookup($handle);
		} catch (RemoteSearchException) {
			return null;
		}

		if ($profile === null) {
			return null;
		}

		return new RemoteFollowIntent(
			$profile->actorId,
			$profile->displayName,
			$profile->handle,
			$nextUrl,
		);
	}

	private function fromActorUrl(string $target, ?string $nextUrl): ?RemoteFollowIntent
	{
		if (!HttpUrl::isHttpUrl($target) || mb_strlen($target) > RemoteActor::MAX_URL_LENGTH) {
			return null;
		}

		if ($this->actors === null) {
			return null;
		}

		try {
			$actor = $this->actors->fetch($target);
		} catch (UnknownActorException) {
			return null;
		}

		return new RemoteFollowIntent($actor->actorId, null, null, $nextUrl);
	}
}
