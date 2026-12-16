<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Post\Hashtags;
use AlohaSocial\Core\Platform\Config\Config;

use function array_unique;
use function array_values;
use function explode;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function mb_strtolower;
use function str_starts_with;
use function substr;
use function trim;

/**
 * Whether a post carries a declared "made with AI" label.
 *
 * The label is metadata the post itself carries — one of its hashtags is in
 * the labelling set — never a judgement about its pixels or prose. An
 * unlabelled generated post is not recognised, and `#ai` by itself is always
 * ignored because it is too broad to mean anything.
 *
 * The set is {@see self::DEFAULT_TAGS} plus whatever the administrator adds
 * with the `social.ai_tags` app value (comma-separated or a JSON list, the
 * same spellings `instance.languages` accepts). Matching is
 * case-insensitive and compares the bare tag without the `#`.
 */
final class AiContentService
{
	public const CONFIG_APP = 'social';

	public const CONFIG_TAGS = 'ai_tags';

	/**
	 * The hashtag labels that mark a post as AI-made out of the box.
	 *
	 * @var list<string>
	 */
	public const DEFAULT_TAGS = [
		'aigenerated',
		'aigeneratedart',
		'aiart',
		'aiimage',
		'aivideo',
		'midjourney',
		'stablediffusion',
		'sd15',
		'sdxl',
		'flux',
		'dalle',
		'dalle2',
		'dalle3',
		'sora',
		'runway',
		'gen3',
		'firefly',
		'adobefirefly',
		'leonardo',
		'leonardoaicollection',
		'ideogram',
		'recraft',
		'madewithai',
		'generatedart',
	];

	public function __construct(
		private readonly Config $config,
	) {
	}

	/**
	 * Memoised tag set: the configuration is immutable for the lifetime of
	 * this service instance, while isAiGenerated() runs per presented
	 * status — rebuilding the set (config read, JSON decode, normalize)
	 * per call would repeat that work for every row of every page.
	 *
	 * @var array<string, true>|null
	 */
	private ?array $tagSetCache = null;

	/**
	 * The normalized tag set: default labels plus the administrator's, with
	 * the deliberately ambiguous `ai` tag removed whatever the source.
	 *
	 * @return array<string, true>
	 */
	private function tagSet(): array
	{
		if ($this->tagSetCache !== null) {
			return $this->tagSetCache;
		}

		$set = [];
		foreach ($this->tags() as $tag) {
			$set[$tag] = true;
		}

		unset($set['ai']);

		return $this->tagSetCache = $set;
	}

	/**
	 * The matching tag when the content declares one, null otherwise.
	 */
	public function aiTag(string $content): ?string
	{
		$set = $this->tagSet();
		foreach (Hashtags::extract($content) as $tag) {
			if (isset($set[$tag])) {
				return $tag;
			}
		}

		return null;
	}

	public function isAiGenerated(string $content): bool
	{
		return $this->aiTag($content) !== null;
	}

	/**
	 * Every configured label, normalized, duplicates removed.
	 *
	 * @return list<string>
	 */
	public function tags(): array
	{
		return array_values(array_unique([
			...self::DEFAULT_TAGS,
			...$this->configuredTags(),
		]));
	}

	/**
	 * @return list<string>
	 */
	private function configuredTags(): array
	{
		$raw = $this->config->get(self::CONFIG_APP, self::CONFIG_TAGS);
		if (is_array($raw)) {
			$values = $raw;
		} elseif (is_string($raw)) {
			$trimmed = trim($raw);
			if ($trimmed === '') {
				return [];
			}

			if (str_starts_with($trimmed, '[')) {
				$decoded = json_decode($trimmed, true);
				$values = is_array($decoded) ? $decoded : explode(',', $trimmed);
			} else {
				$values = explode(',', $trimmed);
			}
		} else {
			return [];
		}

		$tags = [];
		foreach ($values as $value) {
			if (!is_string($value) && !is_int($value)) {
				continue;
			}

			$tag = mb_strtolower(trim((string) $value));
			if (str_starts_with($tag, '#')) {
				$tag = mb_strtolower(trim(substr($tag, 1)));
			}

			if ($tag !== '' && $tag !== 'ai') {
				$tags[] = $tag;
			}
		}

		return $tags;
	}
}
