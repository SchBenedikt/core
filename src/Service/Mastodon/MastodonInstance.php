<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Mastodon;

use AlohaSocial\Core\Domain\Post\PostNotFoundException;
use AlohaSocial\Core\Service\EmojiService;
use AlohaSocial\Core\Service\Translation\TranslationFailedException;
use AlohaSocial\Core\Service\Translation\TranslationService;
use AlohaSocial\Core\Service\Translation\TranslationUnavailableException;
use AlohaSocial\Core\Service\Translation\UnsupportedTranslationLanguageException;

/**
 * Instance-level endpoints of the Mastodon compatibility API: instance
 * info, custom emojis and status translation. Extracted verbatim from
 * MastodonService; the enablement gate resolves through
 * MastodonSupport.
 */

final class MastodonInstance
{
	public function __construct(
		private readonly MastodonSupport $support,
		private readonly MastodonPresenter $presenter,
		private readonly ?EmojiService $emojis,
		private readonly ?TranslationService $translation,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function instance(): array
	{
		$this->support->requireEnabled();

		return $this->presenter->instance();
	}

	/**
	 * `GET {prefix}/custom_emojis` and `{prefix}/instance/custom_emojis`.
	 *
	 * The whole catalog is returned with each entry's `visible_in_picker`
	 * flag, matching Mastodon's contract: clients filter for their picker
	 * while rendering follows the shortcode wherever it is written.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function customEmojis(): array
	{
		$this->support->requireEnabled();

		return $this->emojis?->catalogEntries() ?? [];
	}

	/**
	 * Languages the configured translation provider advertises, in the
	 * Mastodon `translation_languages` shape. Empty when no provider exists.
	 *
	 * @return list<array{code: string, name: string}>
	 */
	public function translationLanguages(): array
	{
		$this->support->requireEnabled();

		return $this->translation?->languages() ?? [];
	}

	/**
	 * `POST /statuses/{id}/translate` in the Glitch-soc shape.
	 *
	 * Only local statuses are translated in this slice; remote object ids get
	 * the same 404 as an unknown status so the response reveals nothing.
	 *
	 * @return array{content: string}
	 */
	public function translateStatus(string $postId, string $targetLanguage, ?string $viewerId): array
	{
		$this->support->requireEnabled();
		if ($this->support->isRemoteObjectTarget($postId)) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		}
		if ($this->translation === null) {
			throw new MastodonRequestException(503, 'translation_unavailable', 'Translation is not configured on this instance.');
		}

		try {
			$result = $this->translation->translate($postId, $targetLanguage, $viewerId);
		} catch (PostNotFoundException) {
			throw new MastodonRequestException(404, 'not_found', 'Status not found.');
		} catch (UnsupportedTranslationLanguageException $exception) {
			throw new MastodonRequestException(422, 'unsupported_language', $exception->getMessage());
		} catch (TranslationFailedException) {
			throw new MastodonRequestException(502, 'translation_failed', 'The translation provider failed.');
		} catch (TranslationUnavailableException) {
			throw new MastodonRequestException(503, 'translation_unavailable', 'Translation is not configured on this instance.');
		}

		return ['content' => $this->presenter->html($result['content'])];
	}

}
