<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Protocol;

use AlohaSocial\Core\Protocol\Atproto\AtprotoRecord;
use AlohaSocial\Core\Protocol\Atproto\AtprotoRecordResolver;
use AlohaSocial\Core\Protocol\Atproto\AtprotoReplyBuilder;
use AlohaSocial\Core\Protocol\Atproto\AtprotoReplyException;
use AlohaSocial\Core\Protocol\Atproto\AtprotoReplyValidator;
use PHPUnit\Framework\TestCase;

final class AtprotoReplyBuilderTest extends TestCase
{
	private const PDS = 'https://pds.example';

	private const DID = 'did:plc:alice';

	private const ROOT = 'at://did:plc:alice/app.bsky.feed.post/root1';

	private const MID = 'at://did:plc:alice/app.bsky.feed.post/mid1';

	private const PARENT = 'at://did:plc:alice/app.bsky.feed.post/parent1';

	public function testAReplyToATopLevelPostUsesItAsRoot(): void
	{
		$records = $this->records([
			self::PARENT => new AtprotoRecord(self::PARENT, 'bafy-parent', ['text' => 'root']),
		]);

		$ref = (new AtprotoReplyBuilder($records))->build(self::PDS, self::PARENT);

		self::assertSame([
			'root' => ['uri' => self::PARENT, 'cid' => 'bafy-parent'],
			'parent' => ['uri' => self::PARENT, 'cid' => 'bafy-parent'],
		], $ref->toArray());
		self::assertSame([self::PARENT], $records->requested);
	}

	public function testAReplyToAReplyInheritsTheVerifiedRoot(): void
	{
		$records = $this->records([
			self::ROOT => new AtprotoRecord(self::ROOT, 'bafy-root', ['text' => 'root']),
			self::MID => new AtprotoRecord(self::MID, 'bafy-mid', [
				'text' => 'a reply',
				'reply' => $this->reply(self::ROOT, 'bafy-root', self::ROOT, 'bafy-root'),
			]),
			self::PARENT => new AtprotoRecord(self::PARENT, 'bafy-parent', [
				'text' => 'a deeper reply',
				'reply' => $this->reply(self::ROOT, 'bafy-root', self::MID, 'bafy-mid'),
			]),
		]);

		$ref = (new AtprotoReplyBuilder($records))->build(self::PDS, self::PARENT);

		self::assertSame([
			'root' => ['uri' => self::ROOT, 'cid' => 'bafy-root'],
			'parent' => ['uri' => self::PARENT, 'cid' => 'bafy-parent'],
		], $ref->toArray());
		self::assertSame([self::PARENT, self::MID, self::ROOT], $records->requested);
	}

	public function testAnUnresolvableParentIsRefused(): void
	{
		$this->expectException(AtprotoReplyException::class);

		try {
			(new AtprotoReplyBuilder($this->records([])))->build(self::PDS, self::PARENT);
		} catch (AtprotoReplyException $exception) {
			self::assertSame(AtprotoReplyException::PARENT_UNRESOLVABLE, $exception->reason);

			throw $exception;
		}
	}

	public function testAParentThatIsNotAPostIsRefused(): void
	{
		$profile = 'at://did:plc:alice/app.bsky.actor.profile/self';
		$records = $this->records([
			$profile => new AtprotoRecord($profile, 'bafy-profile', ['displayName' => 'Alice']),
		]);

		$this->expectException(AtprotoReplyException::class);

		try {
			(new AtprotoReplyBuilder($records))->build(self::PDS, $profile);
		} catch (AtprotoReplyException $exception) {
			self::assertSame(AtprotoReplyException::TARGET_INVALID, $exception->reason);

			throw $exception;
		}
	}

	public function testAMalformedReplyBlockIsRefused(): void
	{
		$records = $this->records([
			// The root reference has no CID: the block is not a valid reply.
			self::PARENT => new AtprotoRecord(self::PARENT, 'bafy-parent', [
				'reply' => [
					'root' => ['uri' => self::ROOT],
					'parent' => ['uri' => self::ROOT, 'cid' => 'bafy-root'],
				],
			]),
		]);

		$this->expectException(AtprotoReplyException::class);

		try {
			(new AtprotoReplyBuilder($records))->build(self::PDS, self::PARENT);
		} catch (AtprotoReplyException $exception) {
			self::assertSame(AtprotoReplyException::MALFORMED, $exception->reason);

			throw $exception;
		}
	}

	public function testAnUnresolvableAncestorIsRefused(): void
	{
		$records = $this->records([
			self::PARENT => new AtprotoRecord(self::PARENT, 'bafy-parent', [
				'reply' => $this->reply(self::ROOT, 'bafy-root', self::MID, 'bafy-mid'),
			]),
			// self::MID is missing from the PDS.
		]);

		$this->expectException(AtprotoReplyException::class);

		try {
			(new AtprotoReplyBuilder($records))->build(self::PDS, self::PARENT);
		} catch (AtprotoReplyException $exception) {
			self::assertSame(AtprotoReplyException::TARGET_UNRESOLVABLE, $exception->reason);

			throw $exception;
		}
	}

	public function testAChainThatDoesNotEndAtTheDeclaredRootIsRefused(): void
	{
		$other = 'at://did:plc:alice/app.bsky.feed.post/other1';
		$records = $this->records([
			self::PARENT => new AtprotoRecord(self::PARENT, 'bafy-parent', [
				'reply' => $this->reply(self::ROOT, 'bafy-root', self::MID, 'bafy-mid'),
			]),
			self::MID => new AtprotoRecord(self::MID, 'bafy-mid', [
				'reply' => $this->reply(self::ROOT, 'bafy-root', $other, 'bafy-other'),
			]),
			$other => new AtprotoRecord($other, 'bafy-other', ['text' => 'a different root']),
		]);

		$this->expectException(AtprotoReplyException::class);

		try {
			(new AtprotoReplyBuilder($records))->build(self::PDS, self::PARENT);
		} catch (AtprotoReplyException $exception) {
			self::assertSame(AtprotoReplyException::ROOT_MISMATCH, $exception->reason);

			throw $exception;
		}
	}

	public function testACycleInTheAncestorsIsRefused(): void
	{
		$records = $this->records([
			self::PARENT => new AtprotoRecord(self::PARENT, 'bafy-parent', [
				'reply' => $this->reply(self::ROOT, 'bafy-root', self::MID, 'bafy-mid'),
			]),
			self::MID => new AtprotoRecord(self::MID, 'bafy-mid', [
				'reply' => $this->reply(self::ROOT, 'bafy-root', self::PARENT, 'bafy-parent'),
			]),
		]);

		$this->expectException(AtprotoReplyException::class);

		try {
			(new AtprotoReplyBuilder($records))->build(self::PDS, self::PARENT);
		} catch (AtprotoReplyException $exception) {
			self::assertSame(AtprotoReplyException::CYCLE, $exception->reason);

			throw $exception;
		}
	}

	public function testAnAncestorChainDeeperThanTheBoundIsRefused(): void
	{
		// One more hop than the shared walk allows: root plus
		// MAX_ANCESTOR_DEPTH + 1 replies.
		$answers = [];
		$previous = null;
		$previousCid = null;
		$count = AtprotoReplyValidator::MAX_ANCESTOR_DEPTH + 2;
		for ($index = $count - 1; $index >= 0; --$index) {
			$rkey = 'deep' . $index;
			$uri = 'at://' . self::DID . '/app.bsky.feed.post/' . $rkey;
			$cid = 'bafy-deep-' . $index;
			$record = ['text' => 'post ' . $index];
			if ($previous !== null) {
				$record['reply'] = $this->reply($previous, $previousCid, $previous, $previousCid);
			}

			$answers[$uri] = new AtprotoRecord($uri, $cid, $record);
			$previous = $uri;
			$previousCid = $cid;
		}

		$leaf = 'at://' . self::DID . '/app.bsky.feed.post/deep0';

		$this->expectException(AtprotoReplyException::class);

		try {
			(new AtprotoReplyBuilder($this->records($answers)))->build(self::PDS, $leaf);
		} catch (AtprotoReplyException $exception) {
			self::assertSame(AtprotoReplyException::TOO_DEEP, $exception->reason);

			throw $exception;
		}
	}

	/**
	 * @return array{root: array{uri: string, cid: string}, parent: array{uri: string, cid: string}}
	 */
	private function reply(string $rootUri, string $rootCid, string $parentUri, string $parentCid): array
	{
		return [
			'root' => ['uri' => $rootUri, 'cid' => $rootCid],
			'parent' => ['uri' => $parentUri, 'cid' => $parentCid],
		];
	}

	/**
	 * @param array<string, AtprotoRecord> $answers
	 */
	private function records(array $answers): AtprotoRecordResolver
	{
		return new class ($answers) implements AtprotoRecordResolver {
			/** @var list<string> */
			public array $requested = [];

			/**
			 * @param array<string, AtprotoRecord> $answers
			 */
			public function __construct(
				private readonly array $answers,
			) {
			}

			public function getRecord(string $pdsUrl, string $uri): ?AtprotoRecord
			{
				$this->requested[] = $uri;

				return $this->answers[$uri] ?? null;
			}
		};
	}
}
