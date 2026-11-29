<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

use DateTimeImmutable;

/**
 * One viewer's resolved label trust for a single AT identity.
 *
 * Built once per read so a feed page does not query storage per item. It
 * carries the subscribed labeler DIDs, the concrete and wildcard preference
 * actions and the evaluation instant; {@see verdict()} is pure.
 */
final readonly class AtprotoViewerLabelPolicy
{
	public const DEFAULT_ACTION = AtprotoLabelAction::Warn;

	/**
	 * @param array<string, true>                    $labelerDids subscribed labeler DID set
	 * @param array<string, AtprotoLabelAction>      $preferences label value (or `*`) to action
	 */
	public function __construct(
		private array $labelerDids,
		private array $preferences,
		private DateTimeImmutable $now,
	) {
	}

	/**
	 * Resolves the effective labels for one projected item.
	 *
	 * Expired labels, labels outside the item's subject scope, labels from
	 * unsubscribed labelers and labels cancelled by a negation from the same
	 * labeler for the same value and subject are all ignored. The strictest
	 * preference among the surviving labels wins; a concrete preference
	 * beats the wildcard.
	 *
	 * @param list<AtprotoLabel> $labels
	 */
	public function verdict(array $labels, string $subjectUri, string $authorDid): AtprotoLabelVerdict
	{
		$negated = [];
		foreach ($labels as $label) {
			if ($label->negated) {
				$negated[$this->key($label)] = true;
			}
		}

		$effective = [];
		$action = AtprotoLabelAction::Ignore;
		foreach ($labels as $label) {
			if ($label->negated
				|| $label->isExpired($this->now)
				|| !$label->appliesTo($subjectUri, $authorDid)
				|| !isset($this->labelerDids[$label->labelerDid])
				|| isset($negated[$this->key($label)])
			) {
				continue;
			}

			$effective[] = $label;
			$action = AtprotoLabelAction::strictest(
				$action,
				$this->preferences[$label->value] ?? $this->preferences[AtprotoLabelPreference::WILDCARD]
					?? self::DEFAULT_ACTION,
			);
		}

		return new AtprotoLabelVerdict($action, $effective);
	}

	private function key(AtprotoLabel $label): string
	{
		return $label->labelerDid . '|' . $label->value . '|' . ($label->subject ?? '');
	}
}
