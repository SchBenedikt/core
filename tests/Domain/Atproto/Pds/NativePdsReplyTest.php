<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Domain\Atproto\Pds;

use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsError;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Security\OpenSslSecretBox;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The reply root/parent invariants a native PDS enforces on every feed post
 * write: a reply must name existing post ancestors, the ancestor walk must be
 * acyclic and bounded, and a fully local chain must end at the declared root.
 */
final class NativePdsReplyTest extends TestCase
{
	private const COLLECTION = 'app.bsky.feed.post';

	private NativePdsService $service;

	private string $did = '';

	protected function setUp(): void
	{
		$this->service = new NativePdsService(
			new ArrayConfig(['social' => [
				'atproto.pds.enabled' => 'true',
				'atproto.pds.public_url' => 'https://pds.example',
				'atproto.pds.handle_domain' => 'pds.example',
			]]),
			new InMemoryPdsRepository(),
			OpenSslSecretBox::fromBase64Key(OpenSslSecretBox::generateKey()),
			new FrozenClock(new DateTimeImmutable('2026-11-29T00:00:00Z')),
		);

		$this->did = (string) $this->service->createIdentity('alice')['did'];
	}

	public function testAReplyToAnExistingPostIsAccepted(): void
	{
		$root = $this->create('root', $this->post('root'));
		$reply = $this->create('reply', $this->post('a reply', $this->reply($root)));

		self::assertSame('valid', $reply['validationStatus']);
		self::assertSame($this->uri('reply'), $reply['uri']);
	}

	public function testAReplyToAMissingParentIsRefused(): void
	{
		$ghost = $this->ref('ghost', 'bafyghost');

		$this->expectPdsErrorContaining('does not exist');

		$this->service->createRecord('alice', $this->input('reply', $this->post(
			'a reply',
			['root' => $ghost, 'parent' => $ghost],
		)));
	}

	public function testAReplyWhoseRootIsNotTheChainTopIsRefused(): void
	{
		$declared = $this->create('declared', $this->post('declared root'));
		$actual = $this->create('actual', $this->post('actual root'));
		$mid = $this->create('mid', $this->post('mid', $this->reply($actual)));

		// `mid`'s chain ends at `actual`; claiming `declared` as root fails.
		$this->expectPdsErrorContaining('declared root');

		$this->service->createRecord('alice', $this->input('bad', $this->post(
			'bad',
			['root' => $this->refOf($declared), 'parent' => $this->refOf($mid)],
		)));
	}

	public function testRetargetingAPostIntoACycleIsRefused(): void
	{
		$first = $this->create('first', $this->post('first'));
		$second = $this->create('second', $this->post('second', $this->reply($first)));

		// Moving `first` under `second` would make first -> second -> first.
		$this->expectPdsErrorContaining('cycle');

		$this->service->putRecord('alice', $this->input('first', $this->post(
			'first retargeted',
			$this->reply($second),
		)));
	}

	public function testANewReplyCannotTargetADeletedAncestor(): void
	{
		$root = $this->create('root', $this->post('root'));
		$this->create('reply', $this->post('reply', $this->reply($root)));

		// Deleting the ancestor stays allowed — legitimate thread cleanup —
		// but nothing new may attach to it afterwards.
		$this->service->deleteRecord('alice', [
			'collection' => self::COLLECTION,
			'rkey' => 'root',
		]);

		$this->expectPdsErrorContaining('does not exist');

		$this->service->createRecord('alice', $this->input('late', $this->post(
			'late reply',
			$this->reply($root),
		)));
	}

	public function testABatchMayCreateAndReplyInOneCommit(): void
	{
		$rootRef = $this->ref('batch-root', 'bafybatchroot');
		$reply = $this->post('batch reply', ['root' => $rootRef, 'parent' => $rootRef]);

		$result = $this->service->applyWrites('alice', [
			'writes' => [
				[
					'action' => 'create',
					'collection' => self::COLLECTION,
					'rkey' => 'batch-root',
					'value' => $this->post('root'),
				],
				[
					'action' => 'create',
					'collection' => self::COLLECTION,
					'rkey' => 'batch-reply',
					'value' => $reply,
				],
			],
		]);

		self::assertSame('valid', $result['validationStatus']);
	}

	public function testABatchReplyToARecordDeletedInTheSameBatchIsRefused(): void
	{
		$root = $this->create('batch-root', $this->post('root'));

		$this->expectPdsErrorContaining('does not exist');

		$this->service->applyWrites('alice', [
			'writes' => [
				[
					'action' => 'delete',
					'collection' => self::COLLECTION,
					'rkey' => 'batch-root',
				],
				[
					'action' => 'create',
					'collection' => self::COLLECTION,
					'rkey' => 'batch-reply',
					'value' => $this->post('reply', $this->reply($root)),
				],
			],
		]);
	}

	public function testABatchCannotCreateAMutualReplyCycle(): void
	{
		$this->expectPdsErrorContaining('cycle');

		$this->service->applyWrites('alice', [
			'writes' => [
				[
					'action' => 'create',
					'collection' => self::COLLECTION,
					'rkey' => 'cyc-a',
					'value' => $this->post('a', [
						'root' => $this->ref('cyc-b', 'bafyb'),
						'parent' => $this->ref('cyc-b', 'bafyb'),
					]),
				],
				[
					'action' => 'create',
					'collection' => self::COLLECTION,
					'rkey' => 'cyc-b',
					'value' => $this->post('b', [
						'root' => $this->ref('cyc-a', 'bafya'),
						'parent' => $this->ref('cyc-a', 'bafya'),
					]),
				],
			],
		]);
	}

	public function testAReplyBlockPointingOutsideTheFeedAudienceIsRefused(): void
	{
		$like = [
			'uri' => 'at://' . $this->did . '/app.bsky.feed.like/abc',
			'cid' => 'bafylike',
		];

		$this->expectPdsErrorContaining('feed post');

		$this->service->createRecord('alice', $this->input('bad', $this->post(
			'bad audience',
			['root' => $like, 'parent' => $like],
		)));
	}

	public function testAReplyToASelfIsRefused(): void
	{
		$self = $this->ref('selfish', 'bafyself');

		$this->expectPdsErrorContaining('itself');

		$this->service->createRecord('alice', $this->input('selfish', $this->post(
			'selfish',
			['root' => $self, 'parent' => $self],
		)));
	}

	/**
	 * @param array<string, mixed> $record
	 *
	 * @return array<string, mixed>
	 */
	private function create(string $rkey, array $record): array
	{
		return $this->service->createRecord('alice', $this->input($rkey, $record));
	}

	/**
	 * @param array<string, mixed> $recordResult
	 *
	 * @return array{root: array{uri: string, cid: string}, parent: array{uri: string, cid: string}}
	 */
	private function reply(array $recordResult): array
	{
		$ref = $this->refOf($recordResult);

		return ['root' => $ref, 'parent' => $ref];
	}

	/**
	 * @param array<string, mixed> $recordResult
	 *
	 * @return array{uri: string, cid: string}
	 */
	private function refOf(array $recordResult): array
	{
		return ['uri' => $recordResult['uri'], 'cid' => $recordResult['cid']];
	}

	private function ref(string $rkey, string $cid = 'bafyref'): array
	{
		return ['uri' => $this->uri($rkey), 'cid' => $cid];
	}

	private function uri(string $rkey): string
	{
		return 'at://' . $this->did . '/' . self::COLLECTION . '/' . $rkey;
	}

	/**
	 * @param array<string, mixed>|null $reply
	 *
	 * @return array<string, mixed>
	 */
	private function post(string $text, ?array $reply = null): array
	{
		$record = [
			'$type' => self::COLLECTION,
			'text' => $text,
			'createdAt' => '2026-11-29T00:00:00Z',
		];

		if ($reply !== null) {
			$record['reply'] = $reply;
		}

		return $record;
	}

	/**
	 * @param array<string, mixed> $record
	 *
	 * @return array<string, mixed>
	 */
	private function input(string $rkey, array $record): array
	{
		return [
			'collection' => self::COLLECTION,
			'rkey' => $rkey,
			'record' => $record,
		];
	}

	private function expectPdsErrorContaining(string $message): void
	{
		$this->expectException(PdsError::class);
		$this->expectExceptionMessageMatches('/' . preg_quote($message, '/') . '/i');
	}
}
