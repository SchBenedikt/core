<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Emoji\CustomEmoji;
use AlohaSocial\Core\Domain\Emoji\EmojiCatalog;
use AlohaSocial\Core\Domain\Emoji\EmojiShortcodes;
use AlohaSocial\Core\Domain\Federation\RemoteEmojiTag;
use AlohaSocial\Core\Platform\Config\Config;

use function array_keys;
use function array_map;
use function is_string;
use function rawurlencode;
use function rtrim;
use function trim;

/**
 * Projects the instance emoji catalog and remote emoji tags into the shapes
 * clients render.
 *
 * Two rules run through everything here:
 *
 * - Picker visibility is not render visibility. `visibleInPicker` only
 *   decides whether an emoji is *listed* by the catalog endpoints; a
 *   `:shortcode:` written in content resolves and federates either way.
 * - A remote emoji is only projected when its icon was imported into local
 *   media. Emitting the origin's icon URL would let a viewer's client contact
 *   the origin directly — the tracking the media pipeline exists to prevent.
 */
final class EmojiService
{
	public const CONFIG_APP = 'social';

	public const CONFIG_URL = 'instance.url';

	public function __construct(
		private readonly Config $config,
		private readonly EmojiCatalog $catalog,
		private readonly ?MediaService $media = null,
	) {
	}

	/**
	 * The public image URL of a catalog emoji. Stable per shortcode, which is
	 * what ActivityPub `Emoji` tags and clients cache against.
	 */
	public function imageUrl(string $shortcode): string
	{
		return $this->baseUrl() . '/api/v1/emoji/' . rawurlencode($shortcode);
	}

	/**
	 * The catalog entries picker endpoints serve: only emoji the host marked
	 * visible. Hidden emoji stay resolvable everywhere else.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function pickerEntries(): array
	{
		return $this->entries(static fn (CustomEmoji $emoji): bool => $emoji->visibleInPicker);
	}

	/**
	 * Every catalog entry, hidden ones included, each carrying its
	 * `visible_in_picker` flag so a client can filter itself.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function catalogEntries(): array
	{
		return $this->entries(static fn (CustomEmoji $emoji): bool => true);
	}

	/**
	 * The emoji a piece of local content references, in content order.
	 *
	 * Matching is exact on the bare shortcode: `:wave:` resolves a catalog
	 * emoji named `wave`, while `:wave@remote.example:` names a remote
	 * origin's emoji and is left to {@see forRemoteTags()}.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function forContent(string $content): array
	{
		$entries = [];
		foreach (EmojiShortcodes::extract($content) as $token) {
			if (!CustomEmoji::matchesContentToken($token)) {
				continue;
			}

			$emoji = $this->catalog->find($token);
			if ($emoji === null) {
				continue;
			}

			$entries[] = $this->entry($emoji);
		}

		return $entries;
	}

	/**
	 * Batched {@see forContent()} for a page of contents: the catalog
	 * loads once and every content resolves its tokens from the shared
	 * index, instead of one catalog find per token per post. Results are
	 * identical to calling forContent() per content.
	 *
	 * @param list<string> $contents
	 * @return list<list<array<string, mixed>>> aligned with $contents
	 */
	public function forContents(array $contents): array
	{
		$tokensByIndex = [];
		$needed = [];
		foreach ($contents as $content) {
			$tokens = [];
			foreach (EmojiShortcodes::extract($content) as $token) {
				if (!CustomEmoji::matchesContentToken($token)) {
					continue;
				}
				$tokens[] = $token;
				$needed[$token] = true;
			}
			$tokensByIndex[] = $tokens;
		}

		if ($needed === []) {
			return array_map(static fn (): array => [], $tokensByIndex);
		}

		$byShortcode = [];
		foreach ($this->catalog->all() as $emoji) {
			if (isset($needed[$emoji->shortcode])) {
				$byShortcode[$emoji->shortcode] = $emoji;
			}
		}

		$result = [];
		foreach ($tokensByIndex as $tokens) {
			$entries = [];
			foreach ($tokens as $token) {
				$emoji = $byShortcode[$token] ?? null;
				if ($emoji !== null) {
					$entries[] = $this->entry($emoji);
				}
			}
			$result[] = $entries;
		}

		return $result;
	}

	/**
	 * The emoji a remote object's stored tags back, matched against the
	 * object's own content.
	 *
	 * Tags are per-activity, so `:wave:` in one origin's post can only ever
	 * resolve to that origin's tag — the collision isolation the issue asks
	 * for. A tag without an imported icon is skipped: there is no safe URL
	 * to hand a client.
	 *
	 * @param list<RemoteEmojiTag> $tags
	 *
	 * @return list<array<string, mixed>>
	 */
	public function forRemoteTags(array $tags, string $content): array
	{
		if ($tags === [] || $this->media === null) {
			return [];
		}

		$byName = [];
		$attachmentIds = [];
		foreach ($tags as $tag) {
			$byName[$tag->name] = $tag;
			if ($tag->attachmentId !== null) {
				$attachmentIds[$tag->attachmentId] = true;
			}
		}

		if ($attachmentIds === []) {
			return [];
		}

		$presented = $this->media->presentAttachments(array_keys($attachmentIds));

		$entries = [];
		foreach (EmojiShortcodes::extract($content) as $token) {
			$tag = $byName[':' . $token . ':'] ?? null;
			if (!$tag instanceof RemoteEmojiTag || $tag->attachmentId === null) {
				continue;
			}

			$url = $presented[$tag->attachmentId]['url'] ?? null;
			if (!is_string($url) || $url === '') {
				continue;
			}

			$entries[] = [
				'shortcode' => $token,
				'url' => $url,
				'static_url' => $url,
				'visible_in_picker' => true,
			];
		}

		return $entries;
	}

	/**
	 * The ActivityPub `Emoji` tag entries for catalog shortcodes in content,
	 * or an empty list when the content references none.
	 *
	 * Only verified catalog emoji are advertised: a `:shortcode:` the catalog
	 * does not know is plain text to peers, not an image claim this instance
	 * cannot back with its own icon URL.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function activityTags(string $content): array
	{
		$tags = [];
		foreach (EmojiShortcodes::extract($content) as $token) {
			if (!CustomEmoji::matchesContentToken($token)) {
				continue;
			}

			if ($this->catalog->find($token) === null) {
				continue;
			}

			$tags[] = [
				'type' => 'Emoji',
				'name' => ':' . $token . ':',
				'icon' => [
					'type' => 'Image',
					'url' => $this->imageUrl($token),
				],
			];
		}

		return $tags;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function entries(callable $filter): array
	{
		$entries = [];
		foreach ($this->catalog->all() as $emoji) {
			if (!$filter($emoji)) {
				continue;
			}

			$entries[] = $this->entry($emoji);
		}

		return $entries;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function entry(CustomEmoji $emoji): array
	{
		$url = $this->imageUrl($emoji->shortcode);
		$entry = [
			'shortcode' => $emoji->shortcode,
			'url' => $url,
			'static_url' => $url,
			'visible_in_picker' => $emoji->visibleInPicker,
		];

		if ($emoji->category !== null) {
			$entry['category'] = $emoji->category;
		}

		return $entry;
	}

	private function baseUrl(): string
	{
		$url = $this->config->get(self::CONFIG_APP, self::CONFIG_URL, '');

		return is_string($url) ? rtrim(trim($url), '/') : '';
	}
}
