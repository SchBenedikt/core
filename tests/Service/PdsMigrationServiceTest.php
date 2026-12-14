<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsMigrationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\InMemoryPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsError;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigration;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationDirection;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationState;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Http\HttpClientException;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Platform\Storage\InMemoryBlobStore;
use AlohaSocial\Core\Protocol\Atproto\Repository\Bytes;
use AlohaSocial\Core\Protocol\Atproto\Repository\Car;
use AlohaSocial\Core\Protocol\Atproto\Repository\Cid;
use AlohaSocial\Core\Protocol\Atproto\Repository\DagCbor;
use AlohaSocial\Core\Security\OpenSslSecretBox;
use AlohaSocial\Core\Service\Atproto\PdsMigrationException;
use AlohaSocial\Core\Service\Atproto\PdsMigrationService;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\TestHostResolver;
use AlohaSocial\Core\Tests\Support\FakePdsDirectory;
use AlohaSocial\Core\Tests\Support\FakePdsPlcReader;
use PHPUnit\Framework\TestCase;

use function array_values;
use function base64_encode;
use function count;
use function hash;
use function json_encode;
use function parse_str;
use function parse_url;
use function random_bytes;
use function str_contains;
use function str_repeat;
use function strlen;

/**
 * The checkpointed move-in/move-out orchestration, exercised against two
 * in-memory PDS instances and a scripted peer transport.
 */
final class PdsMigrationServiceTest extends TestCase
{
	private const PDS_URL = 'https://pds.example';

	private const PEER = 'https://source.example';

	private FrozenClock $clock;

	private ArrayConfig $config;

	private InMemoryBlobStore $blobs;

	private InMemoryPdsRepository $sourceRepository;

	private InMemoryPdsRepository $destinationRepository;

	private NativePdsService $source;

	private NativePdsService $destination;

	private InMemoryPdsMigrationRepository $migrations;

	private FakeHttpClient $http;

	private FakePdsPlcReader $plc;

	private FakePdsDirectory $directory;

	private PdsMigrationService $service;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-29T12:00:00Z'));
		$this->config = new ArrayConfig(['social' => [
			'atproto.pds.enabled' => 'true',
			'atproto.pds.public_url' => self::PDS_URL,
			'atproto.pds.handle_domain' => 'pds.example',
		]]);
		$this->blobs = new InMemoryBlobStore();
		$this->sourceRepository = new InMemoryPdsRepository();
		$this->destinationRepository = new InMemoryPdsRepository();
		$this->source = new NativePdsService(
			$this->config,
			$this->sourceRepository,
			OpenSslSecretBox::fromBase64Key(OpenSslSecretBox::generateKey()),
			$this->clock,
			new InMemoryBlobStore(),
		);
		$this->directory = new FakePdsDirectory();
		$this->destination = new NativePdsService(
			$this->config,
			$this->destinationRepository,
			OpenSslSecretBox::fromBase64Key(OpenSslSecretBox::generateKey()),
			$this->clock,
			$this->blobs,
			$this->directory,
		);
		$this->migrations = new InMemoryPdsMigrationRepository();
		$this->http = new FakeHttpClient();
		$this->plc = new FakePdsPlcReader();

		$this->service = new PdsMigrationService(
			$this->config,
			$this->clock,
			$this->destination,
			$this->migrations,
			$this->http,
			$this->plc,
			$this->blobs,
			new FederationTargetGuard(new TestHostResolver(['source.example' => ['93.184.216.34']])),
		);
	}

	public function testMoveInImportsPreservesCidsAndVerifiesTheCutover(): void
	{
		$source = $this->seedSource(1);
		$this->queuePeer($source['car'], $source['blobs']);

		$migration = $this->service->beginMoveIn('local-1', [
			'did' => $source['did'],
			'handle' => 'alice.pds.example',
			'peer' => self::PEER,
		]);
		self::assertSame(PdsMigrationState::AwaitingConfirmation, $migration->state);
		self::assertSame(PdsMigrationDirection::MoveIn, $migration->direction);

		$confirmed = $this->service->confirm('local-1', $migration->id);
		self::assertSame('awaiting_plc_operation', $confirmed->step);
		self::assertTrue($confirmed->checkpoint['provisioned']);
		self::assertNotSame('', $confirmed->checkpoint['signing_key']);
		self::assertNotSame('', $confirmed->checkpoint['rotation_key']);

		// Before the signed operation arrives the move-in must not advance.
		$waiting = $this->service->advance('local-1', $migration->id);
		self::assertSame('awaiting_plc_operation', $waiting->step);

		// The directory resolves the DID document once the operation lands.
		$this->plc->documents[$source['did']] = $this->destination->resolveDid($source['did']);

		$done = $this->service->submitPlcOperation('local-1', $migration->id, $this->plcOperation($confirmed));

		self::assertSame(PdsMigrationState::Completed, $done->state);
		self::assertSame('done', $done->step);
		self::assertNotNull($done->checkpoint['verified_at'] ?? null);
		self::assertNotNull($done->checkpoint['plc_submitted_at'] ?? null);

		// The DID and handle moved; the repository now lives here.
		$identity = $this->destinationRepository->identityByDid($source['did']);
		self::assertNotNull($identity);
		self::assertSame('local-1', $identity->localUserId);
		self::assertSame('alice.pds.example', $identity->handle);

		// Record CIDs and blocks survived the CAR import untouched.
		$sourceRecords = array_values($this->sourceRepository->records($source['did']));
		$destinationRecords = array_values($this->destinationRepository->records($source['did']));
		self::assertCount(1, $sourceRecords);
		self::assertCount(1, $destinationRecords);
		self::assertSame($sourceRecords[0]->cid->toString(), $destinationRecords[0]->cid->toString());
		self::assertSame($sourceRecords[0]->cbor, $destinationRecords[0]->cbor);

		// Every referenced blob was fetched, verified by CID and stored.
		$blob = $source['blobs'][0];
		self::assertNotNull($this->destinationRepository->blob($source['did'], $blob['cid']));
		self::assertSame($blob['bytes'], $this->destination->getBlob($source['did'], $blob['cid'])['bytes']);
		self::assertSame([], $this->destination->listMissingBlobs('local-1', $source['did'])['blobs']);

		// Commits are signed with this PDS's key and visible on the firehose.
		$commits = $this->destinationRepository->commits($source['did']);
		self::assertGreaterThanOrEqual(2, count($commits));
		foreach ($commits as $commit) {
			self::assertNotSame('', $commit->signingKeyId);
		}
		$events = $this->destinationRepository->eventsAfter(0, 100);
		self::assertNotEmpty($events);
		foreach ($events as $event) {
			self::assertNotSame('', $event->commitCid);
			self::assertNotSame('', $event->rev);
		}

		// The staged operation is the one that was published, in order.
		$operations = $this->destinationRepository->plcOperations($source['did']);
		self::assertCount(1, $operations);
		self::assertSame(
			$done->checkpoint['plc_operation_cid'],
			$done->checkpoint['plc_submitted_cid'],
		);
		self::assertSame($operations[0]->cid->toString(), $done->checkpoint['plc_submitted_cid']);

		// The directory saw exactly the staged operation, published last.
		self::assertCount(1, $this->directory->submitted);
		self::assertSame(
			$done->checkpoint['plc_operation_cid'],
			$this->directory->submitted[0]->cid->toString(),
		);
	}

	public function testInterruptedMoveInResumesFromTheStoredCheckpoint(): void
	{
		$source = $this->seedSource(2, 'source-user', 'alice.source.example');

		$migration = $this->service->beginMoveIn('local-1', [
			'did' => $source['did'],
			'peer' => self::PEER,
		]);
		$confirmed = $this->service->confirm('local-1', $migration->id);

		// The repository CAR arrives, the first blob fetch succeeds and the
		// second dies on the wire; the migration fails with its cursor stored.
		$this->http->queueResponse(new HttpResponse(
			200,
			['content-type' => 'application/vnd.ipld.car'],
			$source['car'],
		));
		$this->http->queueResponseFactory($this->blobFactory($source['blobs']));
		$this->http->queueTransportFailure(new HttpClientException('connection reset'));

		try {
			$this->service->submitPlcOperation('local-1', $migration->id, $this->plcOperation($confirmed));
			self::fail('The interrupted transfer should have failed the migration.');
		} catch (PdsMigrationException $e) {
			self::assertSame(502, $e->status);
		}

		$failed = $this->service->show('local-1', $migration->id);
		self::assertSame(PdsMigrationState::Failed, $failed->state);
		self::assertNotNull($failed->lastError);
		self::assertSame('blobs', $failed->step);
		self::assertSame(1, $failed->checkpoint['blobs_transferred']);
		self::assertNotNull($failed->checkpoint['blob_cursor']);

		// Resume: only the still-missing blob is fetched; nothing restarts.
		$this->http->queueResponseFactory($this->blobFactory($source['blobs']));
		$this->plc->documents[$source['did']] = $this->destination->resolveDid($source['did']);

		$done = $this->service->advance('local-1', $migration->id);
		self::assertSame(PdsMigrationState::Completed, $done->state);

		self::assertCount(1, $this->destinationRepository->records($source['did']));
		foreach ($source['blobs'] as $blob) {
			self::assertNotNull($this->destinationRepository->blob($source['did'], $blob['cid']));
		}

		$getBlobRequests = 0;
		foreach ($this->http->requests as $request) {
			if (str_contains($request['url'], 'getBlob')) {
				++$getBlobRequests;
			}
		}
		// Two during the failed run, exactly one on resume.
		self::assertSame(3, $getBlobRequests);
	}

	public function testBlobBytesThatDoNotMatchTheCidFailClosed(): void
	{
		$source = $this->seedSource(1);

		$migration = $this->service->beginMoveIn('local-1', [
			'did' => $source['did'],
			'peer' => self::PEER,
		]);
		$confirmed = $this->service->confirm('local-1', $migration->id);

		$this->http->queueResponse(new HttpResponse(
			200,
			['content-type' => 'application/vnd.ipld.car'],
			$source['car'],
		));
		$this->http->queueResponse(new HttpResponse(200, ['content-type' => 'image/png'], 'not-the-blob'));

		try {
			$this->service->submitPlcOperation('local-1', $migration->id, $this->plcOperation($confirmed));
			self::fail('Mismatched blob bytes must fail the migration.');
		} catch (PdsMigrationException $e) {
			self::assertSame(502, $e->status);
		}

		$failed = $this->service->show('local-1', $migration->id);
		self::assertSame(PdsMigrationState::Failed, $failed->state);
		self::assertNull($this->destinationRepository->blob($source['did'], $source['blobs'][0]['cid']));
	}

	public function testPlcOperationIsRefusedBeforeConfirmationAndForForeignEndpoints(): void
	{
		$source = $this->seedSource(1);

		$migration = $this->service->beginMoveIn('local-1', [
			'did' => $source['did'],
			'handle' => 'alice.pds.example',
			'peer' => self::PEER,
		]);

		// Nothing may be staged before the user confirms the move.
		try {
			$this->service->submitPlcOperation('local-1', $migration->id, 'AAAA');
			self::fail('An unconfirmed migration must refuse a PLC operation.');
		} catch (PdsMigrationException $e) {
			self::assertSame(409, $e->status);
		}

		$confirmed = $this->service->confirm('local-1', $migration->id);

		// An operation naming a different PDS endpoint is refused outright.
		try {
			$this->service->submitPlcOperation('local-1', $migration->id, $this->plcOperation($confirmed, 'https://evil.example'));
			self::fail('A PLC operation naming another PDS must be refused.');
		} catch (PdsError $e) {
			self::assertSame(403, $e->status);
		}
		self::assertSame('awaiting_plc_operation', $this->service->show('local-1', $migration->id)->step);
	}

	public function testMoveOutExportsAVerifiedCarAndKeepsTheSourceIntact(): void
	{
		$view = $this->destination->createIdentity('carol', 'carol.pds.example');
		$did = $view['did'];
		$this->destination->createRecord('carol', [
			'repo' => $did,
			'collection' => 'app.test.item',
			'record' => ['$type' => 'app.test.item', 'text' => 'moving out'],
		]);

		$migration = $this->service->beginMoveOut('carol', ['peer' => 'https://new.example']);
		self::assertSame(PdsMigrationDirection::MoveOut, $migration->direction);
		self::assertSame($did, $migration->did);
		self::assertSame('carol.pds.example', $migration->handle);

		$exported = $this->service->confirm('carol', $migration->id);
		self::assertSame('exported', $exported->step);
		self::assertSame(PdsMigrationState::InProgress, $exported->state);
		self::assertSame(1, $exported->checkpoint['record_count']);

		$path = $exported->checkpoint['car_path'];
		$car = $this->blobs->read($path);
		self::assertSame($exported->checkpoint['car_size'], strlen($car));
		self::assertSame($exported->checkpoint['car_sha256'], hash('sha256', $car));
		self::assertSame(
			$this->destinationRepository->identityByDid($did)?->head?->toString(),
			$exported->checkpoint['head'],
		);
		Car::decode($car);

		// Advancing again only re-verifies; completion needs explicit confirm.
		$still = $this->service->advance('carol', $migration->id);
		self::assertSame('exported', $still->step);

		try {
			$this->service->complete('carol', $migration->id, []);
			self::fail('complete requires confirm: true.');
		} catch (PdsMigrationException $e) {
			self::assertSame(400, $e->status);
		}

		$done = $this->service->complete('carol', $migration->id, ['confirm' => true]);
		self::assertSame(PdsMigrationState::Completed, $done->state);
		self::assertSame('done', $done->step);

		// Nothing was deleted: the repository, its records and head remain.
		$identity = $this->destinationRepository->identityByDid($did);
		self::assertNotNull($identity);
		self::assertCount(1, $this->destinationRepository->records($did));
	}

	public function testCancelIsRefusedOnceThePlcStepIsReached(): void
	{
		$source = $this->seedSource(1, 'source-user', 'alice.source.example');
		$this->queuePeer($source['car'], $source['blobs']);

		$migration = $this->service->beginMoveIn('local-1', [
			'did' => $source['did'],
			'peer' => self::PEER,
		]);
		$confirmed = $this->service->confirm('local-1', $migration->id);

		// Waiting for the PLC operation is still cancellable.
		$cancelled = $this->service->cancel('local-1', $migration->id);
		self::assertSame(PdsMigrationState::Cancelled, $cancelled->state);

		// A second account moves a different DID; its verify step fails
		// because the directory has not propagated yet, leaving the
		// migration parked on the far side of the point of no return.
		$second = $this->seedSource(1, 'source-user-2', 'bob.source.example');
		$this->queuePeer($second['car'], $second['blobs']);

		$migration2 = $this->service->beginMoveIn('local-2', [
			'did' => $second['did'],
			'peer' => self::PEER,
		]);
		$confirmed2 = $this->service->confirm('local-2', $migration2->id);

		try {
			$this->service->submitPlcOperation('local-2', $migration2->id, $this->plcOperation($confirmed2));
			self::fail('The unverified cutover should have failed.');
		} catch (PdsMigrationException $e) {
			self::assertSame(502, $e->status);
		}

		$failed = $this->service->show('local-2', $migration2->id);
		self::assertSame('verify', $failed->step);

		try {
			$this->service->cancel('local-2', $migration2->id);
			self::fail('A move-in past the PLC step must not be cancellable.');
		} catch (PdsMigrationException $e) {
			self::assertSame(409, $e->status);
		}
	}

	public function testOwnershipAndValidationFailClosed(): void
	{
		$source = $this->seedSource(1);

		$migration = $this->service->beginMoveIn('local-1', [
			'did' => $source['did'],
			'peer' => self::PEER,
		]);

		// Another local user cannot see or drive the migration.
		foreach (
			[
				fn () => $this->service->show('local-2', $migration->id),
				fn () => $this->service->advance('local-2', $migration->id),
				fn () => $this->service->cancel('local-2', $migration->id),
			] as $attempt
		) {
			try {
				$attempt();
				self::fail('A foreign migration must answer not found.');
			} catch (PdsMigrationException $e) {
				self::assertSame(404, $e->status);
			}
		}

		// Advance before confirmation is refused: nothing provisions early.
		try {
			$this->service->advance('local-1', $migration->id);
			self::fail('An unconfirmed migration must not advance.');
		} catch (PdsMigrationException $e) {
			self::assertSame(409, $e->status);
		}
		self::assertNull($this->destinationRepository->identityForUser('local-1'));

		// A duplicate active move-in for the same DID conflicts.
		$this->service->cancel('local-1', $migration->id);
		$second = $this->service->beginMoveIn('local-1', [
			'did' => $source['did'],
			'peer' => self::PEER,
		]);
		try {
			$this->service->beginMoveIn('local-3', [
				'did' => $source['did'],
				'peer' => self::PEER,
			]);
			self::fail('A second active move-in for one DID must conflict.');
		} catch (PdsMigrationException $e) {
			self::assertSame(409, $e->status);
		}
		$this->service->cancel('local-1', $second->id);

		// Bad input is refused before anything is stored.
		foreach ([
			['did' => 'not-a-did', 'peer' => self::PEER],
			['did' => $source['did'], 'peer' => 'notaurl'],
			['did' => $source['did'], 'peer' => 'https://user:pw@source.example'],
			['did' => $source['did']],
		] as $input) {
			try {
				$this->service->beginMoveIn('local-9', $input);
				self::fail('Invalid move-in input must be refused: ' . json_encode($input));
			} catch (PdsMigrationException $e) {
				self::assertSame(400, $e->status);
			}
		}
	}

	public function testMoveInForAnAlreadyHostedDidConflicts(): void
	{
		$view = $this->destination->createIdentity('dave', 'dave.pds.example');

		try {
			$this->service->beginMoveIn('local-1', [
				'did' => $view['did'],
				'peer' => self::PEER,
			]);
			self::fail('A DID already hosted here must conflict.');
		} catch (PdsMigrationException $e) {
			self::assertSame(409, $e->status);
		}
	}

	/**
	 * @return array{did: string, car: string, blobs: list<array{cid: string, bytes: string}>}
	 */
	private function seedSource(int $blobCount, string $user = 'source-user', string $handle = 'alice.source.example'): array
	{
		$view = $this->source->createIdentity($user, $handle);
		$did = $view['did'];

		$blobs = [];
		$recordBlobs = [];
		for ($index = 0; $index < $blobCount; ++$index) {
			$bytes = random_bytes(48) . $user . $index;
			$cid = Cid::forBlob($bytes)->toString();
			$this->source->uploadBlob($user, 'image/png', $bytes);
			$blobs[] = ['cid' => $cid, 'bytes' => $bytes];
			$recordBlobs[] = [
				'$type' => 'blob',
				'ref' => ['$link' => $cid],
				'mimeType' => 'image/png',
				'size' => strlen($bytes),
			];
		}

		$this->source->createRecord($user, [
			'repo' => $did,
			'collection' => 'app.test.item',
			'rkey' => 'one',
			'record' => [
				'$type' => 'app.test.item',
				'text' => 'hello',
				'files' => $recordBlobs,
			],
		]);

		return [
			'did' => $did,
			'car' => $this->source->getRepo($did),
			'blobs' => $blobs,
		];
	}

	/**
	 * @param list<array{cid: string, bytes: string}> $blobs
	 */
	private function queuePeer(string $car, array $blobs): void
	{
		$this->http->queueResponse(new HttpResponse(
			200,
			['content-type' => 'application/vnd.ipld.car'],
			$car,
		));
		foreach ($blobs as $_) {
			$this->http->queueResponseFactory($this->blobFactory($blobs));
		}
	}

	/**
	 * @param list<array{cid: string, bytes: string}> $blobs
	 *
	 * @return callable(string, string, array<string, string>, string): HttpResponse
	 */
	private function blobFactory(array $blobs): callable
	{
		return static function (string $method, string $url) use ($blobs): HttpResponse {
			if (!str_contains($url, 'getBlob')) {
				return new HttpResponse(404, [], '');
			}

			parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
			$cid = $query['cid'] ?? '';
			foreach ($blobs as $blob) {
				if ($blob['cid'] === $cid) {
					return new HttpResponse(200, ['content-type' => 'image/png'], $blob['bytes']);
				}
			}

			return new HttpResponse(404, [], '');
		};
	}

	private function plcOperation(PdsMigration $migration, string $endpoint = self::PDS_URL): string
	{
		$checkpoint = $migration->checkpoint;
		$data = [
			'type' => 'plc_operation',
			'rotationKeys' => ['did:key:' . $checkpoint['rotation_key']],
			'verificationMethods' => ['atproto' => 'did:key:' . $checkpoint['signing_key']],
			'alsoKnownAs' => ['at://' . $checkpoint['provisioned_handle']],
			'services' => [
				'atproto_pds' => [
					'type' => 'AtprotoPersonalDataServer',
					'endpoint' => $endpoint,
				],
			],
			'prev' => null,
			'sig' => new Bytes(str_repeat("\x07", 64)),
		];

		return base64_encode(DagCbor::encode($data));
	}
}
