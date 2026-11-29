<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InvalidWebFingerResourceException;
use AlohaSocial\Core\Domain\Federation\LocalActorDirectory;
use AlohaSocial\Core\Domain\Federation\UnknownLocalActorException;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityFactory;
use AlohaSocial\Core\Support\HttpUrl;
use InvalidArgumentException;

use function is_string;
use function rawurlencode;
use function str_contains;
use function str_replace;
use function trim;

/**
 * Resolves `acct:{handle}@{host}` to the local actor document.
 *
 * The href comes from the same `ActivityFactory::actorId()` the actor route
 * uses, so the WebFinger answer and the served document cannot drift apart.
 * A foreign host and an unknown handle are refused identically: telling a
 * prober which half failed would turn discovery into account enumeration.
 */
final class WebFingerService
{
	public const CONTENT_TYPE = 'application/jrd+json; charset=utf-8';

	public const REL_SELF = 'self';

	/** FEP-3b86: the link relation a remote server follows to offer a follow. */
	public const REL_FOLLOW = 'https://schema.org/Follow';

	public const TYPE_ACTIVITY_JSON = 'application/activity+json';

	public const TYPE_TEXT_HTML = 'text/html';

	/** The placeholder a follow-intent URL template replaces with the acct URI. */
	public const INTENT_URI_PLACEHOLDER = '{uri}';

	/**
	 * @param ?string $followIntentUrl absolute http(s) URL template for the
	 *        host's remote-follow confirmation page; `{uri}` is replaced by
	 *        the canonical `acct:` subject. Null advertises no Follow relation.
	 */
	public function __construct(
		private readonly ActivityFactory $activities,
		private readonly LocalActorDirectory $actors,
		private readonly ?string $followIntentUrl = null,
	) {
		if ($followIntentUrl !== null
			&& (!HttpUrl::isHttpUrl($followIntentUrl)
				|| !str_contains($followIntentUrl, self::INTENT_URI_PLACEHOLDER))
		) {
			throw new InvalidArgumentException(
				'A follow intent URL must be an absolute http(s) URL containing {uri}.',
			);
		}
	}

	/**
	 * @return array<string, mixed>
	 *
	 * @throws InvalidWebFingerResourceException when the resource is missing or not an acct: URI
	 * @throws UnknownLocalActorException         when the host or the handle is not local
	 */
	public function resolve(?string $resource): array
	{
		[$handle, $host] = $this->parse($resource);
		$base = $this->activities->baseUrl();

		if (!$this->isLocalHost($host, $base) || !$this->actors->has($handle)) {
			throw new UnknownLocalActorException($handle);
		}

		$subject = 'acct:' . $handle . '@' . $this->authority($base);
		$links = [
			[
				'rel' => self::REL_SELF,
				'type' => self::TYPE_ACTIVITY_JSON,
				'href' => $this->activities->actorId($handle),
			],
		];

		if ($this->followIntentUrl !== null) {
			// FEP-3b86: opening this link only reaches the confirmation page.
			// Nothing here follows the account; the person confirms in the UI
			// and the signed-in follow API performs the actual Follow.
			$links[] = [
				'rel' => self::REL_FOLLOW,
				'type' => self::TYPE_TEXT_HTML,
				'href' => str_replace(
					self::INTENT_URI_PLACEHOLDER,
					rawurlencode($subject),
					$this->followIntentUrl,
				),
			];
		}

		return [
			'subject' => $subject,
			'links' => $links,
		];
	}

	/**
	 * @return array{0: string, 1: string} handle and lower-case host
	 *
	 * @throws InvalidWebFingerResourceException
	 */
	private function parse(?string $resource): array
	{
		$resource = $resource === null ? '' : trim($resource);

		if ($resource === '' || stripos($resource, 'acct:') !== 0) {
			throw new InvalidWebFingerResourceException('not an acct: URI');
		}

		$address = substr($resource, 5);
		$at = strrpos($address, '@');
		if ($at === false) {
			throw new InvalidWebFingerResourceException('missing host');
		}

		$handle = substr($address, 0, $at);
		$host = substr($address, $at + 1);

		if ($handle === '' || $host === '' || str_contains($handle, '@') || str_contains($host, '@')) {
			throw new InvalidWebFingerResourceException('malformed acct: URI');
		}        return [$handle, $this->normalizeHost($host)];
    }

    /**
     * WebFinger clients may send either the Unicode handle or its IDNA
     * A-label. ActivityPub ids always carry the ASCII form, so both sides are
     * compared in that form and a Unicode-configured instance URL still
     * answers the canonical `xn--` request.
     */
    private function normalizeHost(string $host): string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '') {
            return '';
        }

        // A WebFinger authority may carry a development port. IDNA applies to
        // the host name only, not to `host:port`.
        if (preg_match('/^(.+):(\d+)$/', $host, $match) === 1) {
            return $this->normalizeHost($match[1]) . ':' . $match[2];
        }

        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                return strtolower($ascii);
            }
        }

        return $host;
    }

    private function isLocalHost(string $host, string $base): bool
    {
        $configured = $this->hostOf($base);
        if ($host === $configured) {
            return true;
        }

        // Handles usually omit the port. Accept the bare host when the
        // instance URL carries one, so a development instance at :8080 can
        // still be resolved as @alice@localhost.
        $port = parse_url($base, PHP_URL_PORT);

        return is_int($port) && $host === $configured . ':' . $port;
    }

    private function authority(string $base): string
    {
        $host = $this->hostOf($base);
        $port = parse_url($base, PHP_URL_PORT);

        return is_int($port) ? $host . ':' . $port : $host;
    }

    private function hostOf(string $base): string
    {
        $host = parse_url($base, PHP_URL_HOST);

        return is_string($host) ? $this->normalizeHost($host) : '';
    }
}
