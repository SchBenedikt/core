<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Migration;

use AlohaSocial\Core\Domain\Atproto\AtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\AtprotoInboundSchema;
use AlohaSocial\Core\Domain\Atproto\AtprotoSyncCheckpoint;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsCommit;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsIdentity;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsKey;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsSchema;
use AlohaSocial\Core\Domain\Atproto\PdoAtprotoInboundRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Domain\Federation\InMemoryLocalActorProfileProvider;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\PdoPostRepository;
use AlohaSocial\Core\Domain\Post\Poll;
use AlohaSocial\Core\Domain\Post\PollOption;
use AlohaSocial\Core\Domain\Post\PollSchema;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Post\PostSchema;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Story\InMemoryStoryRepository;
use AlohaSocial\Core\Domain\Story\PdoStoryRepository;
use AlohaSocial\Core\Domain\Story\Story;
use AlohaSocial\Core\Domain\Story\StoryRepository;
use AlohaSocial\Core\Domain\Story\StorySchema;
use AlohaSocial\Core\Migration\CutoverAccountSource;
use AlohaSocial\Core\Migration\CutoverRunner;
use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Protocol\Atproto\Repository\DagCbor;
use AlohaSocial\Core\Support\Time;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The runner facade wires one port set into export/validate/import.
 * The round trip over the same repositories must validate and
 * re-import as all-skipped; a cross-world move must land the
 * state (post poll, story, checkpoint, PDS head) intact.
 */
final class CutoverRunnerTest extends TestCase
{
	/** @return array<string, array{0: bool}> */
	public static function worlds(): array
	{
		return ['in-memory' => [false], 'pdo' => [true]];
	}

	#[DataProvider('worlds')]
	public function testVerifyRoundTripOverTheSameWorld(bool $pdo): void
	{
		$world = $this->world($pdo);
		$this->seed($world);
		$runner = $this->runner($world);

		$roundTrip = $runner->verifyRoundTrip(Time::parse('2026-11-11T15:00:00Z'));

		self::assertTrue($roundTrip->passed());
		self::assertSame(0, $roundTrip->exitCode());
		self::assertTrue($roundTrip->validation->passed());
		self::assertTrue($roundTrip->import->accepted());
		self::assertSame(1, $roundTrip->import->skipped['posts'] ?? null);
		self::assertSame(1, $roundTrip->import->skipped['polls'] ?? null);
		self::assertSame(1, $roundTrip->import->skipped['stories'] ?? null);
		self::assertSame(1, $roundTrip->import->skipped['atproto_sync_checkpoints'] ?? null);
		self::assertSame(1, $roundTrip->import->skipped['atproto_pds_identities'] ?? null);
		self::assertSame(0, $roundTrip->import->imported['posts'] ?? null);
		foreach (['queue', 'activity_log', 'account_moves', 'followers'] as $section) {
			self::assertContains($section, $roundTrip->export->omittedSections, $section);
		}
		// Empty omitted sections are not deferred on the way back in:
		// the export carries them as empty v1 core sections.
		self::assertSame(['accounts'], $roundTrip->import->deferredSections);
	}

	#[DataProvider('worlds')]
	public function testExportThenImportIntoAFreshWorld(bool $pdo): void
	{
		$source = $this->world($pdo);
		$this->seed($source);
		$export = $this->runner($source)->export(Time::parse('2026-11-11T15:00:00Z'));

		$destination = $this->world($pdo);
		$import = $this->runner($destination)->import(
			$this->runner($source)->exportJson(Time::parse('2026-11-11T15:00:00Z')),
			'cutover.json',
		);

		self::assertTrue($import->accepted(), json_encode($import->conflicts, JSON_THROW_ON_ERROR));
		$post = $destination['posts']->find('post-1');
		self::assertNotNull($post);
		self::assertSame(4, $post->poll?->votesCount);
		self::assertCount(1, $destination['stories']->viewers('story-1'));
		self::assertSame(42, $destination['inbound']->checkpoint('relay')?->lastSequence);
		$sourceIdentity = $source['pds']->identityByDid('did:plc:alice');
		$destinationIdentity = $destination['pds']->identityByDid('did:plc:alice');
		self::assertNotNull($sourceIdentity);
		self::assertNotNull($destinationIdentity);
		self::assertSame($sourceIdentity->head?->toString(), $destinationIdentity->head?->toString());
		self::assertGreaterThan(0, $export->counts()['posts'] ?? 0);
	}

	public function testRunnerAcceptsAHostAccountSource(): void
	{
		$world = $this->world(false);
		$this->seed($world);

		$source = new class implements CutoverAccountSource {
			/**
			 * @return list<array{legacy_user_id: string, local_user_id: string, actor_url: string, key_id: string}>
			 */
			public function accountRows(): array
			{
				return [[
					'legacy_user_id' => 'alice',
					'local_user_id' => 'alice',
					'actor_url' => 'https://social.example/@alice',
					'key_id' => 'https://social.example/@alice#main-key',
				]];
			}

			/**
			 * @return list<string>
			 */
			public function localUserIds(): array
			{
				return ['alice'];
			}
		};

		$runner = new CutoverRunner(
			instanceUrl: 'https://social.example',
			accounts: $source,
			pds: $world['pds'],
			posts: $world['posts'],
			stories: $world['stories'],
			atprotoInbound: $world['inbound'],
		);

		$roundTrip = $runner->verifyRoundTrip(Time::parse('2026-11-11T15:00:00Z'));
		self::assertTrue($roundTrip->passed());
		self::assertSame('alice', $roundTrip->export->dataset['accounts'][0]['local_user_id']);
	}

	/**
	 * @return array{posts: PostRepository, stories: StoryRepository, pds: PdsRepository, inbound: AtprotoInboundRepository, profiles: InMemoryLocalActorProfileProvider, connection: ?Connection}
	 */
	private function world(bool $pdo): array
	{
		$profiles = new InMemoryLocalActorProfileProvider();
		if (!$pdo) {
			return [
				'posts' => new InMemoryPostRepository(),
				'stories' => new InMemoryStoryRepository(),
				'pds' => new InMemoryPdsRepository(),
				'inbound' => new InMemoryAtprotoInboundRepository(),
				'profiles' => $profiles,
				'connection' => null,
			];
		}
		$pdoConnection = new PDO('sqlite::memory:');
		$pdoConnection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$connection = new PdoConnection($pdoConnection);
		PostSchema::create($connection);
		PollSchema::create($connection);
		StorySchema::create($connection);
		PdsSchema::create($connection);
		AtprotoInboundSchema::create($connection);

		return [
			'posts' => new PdoPostRepository($connection),
			'stories' => new PdoStoryRepository($connection),
			'pds' => new PdoPdsRepository($connection),
			'inbound' => new PdoAtprotoInboundRepository($connection),
			'profiles' => $profiles,
			'connection' => $connection,
		];
	}

	/**
	 * @param array{posts: PostRepository, stories: StoryRepository, pds: PdsRepository, inbound: AtprotoInboundRepository, profiles: InMemoryLocalActorProfileProvider, connection: ?Connection} $world
	 */
	private function runner(array $world): CutoverRunner
	{
		return new CutoverRunner(
			instanceUrl: 'https://social.example',
			accounts: [[
				'legacy_user_id' => 'alice',
				'local_user_id' => 'alice',
				'actor_url' => 'https://social.example/@alice',
				'key_id' => 'https://social.example/@alice#main-key',
			]],
			pds: $world['pds'],
			atprotoSources: ['relay'],
			transactions: $world['connection'],
			posts: $world['posts'],
			stories: $world['stories'],
			profileProvider: $world['profiles'],
			profileWriter: $world['profiles'],
			atprotoInbound: $world['inbound'],
		);
	}

	/**
	 * @param array{posts: PostRepository, stories: StoryRepository, pds: PdsRepository, inbound: AtprotoInboundRepository, profiles: InMemoryLocalActorProfileProvider, connection: ?Connection} $world
	 */
	private function seed(array $world): void
	{
		$poll = new Poll([new PollOption('Yes', 3), new PollOption('No', 1)], false, false, Time::parse('2026-11-18T10:00:00Z'), 4, 4);
		$world['posts']->insert(new Post('post-1', 'alice', 'Hello from the old instance', Visibility::Public, Time::parse('2026-11-11T10:00:00Z'), poll: $poll));
		$world['stories']->insert(new Story('story-1', 'alice', true, 'https://social.example/stories/story-1', 'Harbour at dusk', Time::parse('2026-11-11T13:10:00Z'), Time::parse('2026-11-12T13:10:00Z'), remoteMediaUrl: 'https://social.example/media/story-1.webp'));
		$world['stories']->recordView('story-1', 'https://remote.example/users/bob', Time::parse('2026-11-11T13:20:00Z'));
		$world['inbound']->saveCheckpoint(new AtprotoSyncCheckpoint('relay', '3abc-cursor', 42, Time::parse('2026-11-11T14:35:00Z'), Time::parse('2026-11-11T14:36:00Z'), null, false, false));

		$did = 'did:plc:alice';
		$signing = new PdsKey('key-1', 'alice', $did, PdsKey::ROLE_SIGNING, 'sealed:key-1', '-----BEGIN PUBLIC KEY-----rest', 'zDnaKey1', true, '2026-11-11T14:40:00Z');
		$rotation = new PdsKey('key-2', 'alice', $did, PdsKey::ROLE_ROTATION, 'sealed:key-2', '-----BEGIN PUBLIC KEY-----rest', 'zDnaKey2', true, '2026-11-11T14:40:00Z');
		$dataCid = Cid::forData('data-blocks');
		$genesisBytes = DagCbor::encode(['did' => $did, 'version' => 3, 'prev' => null, 'rev' => 'rev1', 'data' => $dataCid->toString()]);
		$genesisCid = Cid::forData($genesisBytes);
		$identity = new PdsIdentity('alice', $did, 'alice.example', 'key-1', 'key-2', $genesisCid, 'rev1', 0, '2026-11-11T14:40:00Z', '2026-11-11T14:40:00Z');
		$genesis = new PdsCommit($did, $genesisCid, 0, 'rev1', $dataCid, null, 'key-1', $genesisBytes, '2026-11-11T14:42:00Z');
		$world['pds']->createIdentity($identity, $signing, $rotation, null, $genesis, [$dataCid->toString() => 'data-blocks']);
	}
}
