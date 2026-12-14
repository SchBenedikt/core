<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Atproto\Pds\PdoPdsRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsSchema;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Db\PdoConnection;
use AlohaSocial\Core\Platform\Storage\LocalBlobStore;
use AlohaSocial\Core\Security\OpenSslSecretBox;

require __DIR__ . '/../../vendor/autoload.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/health') {
	header('Content-Type: text/plain');
	echo 'ok';

	return;
}

$databasePath = getenv('PDS_TEST_DB') ?: '';
$secret = getenv('PDS_TEST_SECRET') ?: '';
if ($databasePath === '' || $secret === '') {
	http_response_code(500);
	echo 'PDS test environment is incomplete';

	return;
}

$pdo = new PDO('sqlite:' . $databasePath);
$database = new PdoConnection($pdo);
if ($database->fetchValue(
	"SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?",
	[PdsSchema::IDENTITY_TABLE],
) === null) {
	PdsSchema::create($database);
}
PdsSchema::upgrade($database);

$config = new ArrayConfig(['social' => [
	'atproto.pds.enabled' => 'true',
	'atproto.pds.public_url' => 'https://pds.example',
	'atproto.pds.handle_domain' => 'pds.example',
]]);

$app = Application::inMemory(
	config: $config,
	blobStore: new LocalBlobStore(dirname($databasePath) . '/blobs'),
	pdsRepository: new PdoPdsRepository($database),
	pdsSecrets: OpenSslSecretBox::fromBase64Key($secret),
	debug: true,
);

// The globals reader lives in the test router, not the core Request class:
// reading $_SERVER/php://input is host business (see Request.php).
$request = (static function (): Request {
	$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
	$queryString = (string) (parse_url($uri, PHP_URL_QUERY) ?? '');
	$query = [];
	if ($queryString !== '') {
		parse_str($queryString, $query);
	}

	$headers = function_exists('getallheaders') ? getallheaders() : [];
	if (!is_array($headers) || $headers === []) {
		foreach ($_SERVER as $name => $value) {
			if (!str_starts_with((string) $name, 'HTTP_') || !is_string($value)) {
				continue;
			}
			$header = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr((string) $name, 5)))));
			$headers[$header] = $value;
		}
		if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
			$headers['Content-Type'] = $_SERVER['CONTENT_TYPE'];
		}
	}

	$body = file_get_contents('php://input');

	return new Request(
		(string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
		(string) (parse_url($uri, PHP_URL_PATH) ?? '/'),
		$query,
		$headers,
		$body === false ? '' : $body,
		[],
		isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null,
	);
})();
$user = $request->header('x-pds-test-user');
if ($user !== null && $user !== '') {
	$request = $request->withUserId($user);
}

$app->handle($request)->send();
