<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Platform\Media;

use RuntimeException;

/**
 * A host processor could not turn the stored source into derived media.
 *
 * The message is a stable reason code fragment, never ffmpeg stderr: the
 * failure text is persisted on the attachment and shown to its owner, so it
 * must not leak paths, payloads or decoder internals.
 */
final class MediaProcessingException extends RuntimeException
{
}
