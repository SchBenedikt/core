<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto;

/**
 * Builds a reply reference from a parent AT URI.
 *
 * The parent is read with `getRecord` because its CID cannot be derived from
 * the URI. A bounded ancestor walk then verifies the thread the parent claims
 * to belong to: every ancestor must be a readable feed post, the walk must
 * not revisit a record, it stops after `AtprotoReplyValidator::MAX_ANCESTOR_DEPTH`
 * hops, and the chain's top must be the root the parent declared. Only then
 * is the root reference — with the CID the walk verified — inherited, so a
 * deep thread keeps one root instead of re-rooting at the direct parent. A
 * parent, ancestor or root that the PDS cannot return, or a chain that loops,
 * is a refusal, never a guessed reference.
 */
final class AtprotoReplyBuilder
{
	public function __construct(
		private readonly AtprotoRecordResolver $records,
	) {
	}

	/**
	 * @throws AtprotoReplyException
	 */
	public function build(string $pdsUrl, string $parentUri): AtprotoReplyRef
	{
		$parent = $this->records->getRecord($pdsUrl, $parentUri);
		if ($parent === null) {
			throw new AtprotoReplyException(
				AtprotoReplyException::PARENT_UNRESOLVABLE,
				'The reply parent could not be read from the PDS.',
			);
		}

		$this->assertPost($parent);

		$parentReply = AtprotoReplyValidator::references($parent->record);
		if ($parentReply === null) {
			return new AtprotoReplyRef($parent->uri, $parent->cid, $parent->uri, $parent->cid);
		}

		$rootUri = $parentReply['rootUri'];
		$top = $this->walkToRoot($pdsUrl, $parent, $rootUri);

		return new AtprotoReplyRef($top->uri, $top->cid, $parent->uri, $parent->cid);
	}

	/**
	 * Follows `reply.parent` links upward until a record without a reply —
	 * the thread root — proving the declared root is the real chain top.
	 *
	 * @throws AtprotoReplyException
	 */
	private function walkToRoot(string $pdsUrl, AtprotoRecord $parent, string $declaredRootUri): AtprotoRecord
	{
		$seen = [$parent->uri => true];
		$current = $parent;

		for ($depth = 0; $depth <= AtprotoReplyValidator::MAX_ANCESTOR_DEPTH; ++$depth) {
			$refs = AtprotoReplyValidator::references($current->record);
			if ($refs === null) {
				if ($current->uri !== $declaredRootUri) {
					throw new AtprotoReplyException(
						AtprotoReplyException::ROOT_MISMATCH,
						'The reply chain does not end at the root the parent declared.',
					);
				}

				return $current;
			}

			$nextUri = $refs['parentUri'];
			if (isset($seen[$nextUri])) {
				throw new AtprotoReplyException(
					AtprotoReplyException::CYCLE,
					'The reply ancestors contain a cycle.',
				);
			}
			$seen[$nextUri] = true;

			$next = $this->records->getRecord($pdsUrl, $nextUri);
			if ($next === null) {
				throw new AtprotoReplyException(
					AtprotoReplyException::TARGET_UNRESOLVABLE,
					'A reply ancestor could not be read from the PDS.',
				);
			}

			$this->assertPost($next);
			$current = $next;
		}

		throw new AtprotoReplyException(
			AtprotoReplyException::TOO_DEEP,
			'The reply chain is deeper than ' . AtprotoReplyValidator::MAX_ANCESTOR_DEPTH . ' posts.',
		);
	}

	/**
	 * @throws AtprotoReplyException
	 */
	private function assertPost(AtprotoRecord $record): void
	{
		if (!AtprotoReplyValidator::isPostUri($record->uri)) {
			throw new AtprotoReplyException(
				AtprotoReplyException::TARGET_INVALID,
				'A reply target must be an app.bsky.feed.post record.',
			);
		}
	}
}
