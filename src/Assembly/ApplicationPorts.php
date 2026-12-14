<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Assembly;

/**
 * Typed dependency groups for ApplicationAssembler::assemble(), replacing
 * the former ~130-parameter assemble() signature. inMemory() and forHost()
 * keep their public signatures (hosts call them with named arguments) and
 * pack their ports into these groups; the assembler unpacks them into the
 * same locals the monolithic assembly always used.
 */

final readonly class ApplicationPorts
{

	public function __construct(

		public RepositoryPorts $repositoryPorts,

		public RuntimePorts $runtimePorts,

		public AtprotoPorts $atprotoPorts,

		public ServicePorts $servicePorts,

	) {
	}

}
