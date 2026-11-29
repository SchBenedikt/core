<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use RuntimeException;

/**
 * A catalog slug, or the attachment behind it, does not resolve.
 *
 * The picker treats a missing entry and a deleted picture the same way: the
 * slug is simply not offered, and attach answers 404 rather than confirming
 * which half of the pair is gone.
 */
final class GifNotFoundException extends RuntimeException
{
}
