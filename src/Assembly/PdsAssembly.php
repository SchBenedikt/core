<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Assembly;

use AlohaSocial\Core\Domain\Atproto\Pds\NativePdsService;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsConfig;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsDirectory;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsMigrationRepository;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsPlcReader;
use AlohaSocial\Core\Domain\Atproto\Pds\PdsRepository;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Http\HttpClient;
use AlohaSocial\Core\Platform\Network\DnsHostResolver;
use AlohaSocial\Core\Platform\Network\HostResolver;
use AlohaSocial\Core\Platform\Storage\BlobStore;
use AlohaSocial\Core\Service\Atproto\PdsMigrationService;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Security\OpenSslSecretBox;
use AlohaSocial\Core\Security\SecretBox;
use InvalidArgumentException;

/**
 * Native-PDS wiring extracted from the application assembler: both
 * factories take their ports explicitly, so the assembler only routes
 * its grouped ports here.
 */
final class PdsAssembly
{

	/**
	 * Wire the move-in/move-out migration service when the native PDS runs.
	 */

	public static function assemblePdsMigrations(
		Config $config,
		Clock $clock,
		?NativePdsService $pds,
		PdsMigrationRepository $migrations,
		?PdsPlcReader $plc,
		?HttpClient $http,
		?BlobStore $blobs,
		?HostResolver $hostResolver = null,
	): ?PdsMigrationService {
		return $pds === null
			? null
			: new PdsMigrationService(
				$config,
				$clock,
				$pds,
				$migrations,
				$http,
				$plc,
				$blobs,
				new FederationTargetGuard($hostResolver ?? new DnsHostResolver()),
			);
	}

	/**
	 * Wire the native PDS service, resolving its secret box from config when
	 * the host did not supply one.
	 */

	public static function assemblePds(
		Config $config,
		Clock $clock,
		PdsRepository $repository,
		?SecretBox $secrets,
		?BlobStore $blobs = null,
		?PdsDirectory $directory = null,
	): NativePdsService {
		if ($secrets === null) {
			$key = PdsConfig::secretBoxKey($config);
			if ($key === null) {
				throw new InvalidArgumentException(
					'atproto.pds.secret_box_key is required when the native PDS is enabled.',
				);
			}

			$secrets = OpenSslSecretBox::fromBase64Key($key);
		}

		return new NativePdsService($config, $repository, $secrets, $clock, $blobs, $directory);
	}

}
