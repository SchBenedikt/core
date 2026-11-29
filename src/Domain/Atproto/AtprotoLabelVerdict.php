<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use InvalidArgumentException;

use function array_is_list;
use function array_map;

/**
 * The effective label decision for one projected item and one viewer.
 *
 * `labels` are the positive, unexpired, in-scope labels from labelers the
 * viewer subscribes to after negations were resolved; `action` is the
 * strictest preference any of them maps to. An empty label list always
 * means `ignore`.
 */
final readonly class AtprotoLabelVerdict
{
	/**
	 * @param list<AtprotoLabel> $labels
	 */
	public function __construct(
		public AtprotoLabelAction $action,
		public array $labels = [],
	) {
		if (!array_is_list($labels)) {
			throw new InvalidArgumentException('A label verdict needs a list of labels.');
		}

		foreach ($labels as $label) {
			if (!$label instanceof AtprotoLabel) {
				throw new InvalidArgumentException('A label verdict contains a non-label value.');
			}
		}

		if ($labels === [] && $action !== AtprotoLabelAction::Ignore) {
			throw new InvalidArgumentException('A label verdict without labels cannot act.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'action' => $this->action->value,
			'labels' => array_map(
				static fn (AtprotoLabel $label): array => [
					'value' => $label->value,
					'src' => $label->labelerDid,
					'subject' => $label->subject,
					'expires_at' => $label->expiresAt?->format(DATE_ATOM),
				],
				$this->labels,
			),
		];
	}
}
