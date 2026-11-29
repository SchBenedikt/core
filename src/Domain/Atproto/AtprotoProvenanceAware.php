<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\Atproto;

/**
 * Optional capability of an {@see AtprotoEventSource} that declares the
 * provenance tier of the events it emits.
 *
 * Sources that do not implement this interface are treated as
 * {@see AtprotoEventProvenance::Unverified}: the importer fails closed and
 * never lets an undeclared transport drive a destructive change.
 */
interface AtprotoProvenanceAware
{
	public function provenance(): AtprotoEventProvenance;
}
