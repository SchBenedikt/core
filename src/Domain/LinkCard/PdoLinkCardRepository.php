<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Domain\LinkCard;

use AlohaSocial\Core\Platform\Db\Connection;
use AlohaSocial\Core\Platform\Db\DatabaseException;
use AlohaSocial\Core\Support\Time;
use PDOException;

use function array_map;
use function array_values;
use function implode;
use function is_string;

final class PdoLinkCardRepository implements LinkCardRepository
{
	private const COLUMNS = 'post_id, revision, url, title, description, image_attachment_id, fetched_at';

	public function __construct(
		private readonly Connection $db,
	) {
	}

	public function put(LinkCard $card): void
	{
		$parameters = [
			'post_id' => $card->postId,
			'revision' => $card->revision,
			'url' => $card->url,
			'title' => $card->title,
			'description' => $card->description,
			'image_attachment_id' => $card->imageAttachmentId,
			'fetched_at' => Time::format($card->fetchedAt),
		];

		// Find-then-write keeps the upsert portable: no vendor-specific
		// ON CONFLICT syntax, and a concurrent retry refreshes the row.
		if ($this->exists($card->postId, $card->revision, $card->url)) {
			$this->update($parameters);

			return;
		}

		try {
			$this->db->execute(
				'INSERT INTO ' . LinkCardSchema::TABLE
				. ' (post_id, revision, url, title, description, image_attachment_id, fetched_at)'
				. ' VALUES (:post_id, :revision, :url, :title, :description, :image_attachment_id, :fetched_at)',
				$parameters,
			);
		} catch (PDOException $exception) {
			if (!$this->exists($card->postId, $card->revision, $card->url)) {
				throw new DatabaseException('The link card could not be stored.', 0, $exception);
			}

			$this->update($parameters);
		}
	}

	private function exists(string $postId, int $revision, string $url): bool
	{
		return $this->db->fetchValue(
			'SELECT 1 FROM ' . LinkCardSchema::TABLE
			. ' WHERE post_id = :post_id AND revision = :revision AND url = :url',
			['post_id' => $postId, 'revision' => $revision, 'url' => $url],
		) !== null;
	}

	/**
	 * @param array<string, mixed> $parameters
	 */
	private function update(array $parameters): void
	{
		try {
			$this->db->execute(
				'UPDATE ' . LinkCardSchema::TABLE
				. ' SET title = :title,'
				. ' description = :description,'
				. ' image_attachment_id = :image_attachment_id,'
				. ' fetched_at = :fetched_at'
				. ' WHERE post_id = :post_id AND revision = :revision AND url = :url',
				$parameters,
			);
		} catch (PDOException $exception) {
			throw new DatabaseException('The link card could not be stored.', 0, $exception);
		}
	}

	public function forPosts(array $postIds): array
	{
		$unique = [];
		foreach ($postIds as $postId) {
			if (is_string($postId) && $postId !== '') {
				$unique[$postId] = $postId;
			}
		}
		$postIds = array_values($unique);

		if ($postIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($postIds as $index => $postId) {
			$name = 'post_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $postId;
		}

		// The highest revision is the live one; older rows only exist while a
		// job races an edit and are ignored here.
		$rows = $this->db->fetchAll(
			'SELECT ' . self::COLUMNS . ' FROM ' . LinkCardSchema::TABLE
			. ' WHERE post_id IN (' . implode(', ', $placeholders) . ')'
			. ' ORDER BY post_id, revision DESC',
			$parameters,
		);

		$cards = [];
		foreach ($rows as $row) {
			$postId = (string) $row['post_id'];
			if (!isset($cards[$postId])) {
				$cards[$postId] = $this->hydrate($row);
			}
		}

		return $cards;
	}

	public function removeForPost(string $postId): void
	{
		$this->db->execute(
			'DELETE FROM ' . LinkCardSchema::TABLE . ' WHERE post_id = :post_id',
			['post_id' => $postId],
		);
	}

	public function referencedImageIds(array $attachmentIds): array
	{
		$unique = [];
		foreach ($attachmentIds as $attachmentId) {
			if (is_string($attachmentId) && $attachmentId !== '') {
				$unique[$attachmentId] = $attachmentId;
			}
		}
		$attachmentIds = array_values($unique);

		if ($attachmentIds === []) {
			return [];
		}

		$placeholders = [];
		$parameters = [];
		foreach ($attachmentIds as $index => $attachmentId) {
			$name = 'image_' . $index;
			$placeholders[] = ':' . $name;
			$parameters[$name] = $attachmentId;
		}

		$rows = $this->db->fetchAll(
			'SELECT DISTINCT image_attachment_id FROM ' . LinkCardSchema::TABLE
			. ' WHERE image_attachment_id IN (' . implode(', ', $placeholders) . ')',
			$parameters,
		);

		return array_values(array_map(
			static fn (array $row): string => (string) $row['image_attachment_id'],
			$rows,
		));
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate(array $row): LinkCard
	{
		return new LinkCard(
			postId: (string) $row['post_id'],
			revision: (int) $row['revision'],
			url: (string) $row['url'],
			title: isset($row['title']) && is_string($row['title']) ? $row['title'] : null,
			description: isset($row['description']) && is_string($row['description']) ? $row['description'] : null,
			imageAttachmentId: isset($row['image_attachment_id']) && is_string($row['image_attachment_id'])
				? $row['image_attachment_id']
				: null,
			fetchedAt: Time::parse((string) $row['fetched_at']),
		);
	}
}
