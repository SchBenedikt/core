<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Api;

use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsError;
use AlohaSocial\Core\Http\Handler;
use AlohaSocial\Core\Http\HttpException;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Http\XrpcException;

/**
 * The HTTP-to-service adapter for com.atproto.identity, repo, server and sync.
 *
 * Authentication is still the host's job. The routes require a user id on
 * writes, and the service scopes every write to that account's DID. Reads are
 * public because that is what a PDS repository is.
 */
final class PdsXrpcHandler implements Handler
{
	public function __construct(private readonly ?NativePdsService $pds)
	{
	}

	public function handle(Request $request): Response
	{
		try {
			return $this->dispatch($request);
		} catch (PdsError $e) {
			throw new XrpcException($e->status, $e->error, $e->getMessage());
		} catch (XrpcException $e) {
			throw $e;
		}
	}

	private function dispatch(Request $request): Response
	{
		$pds = $this->pds;
		if ($pds === null) {
			throw PdsError::notEnabled();
		}

		return match ($request->routeName() ?? $this->derivedRouteName($request->path)) {
			'xrpc.identity.createDid' => $this->createDid($request, $pds),
			'xrpc.identity.resolveDid' => $this->resolveDid($request, $pds),
			'xrpc.identity.resolveHandle' => $this->resolveHandle($request, $pds),
			'xrpc.identity.resolveIdentity' => Response::json($pds->resolveIdentity($this->requiredQuery($request, 'identifier'))),
			'xrpc.identity.rotateKeys' => $this->rotateKeys($request, $pds),
			'xrpc.identity.submitPlcOperation' => Response::json($pds->submitPlcOperation($this->userId($request))),
			'xrpc.repo.createRecord' => $this->createRecord($request, $pds),
			'xrpc.repo.putRecord' => $this->putRecord($request, $pds),
			'xrpc.repo.deleteRecord' => $this->deleteRecord($request, $pds),
			'xrpc.repo.applyWrites' => $this->applyWrites($request, $pds),
			'xrpc.repo.getRecord' => $this->getRecord($request, $pds),
			'xrpc.repo.listRecords' => $this->listRecords($request, $pds),
			'xrpc.repo.listMissingBlobs' => $this->listMissingBlobs($request, $pds),
			'xrpc.repo.describeRepo' => $this->describeRepo($request, $pds),
			'xrpc.repo.uploadBlob' => $this->uploadBlob($request, $pds),
			'xrpc.repo.importRepo' => $this->importRepo($request, $pds),
			'xrpc.server.describeServer' => Response::json($pds->describeServer()),
			'xrpc.sync.getRepo' => $this->getRepo($request, $pds),
			'xrpc.sync.getBlocks' => $this->getBlocks($request, $pds),
			'xrpc.sync.subscribeRepos' => throw new XrpcException(426, 'UpgradeRequired', 'Use the WebSocket firehose listener for subscribeRepos.'),
			'xrpc.sync.getLatestCommit' => $this->getLatestCommit($request, $pds),
			'xrpc.sync.getRepoStatus' => Response::json($pds->getRepoStatus($this->requiredQuery($request, 'did'))),
			'xrpc.sync.getRecord' => $this->getSyncRecord($request, $pds),
			'xrpc.sync.listRepos' => $this->listRepos($request, $pds),
			'xrpc.sync.getBlob' => $this->getBlob($request, $pds),
			'xrpc.sync.listBlobs' => $this->listBlobs($request, $pds),
			default => throw new XrpcException(404, 'NotFound', 'Unknown XRPC method.'),
		};
	}

	/**
	 * Direct handler invocations (no kernel-bound route) derive the
	 * contract name mechanically from the XRPC path; the bound route
	 * name always wins when present, so contract path changes cannot
	 * strand a method behind a handler-side 404.
	 */
	private function derivedRouteName(string $path): ?string
	{
		$prefix = '/xrpc/com.atproto.';

		return str_starts_with($path, $prefix) ? 'xrpc.' . substr($path, strlen($prefix)) : null;
	}

	private function createDid(Request $request, NativePdsService $pds): Response
	{
		$body = $this->body($request);
		$handle = $body['handle'] ?? null;
		if ($handle !== null && !is_string($handle)) {
			throw new XrpcException(400, 'InvalidRequest', 'handle must be a string.');
		}

		return Response::json($pds->createIdentity($this->userId($request), $handle));
	}

	private function resolveDid(Request $request, NativePdsService $pds): Response
	{
		$did = $request->queryParam('did');
		if ($did === null || $did === '') {
			throw new XrpcException(400, 'InvalidRequest', 'did is required.');
		}

		return Response::json($pds->resolveDid($did));
	}

	private function resolveHandle(Request $request, NativePdsService $pds): Response
	{
		return Response::json($pds->resolveHandle($this->requiredQuery($request, 'handle')));
	}

	private function rotateKeys(Request $request, NativePdsService $pds): Response
	{
		return Response::json($pds->rotateKeys($this->userId($request)));
	}

	private function createRecord(Request $request, NativePdsService $pds): Response
	{
		return Response::json($pds->createRecord($this->userId($request), $this->body($request)));
	}

	private function putRecord(Request $request, NativePdsService $pds): Response
	{
		return Response::json($pds->putRecord($this->userId($request), $this->body($request)));
	}

	private function deleteRecord(Request $request, NativePdsService $pds): Response
	{
		return Response::json($pds->deleteRecord($this->userId($request), $this->body($request)));
	}

	private function applyWrites(Request $request, NativePdsService $pds): Response
	{
		return Response::json($pds->applyWrites($this->userId($request), $this->body($request)));
	}

	private function getRecord(Request $request, NativePdsService $pds): Response
	{
		return Response::json($pds->getRecord(
			$this->requiredQuery($request, 'repo'),
			$this->requiredQuery($request, 'collection'),
			$this->requiredQuery($request, 'rkey'),
			$request->queryParam('cid'),
		));
	}

	private function listRecords(Request $request, NativePdsService $pds): Response
	{
		$reverse = in_array(strtolower($request->queryParam('reverse', 'false') ?? 'false'), ['1', 'true'], true);

		return Response::json($pds->listRecords(
			$this->requiredQuery($request, 'repo'),
			$this->requiredQuery($request, 'collection'),
			$request->queryInt('limit', 50, 1, 100),
			$request->queryParam('cursor'),
			$reverse,
		));
	}

	private function describeRepo(Request $request, NativePdsService $pds): Response
	{
		return Response::json($pds->describeRepo($this->requiredQuery($request, 'repo')));
	}

	private function listMissingBlobs(Request $request, NativePdsService $pds): Response
	{
		return Response::json($pds->listMissingBlobs(
			$this->userId($request),
			$this->requiredQuery($request, 'repo'),
			$request->queryInt('limit', 500, 1, 1000),
			$request->queryParam('cursor'),
		));
	}

	private function uploadBlob(Request $request, NativePdsService $pds): Response
	{
		$mimeType = $request->header('content-type');
		if ($mimeType === null || trim($mimeType) === '') {
			throw new XrpcException(400, 'InvalidRequest', 'Content-Type is required.');
		}

		return Response::json($pds->uploadBlob($this->userId($request), $mimeType, $request->body));
	}

	private function importRepo(Request $request, NativePdsService $pds): Response
	{
		if (trim($request->body) === '') {
			throw new XrpcException(400, 'InvalidRequest', 'A CAR archive is required.');
		}

		return Response::json($pds->importRepo($this->userId($request), $request->body));
	}

	private function getBlocks(Request $request, NativePdsService $pds): Response
	{
		$repo = $request->queryParam('did') ?? $request->queryParam('repo');
		if ($repo === null || $repo === '') {
			throw new XrpcException(400, 'InvalidRequest', 'did is required.');
		}

		$rawCids = $request->query['cids'] ?? null;
		if (is_array($rawCids)) {
			$values = array_map(static fn (mixed $cid): string => is_string($cid) ? $cid : '', $rawCids);
		} else {
			$values = explode(',', $this->requiredQuery($request, 'cids'));
		}
		$cids = array_values(array_filter(array_map('trim', $values), static fn (string $cid): bool => $cid !== ''));
		if ($cids === []) {
			throw new XrpcException(400, 'InvalidRequest', 'cids is required.');
		}

		return new Response(200, ['Content-Type' => 'application/vnd.ipld.car'], $pds->getBlocks($repo, $cids));
	}

	private function getBlob(Request $request, NativePdsService $pds): Response
	{
		$repo = $request->queryParam('did') ?? $request->queryParam('repo');
		if ($repo === null || $repo === '') {
			throw new XrpcException(400, 'InvalidRequest', 'did is required.');
		}

		$blob = $pds->getBlob($repo, $this->requiredQuery($request, 'cid'));

		return new Response(200, [
			'Content-Type' => $blob['mimeType'],
			'Content-Length' => (string) $blob['size'],
		], $blob['bytes']);
	}

	private function listBlobs(Request $request, NativePdsService $pds): Response
	{
		$repo = $request->queryParam('did') ?? $request->queryParam('repo');
		if ($repo === null || $repo === '') {
			throw new XrpcException(400, 'InvalidRequest', 'did is required.');
		}

		return Response::json($pds->listBlobs(
			$repo,
			$request->queryInt('limit', 50, 1, 100),
			$request->queryParam('cursor'),
		));
	}

	private function getRepo(Request $request, NativePdsService $pds): Response
	{
		$repo = $request->queryParam('did') ?? $request->queryParam('repo');
		if ($repo === null || $repo === '') {
			throw new XrpcException(400, 'InvalidRequest', 'did is required.');
		}

		// getRepoChunks validates eagerly (unknown repo, missing head,
		// diff selection) so those failures still map to an error status
		// here; the archive itself then streams chunk by chunk instead
		// of being assembled into one string first.
		$chunks = $pds->getRepoChunks($repo, $request->queryParam('since'));

		return Response::stream(
			static fn (): iterable => $chunks,
			['Content-Type' => 'application/vnd.ipld.car'],
		);
	}

	private function getLatestCommit(Request $request, NativePdsService $pds): Response
	{
		$repo = $request->queryParam('did') ?? $request->queryParam('repo');
		if ($repo === null || $repo === '') {
			throw new XrpcException(400, 'InvalidRequest', 'did is required.');
		}

		return Response::json($pds->getLatestCommit($repo));
	}

	private function getSyncRecord(Request $request, NativePdsService $pds): Response
	{
		return new Response(200, [
			'Content-Type' => 'application/vnd.ipld.car',
		], $pds->getSyncRecord(
			$this->requiredQuery($request, 'did'),
			$this->requiredQuery($request, 'collection'),
			$this->requiredQuery($request, 'rkey'),
		));
	}

	private function listRepos(Request $request, NativePdsService $pds): Response
	{
		return Response::json($pds->listRepos(
			$request->queryInt('limit', 50, 1, 100),
			$request->queryParam('cursor'),
		));
	}

	private function userId(Request $request): string
	{
		if ($request->userId === null || $request->userId === '') {
			throw new XrpcException(401, 'AuthRequired', 'Authentication is required.');
		}

		return $request->userId;
	}

	private function requiredQuery(Request $request, string $name): string
	{
		$value = $request->queryParam($name);
		if ($value === null || $value === '') {
			throw new XrpcException(400, 'InvalidRequest', $name . ' is required.');
		}

		return $value;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function body(Request $request): array
	{
		try {
			return $request->json();
		} catch (HttpException $e) {
			throw new XrpcException(400, 'InvalidRequest', $e->getMessage());
		}
	}
}
