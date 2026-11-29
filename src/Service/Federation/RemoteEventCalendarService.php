<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\RemotePostRepository;

/**
 * The portable read of a stored remote Event: who may see it and the
 * iCalendar document a download route serves.
 *
 * Visibility is the shared {@see RemotePostAccess} rule — the same one the
 * detail read, media and recommendations apply — so a followers-only or
 * blocked event answers exactly like the post it came from. Nothing here
 * implies participation: the export is a copy of published metadata, and a
 * calendar entry is never an RSVP.
 */
final class RemoteEventCalendarService
{
	public function __construct(
		private readonly ?RemotePostRepository $remotePosts,
		private readonly ?RemotePostAccess $access,
		private readonly ?IcsExporter $exporter = null,
	) {
	}

	/**
	 * @throws RemoteEventException `remote_post_not_found` when the object is
	 *                           unknown, deleted or not visible to the viewer;
	 *                           `event_not_exportable` when it is visible but
	 *                           carries no Event metadata; `calendar_not_configured`
	 *                           when the host wired no remote-post storage
	 */
	public function calendar(string $objectId, ?string $viewerId): string
	{
		if ($this->remotePosts === null || $this->access === null) {
			throw new RemoteEventException(
				'calendar_not_configured',
				'Remote event export is not configured on this instance.',
			);
		}

		$objectId = trim($objectId);
		$post = $objectId === '' ? null : $this->remotePosts->findPostByObjectId($objectId);

		// A hidden object answers like an unknown one: the download must not
		// become a probe for restricted events.
		if ($post === null
			|| $post->deletedAt !== null
			|| !$this->access->viewerMayRead($post, $viewerId)
		) {
			throw new RemoteEventException('remote_post_not_found', 'Remote post not found.');
		}

		return ($this->exporter ?? new IcsExporter())->export($post);
	}
}
