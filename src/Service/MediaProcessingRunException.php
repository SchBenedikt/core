<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use RuntimeException;

/**
 * The stored source of a media-processing run could not be used.
 *
 * Distinct from {@see \AlohaSocial\Core\Platform\Media\MediaProcessingException}
 * (which the host processor raises for decode failures) so logs and the
 * persisted failure reason can tell "our stored bytes are wrong" apart from
 * "the toolchain rejected them".
 */
final class MediaProcessingRunException extends RuntimeException
{
}
