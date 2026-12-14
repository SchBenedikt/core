<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\Atproto\Repository;

use UnexpectedValueException;

/**
 * Read-only traversal of an AT Protocol Merkle Search Tree.
 *
 * The tree is content addressed, so every lookup and full walk verifies the
 * block CID first. A cycle, a missing block, an out-of-range key or a child
 * from the same or a higher layer is refused instead of silently returning a
 * partial record set.
 */
final class Mst
{
	/** @var array<string, MstNode> */
	private array $nodes = [];

	/** @var array<string, string> blocks created by the running update */
	private array $updatedBlocks = [];

	/** @var \Closure(string): ?string */
	private \Closure $loadBlock;

	/**
	 * @param array<string, string> $blocks keyed by CID string
	 */
	public function __construct(
		private readonly Cid $root,
		array $blocks,
	) {
		$this->loadBlock = static fn (string $cid): ?string => $blocks[$cid] ?? null;
	}

	/**
	 * A tree whose blocks are fetched on demand instead of being held as
	 * one map: proof paths and sync walks then load only the nodes they
	 * actually visit (the loader receives the CID string of each block
	 * the traversal reaches). The array constructor above stays for
	 * callers that already decoded a whole archive (repository import).
	 *
	 * @param callable(string): ?string $loader
	 */
	public static function withBlockLoader(Cid $root, callable $loader): self
	{
		$mst = new self($root, []);
		$mst->loadBlock = \Closure::fromCallable($loader);

		return $mst;
	}

	private function bytes(string $cid): ?string
	{
		// Nodes created earlier in this update are not in the loader's
		// store yet; split/merge legitimately re-reads them.
		return $this->updatedBlocks[$cid] ?? ($this->loadBlock)($cid);
	}

	public function root(): Cid
	{
		return $this->root;
	}

	public function lookup(string $key): ?Cid
	{
		MstKey::assertValid($key);

		$cid = $this->root;
		$visited = [];
		for ($depth = 0; $depth <= 256; ++$depth) {
			$node = $this->node($cid);
			if (isset($visited[$cid->toString()])) {
				throw new UnexpectedValueException('The MST contains a cycle.');
			}
			$visited[$cid->toString()] = true;

			if ($node->entries === []) {
				if ($node->left === null) {
					return null;
				}

				$cid = $node->left;

				continue;
			}

			$index = $this->firstAtOrAfter($node->entries, $key);
			if ($index !== null && $node->entries[$index]->key === $key) {
				return $node->entries[$index]->value;
			}

			$next = $index === null
				? $node->entries[count($node->entries) - 1]->right ?? null
				: ($index === 0 ? $node->left : $node->entries[$index - 1]->right);

			if ($next === null) {
				return null;
			}

			$cid = $next;
		}

		throw new UnexpectedValueException('The MST is deeper than the supported limit.');
	}

	/**
	 * Return the encoded MST blocks needed to prove the value at a key.
	 *
	 * @return array<string, string> blocks keyed by CID string
	 */
	public function proofPath(string $key): array
	{
		MstKey::assertValid($key);
		$cid = $this->root;
		$proof = [];
		$visited = [];

		for ($depth = 0; $depth <= 256; ++$depth) {
			$id = $cid->toString();
			if (isset($visited[$id])) {
				throw new UnexpectedValueException('The MST contains a cycle.');
			}
			$visited[$id] = true;
			$bytes = $this->bytes($id);
			if ($bytes === null) {
				throw new UnexpectedValueException('The MST block ' . $id . ' is missing.');
			}
			$proof[$id] = $bytes;
			$node = $this->node($cid);

			if ($node->entries === []) {
				if ($node->left === null) {
					return [];
				}
				$cid = $node->left;
				continue;
			}

			$index = $this->firstAtOrAfter($node->entries, $key);
			if ($index !== null && $node->entries[$index]->key === $key) {
				return $proof;
			}
			$next = $index === null
				? $node->entries[count($node->entries) - 1]->right ?? null
				: ($index === 0 ? $node->left : $node->entries[$index - 1]->right);
			if ($next === null) {
				return [];
			}
			$cid = $next;
		}

		throw new UnexpectedValueException('The MST is deeper than the supported limit.');
	}

	/**
	 * Apply key changes to this tree without rebuilding it wholesale.
	 *
	 * Each change is a persistent treap split/merge by key (heap priority
	 * is the node layer, inorder is key order), so an update loads only
	 * the nodes on the touched paths through the block loader and creates
	 * only the nodes on those paths — the previous full-rebuild loaded
	 * every record and re-encoded every node per commit. The result is
	 * required to be identical to a full MstBuilder build of the final
	 * key set (the builder test-suite property-checks this): child
	 * pointers always target a node exactly one layer below the parent,
	 * with empty structural nodes filling layer gaps, and the root sits
	 * at the highest remaining key layer.
	 *
	 * @param array<string, ?Cid> $changes key to new value CID, or null to delete
	 *
	 * @return array{root: Cid, blocks: array<string, string>} new root and only the blocks created along the touched paths
	 */
	public function updated(array $changes): array
	{
		$this->updatedBlocks = [];
		$keys = [];
		foreach (array_keys($changes) as $key) {
			MstKey::assertValid($key);
			$keys[] = $key;
		}
		usort($keys, static fn (string $left, string $right): int => strcmp($left, $right));

		$root = $this->rootTuple();
		foreach ($keys as $key) {
			$root = $this->updateOne($root, $key, $changes[$key]);
		}
		$finalRoot = $this->finalizeRoot($root);

		return ['root' => $finalRoot, 'blocks' => $this->pruneUpdatedBlocks($finalRoot)];
	}

	/**
	 * Drop blocks created along the way that the final tree does not
	 * reference (split/merge intermediates): only nodes reachable from
	 * the final root through newly created blocks are returned, so the
	 * repository block store never accumulates orphan nodes per commit.
	 * Descent stops at pre-existing blocks — their subtrees are intact.
	 *
	 * @return array<string, string>
	 */
	private function pruneUpdatedBlocks(Cid $root): array
	{
		$kept = [];
		$stack = [$root->toString()];
		while ($stack !== []) {
			$cid = array_pop($stack);
			if (isset($kept[$cid]) || !isset($this->updatedBlocks[$cid])) {
				continue;
			}
			$kept[$cid] = $this->updatedBlocks[$cid];
			$node = MstNode::decode(Cid::fromString($cid), $this->updatedBlocks[$cid]);
			if ($node->left !== null) {
				$stack[] = $node->left->toString();
			}
			foreach ($node->entries as $entry) {
				if ($entry->right !== null) {
					$stack[] = $entry->right->toString();
				}
			}
		}

		return $kept;
	}

	/** @return array{cid: Cid, layer: int} */
	private function rootTuple(): array
	{
		$node = $this->node($this->root);

		return [
			'cid' => $this->root,
			'layer' => $node->entries === [] ? -1 : MstKey::layer($node->entries[0]->key),
		];
	}

	/** @return array{cid: Cid, layer: int}|null */
	private function childTuple(?Cid $cid, int $layer): ?array
	{
		return $cid === null ? null : ['cid' => $cid, 'layer' => $layer];
	}

	/**
	 * @param array{cid: Cid, layer: int}|null $tuple
	 */
	private function cidOf(?array $tuple): ?Cid
	{
		return $tuple['cid'] ?? null;
	}

	/**
	 * Build (and register) a node from already-normalized children: the
	 * left child and every entry right child must sit exactly one layer
	 * below $layer or be absent.
	 *
	 * @param array{cid: Cid, layer: int}|null $left
	 * @param list<MstEntry>                    $entries
	 *
	 * @return array{cid: Cid, layer: int}
	 */
	private function makeNode(?array $left, array $entries, int $layer): array
	{
		$node = MstNode::fromParts($left['cid'] ?? null, $entries);
		$this->updatedBlocks[$node->cid->toString()] ??= $node->encode();

		return ['cid' => $node->cid, 'layer' => $layer];
	}

	/**
	 * Pad a subtree up to exactly $layer with empty structural nodes, the
	 * same filler nodes the builder emits for layer gaps. A subtree
	 * already above $layer would break the child-layer invariant and is
	 * refused.
	 *
	 * @param  array{cid: Cid, layer: int}|null $tuple
	 * @return array{cid: Cid, layer: int}|null
	 */
	private function wrapToLayer(?array $tuple, int $layer): ?array
	{
		if ($tuple === null || $tuple['layer'] === $layer) {
			return $tuple;
		}
		if ($tuple['layer'] > $layer) {
			throw new UnexpectedValueException('The MST subtree layer exceeds its parent layer.');
		}

		return $this->makeNode($this->wrapToLayer($tuple, $layer - 1), [], $layer);
	}

	/**
	 * Split a subtree into keys below $key and keys at or above it. The
	 * key's layer is passed in because the exclusive-bound call in
	 * updateOne appends a NUL byte that is not a valid key itself.
	 *
	 * @param  array{cid: Cid, layer: int}|null $tuple
	 * @return array{0: array{cid: Cid, layer: int}|null, 1: array{cid: Cid, layer: int}|null}
	 */
	private function split(?array $tuple, string $key, int $keyLayer): array
	{
		if ($tuple === null) {
			return [null, null];
		}
		$layer = $tuple['layer'];
		$node = $this->node($tuple['cid']);

		if ($node->entries === []) {
			[$less, $greater] = $this->split($this->childTuple($node->left, $layer - 1), $key, $keyLayer);

			return [$this->wrapToLayer($less, $layer), $this->wrapToLayer($greater, $layer)];
		}

		$index = $this->firstAtOrAfter($node->entries, $key);
		if ($keyLayer === $layer && $index !== null && $node->entries[$index]->key === $key) {
			$entry = $node->entries[$index];
			$less = $index === 0
				? $this->childTuple($node->left, $layer - 1)
				: $this->makeNode(
					$this->childTuple($node->left, $layer - 1),
					array_slice($node->entries, 0, $index),
					$layer,
				);
			$greater = $index === count($node->entries) - 1
				? $this->childTuple($entry->right, $layer - 1)
				: $this->makeNode(
					$this->childTuple($entry->right, $layer - 1),
					array_slice($node->entries, $index + 1),
					$layer,
				);

			return [$less, $greater];
		}

		if ($index === 0) {
			[$less, $greaterChild] = $this->split($this->childTuple($node->left, $layer - 1), $key, $keyLayer);

			return [
				$less,
				$this->makeNode($this->wrapToLayer($greaterChild, $layer - 1), $node->entries, $layer),
			];
		}

		$owner = $index === null ? count($node->entries) - 1 : $index - 1;
		[$lessChild, $greaterChild] = $this->split(
			$this->childTuple($node->entries[$owner]->right, $layer - 1),
			$key,
			$keyLayer,
		);

		$lessEntries = $node->entries;
		$lessEntries[$owner] = new MstEntry(
			$lessEntries[$owner]->key,
			$lessEntries[$owner]->value,
			$this->cidOf($this->wrapToLayer($lessChild, $layer - 1)),
		);
		$less = $this->makeNode(
			$this->childTuple($node->left, $layer - 1),
			array_slice($lessEntries, 0, $owner + 1),
			$layer,
		);
		$greater = $owner === count($node->entries) - 1
			? $this->wrapToLayer($greaterChild, $layer)
			: $this->makeNode(
				$this->wrapToLayer($greaterChild, $layer - 1),
				array_slice($node->entries, $owner + 1),
				$layer,
			);

		return [$less, $greater];
	}

	/**
	 * Concatenate two subtrees whose keys are strictly ordered (every key
	 * in $a precedes every key in $b), treap-merge style by node layer.
	 *
	 * @param  array{cid: Cid, layer: int}|null $a
	 * @param  array{cid: Cid, layer: int}|null $b
	 * @return array{cid: Cid, layer: int}|null
	 */
	private function merge(?array $a, ?array $b): ?array
	{
		if ($a === null) {
			return $b;
		}
		if ($b === null) {
			return $a;
		}

		if ($a['layer'] > $b['layer']) {
			$nodeA = $this->node($a['cid']);
			if ($nodeA->entries === []) {
				$mergedLeft = $this->wrapToLayer(
					$this->merge($this->childTuple($nodeA->left, $a['layer'] - 1), $b),
					$a['layer'] - 1,
				);

				return $this->makeNode($mergedLeft, [], $a['layer']);
			}
			$last = count($nodeA->entries) - 1;
			$mergedRight = $this->wrapToLayer(
				$this->merge($this->childTuple($nodeA->entries[$last]->right, $a['layer'] - 1), $b),
				$a['layer'] - 1,
			);
			$entries = $nodeA->entries;
			$entries[$last] = new MstEntry($entries[$last]->key, $entries[$last]->value, $this->cidOf($mergedRight));

			return $this->makeNode($this->childTuple($nodeA->left, $a['layer'] - 1), $entries, $a['layer']);
		}

		if ($b['layer'] > $a['layer']) {
			$nodeB = $this->node($b['cid']);
			$mergedLeft = $this->wrapToLayer(
				$this->merge($a, $this->childTuple($nodeB->left, $b['layer'] - 1)),
				$b['layer'] - 1,
			);

			return $this->makeNode($mergedLeft, $nodeB->entries, $b['layer']);
		}

		// Equal layers: one node holding both entry lists, with the
		// boundary ranges (a's last right, b's left) merged between them.
		$layer = $a['layer'];
		$nodeA = $this->node($a['cid']);
		$nodeB = $this->node($b['cid']);
		$aLastChild = $nodeA->entries === []
			? $this->childTuple($nodeA->left, $layer - 1)
			: $this->childTuple($nodeA->entries[count($nodeA->entries) - 1]->right, $layer - 1);
		$middle = $this->wrapToLayer(
			$this->merge($aLastChild, $this->childTuple($nodeB->left, $layer - 1)),
			$layer - 1,
		);

		if ($nodeA->entries === []) {
			return $this->makeNode($middle, $nodeB->entries, $layer);
		}

		$entries = $nodeA->entries;
		$last = count($entries) - 1;
		$entries[$last] = new MstEntry($entries[$last]->key, $entries[$last]->value, $this->cidOf($middle));
		foreach ($nodeB->entries as $entry) {
			$entries[] = $entry;
		}

		return $this->makeNode($this->childTuple($nodeA->left, $layer - 1), $entries, $layer);
	}

	/**
	 * One key insert/update/delete via split, isolate, merge. The
	 * exclusive upper bound appends a NUL byte, which no valid key can
	 * contain, so the second split isolates exactly the one entry.
	 *
	 * @param array{cid: Cid, layer: int}|null $root
	 *
	 * @return array{cid: Cid, layer: int}|null
	 */
	private function updateOne(?array $root, string $key, ?Cid $value): ?array
	{
		$keyLayer = MstKey::layer($key);
		[$less, $ge] = $this->split($root, $key, $keyLayer);
		[, $greater] = $this->split($ge, $key . "\x00", $keyLayer);

		if ($value === null) {
			return $this->merge($less, $greater);
		}

		$mid = $this->makeNode(null, [new MstEntry($key, $value, null)], $keyLayer);

		return $this->merge($this->merge($less, $mid), $greater);
	}

	/**
	 * The builder's root is the highest remaining key layer: descend
	 * past empty structural roots, and materialize the canonical empty
	 * node when the last key disappeared.
	 *
	 * @param array{cid: Cid, layer: int}|null $root
	 */
	private function finalizeRoot(?array $root): Cid
	{
		while ($root !== null) {
			$node = $this->node($root['cid']);
			if ($node->entries !== [] || $node->left === null) {
				break;
			}
			$root = $this->childTuple($node->left, $root['layer'] - 1);
		}

		if ($root === null) {
			$empty = MstNode::fromParts(null, []);
			$this->updatedBlocks[$empty->cid->toString()] ??= $empty->encode();

			return $empty->cid;
		}

		return $root['cid'];
	}

	/**
	 * @return array<string, Cid>
	 */
	public function all(): array
	{
		$records = [];
		$this->walk($this->root, null, null, null, $records, []);

		ksort($records, SORT_STRING);

		return $records;
	}

	/**
	 * @param array<string, Cid> $records
	 * @param array<string, true> $path
	 */
	private function walk(
		Cid $cid,
		?string $minimum,
		?string $maximum,
		?int $parentLayer,
		array &$records,
		array $path,
	): void {
		$id = $cid->toString();
		if (isset($path[$id])) {
			throw new UnexpectedValueException('The MST contains a cycle.');
		}

		$path[$id] = true;
		$node = $this->node($cid);
		$entries = $node->entries;
		$layer = $entries === [] ? null : MstKey::layer($entries[0]->key);

		if ($layer !== null) {
			foreach ($entries as $entry) {
				if (MstKey::layer($entry->key) !== $layer) {
					throw new UnexpectedValueException('An MST node mixes keys from different layers.');
				}
			}
		}

		if ($parentLayer !== null && $layer !== null && $layer >= $parentLayer) {
			throw new UnexpectedValueException('An MST child must be on a lower layer than its parent.');
		}

		if ($entries === [] && $node->left === null && $parentLayer !== null) {
			throw new UnexpectedValueException('An empty MST child must point to a subtree or hold a key.');
		}

		if ($node->left !== null) {
			$first = $entries[0]->key ?? $maximum;
			$this->walk($node->left, $minimum, $first, $layer, $records, $path);
		}

		foreach ($entries as $index => $entry) {
			if (($minimum !== null && strcmp($entry->key, $minimum) <= 0)
				|| ($maximum !== null && strcmp($entry->key, $maximum) >= 0)) {
				throw new UnexpectedValueException('An MST key falls outside its subtree range.');
			}

			if (isset($records[$entry->key])) {
				throw new UnexpectedValueException('The MST contains a duplicate key.');
			}

			$records[$entry->key] = $entry->value;
			$next = $entries[$index + 1]->key ?? $maximum;
			if ($entry->right !== null) {
				$this->walk($entry->right, $entry->key, $next, $layer, $records, $path);
			}
		}
	}

	private function node(Cid $cid): MstNode
	{
		$key = $cid->toString();
		if (isset($this->nodes[$key])) {
			return $this->nodes[$key];
		}

		$bytes = $this->bytes($key);
		if ($bytes === null) {
			throw new UnexpectedValueException('The MST block ' . $key . ' is missing.');
		}

		return $this->nodes[$key] = MstNode::decode($cid, $bytes);
	}

	/**
	 * @param list<MstEntry> $entries
	 */
	private function firstAtOrAfter(array $entries, string $key): ?int
	{
		$low = 0;
		$high = count($entries);

		while ($low < $high) {
			$middle = intdiv($low + $high, 2);
			if (strcmp($entries[$middle]->key, $key) < 0) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}

		return $low < count($entries) ? $low : null;
	}
}
