<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service\Federation;

use AlohaSocial\Core\Domain\Federation\InboxRejectedException;
use AlohaSocial\Core\Domain\Federation\PendingRemoteUpdate;
use AlohaSocial\Core\Domain\Federation\RemoteEventMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteEventStatus;
use AlohaSocial\Core\Domain\Federation\RemoteMediaMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectMetadata;
use AlohaSocial\Core\Domain\Federation\RemoteObjectType;
use AlohaSocial\Core\Domain\Federation\RemotePlaceMetadata;
use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostKind;
use AlohaSocial\Core\Domain\Federation\RemoteReplyPolicy;
use AlohaSocial\Core\Domain\Post\Hashtags;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Protocol\ActivityPub\ActivityStreams;
use AlohaSocial\Core\Support\HttpUrl;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use Exception;

use function array_diff;
use function array_is_list;
use function array_key_exists;
use function array_slice;
use function count;
use function html_entity_decode;
use function implode;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_encode;
use function mb_strlen;
use function parse_url;
use function preg_match;
use function str_ends_with;
use function str_starts_with;
use function strip_tags;
use function strtolower;
use function substr;
use function trim;

/**
 * Turns a validated ActivityPub Create/Announce into a RemotePost.
 *
 * The inbox and the outbox backfill share these rules so a post delivered in
 * real time and the same post fetched later cannot get different content,
 * timestamps or attribution. Validation refusals use the same stable
 * `InboxRejectedException` reasons as the inbox.
 */
final class RemotePostFactory
{
	public function __construct(
		private readonly Clock $clock,
	) {
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	public function fromCreate(string $actorId, array $activity, ?string $followersUrl = null): RemotePost
	{
		$audience = $this->audience($actorId, $activity, $followersUrl);
		$activityId = $this->activityId($activity);
		$object = $activity['object'] ?? null;
		if (!is_array($object)) {
			throw new InboxRejectedException('invalid_activity', 'A Create needs an embedded object.');
		}

		$objectId = $this->objectId($object, 'Create');
		$objectActor = $this->objectAuthor($object, $actorId);
		if ($objectActor !== $actorId) {
			throw new InboxRejectedException(
				'actor_mismatch',
				'The created object belongs to another actor.',
			);
		}

		$content = $this->optionalContent($object);
		$objectType = RemoteObjectType::fromActivityType($object['type'] ?? null);
		$metadata = $this->metadata($object, $objectType ?? RemoteObjectType::Note);

		// A media-only Video, an Event card or an Article may legitimately have
		// no body. Refuse only an object that has nothing to render at all.
		if (($content === null || trim($content) === '') && $metadata === null) {
			throw new InboxRejectedException(
				'invalid_activity',
				'A created object needs content or typed metadata.',
			);
		}

		return new RemotePost(
			activityId: $activityId,
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Post,
			content: $content ?? '',
			contentWarning: $this->contentWarning($object),
			publishedAt: $this->publishedAt($object['published'] ?? null, $activity['published'] ?? null),
			objectAuthorId: $objectActor,
			objectType: $objectType ?? RemoteObjectType::Note,
			metadata: $metadata,
			quotedObjectId: $this->quotedObjectId($object),
			inReplyToId: $this->referenceId($object['inReplyTo'] ?? null),
			audience: $audience,
			replyPolicy: RemoteReplyPolicy::fromObject($object),
			hashtags: $this->hashtags($object, $content ?? '', []),
		);
	}

	/**
	 * The timeline store currently represents public and follower-visible posts.
	 * Do not turn a direct message (or an unaddressed object) into timeline data.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function audience(string $actorId, array $activity, ?string $followersUrl): Visibility
	{
		$object = $activity['object'] ?? null;
		$public = 'https://www.w3.org/ns/activitystreams#Public';
		$followers = $this->followersCollection($actorId, $followersUrl);
		$recipients = [];
		foreach ([$activity, is_array($object) ? $object : []] as $document) {
			$documentRecipients = $this->recipientIds($document);
			if ($documentRecipients !== []
				&& !in_array($public, $documentRecipients, true)
				&& !in_array($followers, $documentRecipients, true)
			) {
				throw new InboxRejectedException(
					'unsupported_audience',
					'The remote post is not addressed to a supported public or followers audience.',
				);
			}
			$recipients = [...$recipients, ...$documentRecipients];
		}

		if (in_array($public, $recipients, true)) {
			return Visibility::Public;
		}
		if (in_array($followers, $recipients, true)) {
			return Visibility::Followers;
		}

		throw new InboxRejectedException(
			'unsupported_audience',
			'The remote post is not addressed to a supported public or followers audience.',
		);
	}

	/**
	 * The followers collection an audience claim may name for this actor.
	 *
	 * Only a collection on the actor's own server counts: the actor-advertised
	 * URL is honoured when it is, and the conventional `{actor}/followers`
	 * URL is the fallback. A foreign claim is ignored, so one actor cannot
	 * borrow another actor's private collection as its audience — a post
	 * addressed to it then matches nothing and is refused.
	 */
	private function followersCollection(string $actorId, ?string $advertised): string
	{
		if ($advertised !== null && HttpUrl::sameServer($actorId, $advertised)) {
			return $advertised;
		}

		return rtrim($actorId, '/') . '/followers';
	}

	/**
	 * An Announce is often addressed publicly even when its embedded object is
	 * not. The stored target's audience wins; otherwise the activity's own
	 * recipients are the only available signal. Unknown stays unknown and
	 * therefore requires a follow before interaction.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function optionalAudience(string $actorId, array $activity, ?string $followersUrl = null): ?Visibility
	{
		$public = 'https://www.w3.org/ns/activitystreams#Public';
		$followers = $this->followersCollection($actorId, $followersUrl);
		$recipients = $this->recipientIds($activity);

		if (in_array($public, $recipients, true)) {
			return Visibility::Public;
		}
		if (in_array($followers, $recipients, true)) {
			return Visibility::Followers;
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $document
	 *
	 * @return list<string>
	 */
	private function recipientIds(array $document): array
	{
		$recipients = [];
		foreach (['to', 'cc', 'audience'] as $field) {
			$value = $document[$field] ?? [];
			// A recipient field is a string, a reference object or a list of
			// either; JSON-LD also permits a single object without a list.
			$entries = is_array($value) ? (array_is_list($value) ? $value : [$value]) : [$value];
			foreach ($entries as $entry) {
				$recipient = ActivityStreams::recipient($entry);
				if ($recipient !== null) {
					$recipients[] = $recipient;
				}
			}
		}

		return $recipients;
	}

	/**
	 * The audience a boost row may claim.
	 *
	 * An Announce addressed to Public can embed an object that is not: the
	 * envelope's recipients say who may see the boost, the embedded object's
	 * own addressing says who may see the content. The stored audience is the
	 * most restrictive verified claim — a public envelope never upgrades a
	 * restricted embedded object, and an unverifiable signal never upgrades a
	 * verified one. With no signal at all the audience stays unknown and
	 * therefore requires a follow before interaction.
	 *
	 * @param array<string, mixed> $activity
	 * @param array<string, mixed> $embedded
	 */
	private function announcedAudience(string $actorId, array $activity, array $embedded, ?RemotePost $target, ?string $followersUrl): ?Visibility
	{
		$sawPublic = false;
		$sawFollowers = false;
		$sawRestricted = false;

		[$embeddedClaimed, $embeddedAudience] = $this->embeddedAudience($embedded, $actorId, $followersUrl);
		if ($embeddedClaimed) {
			if ($embeddedAudience === Visibility::Public) {
				$sawPublic = true;
			} elseif ($embeddedAudience === Visibility::Followers) {
				$sawFollowers = true;
			} else {
				// Addressed to somebody, just not classifiably public or
				// followers — restricted without a verified collection.
				$sawRestricted = true;
			}
		}

		foreach ([$target?->audience, $this->optionalAudience($actorId, $activity, $followersUrl)] as $claim) {
			if ($claim === Visibility::Public) {
				$sawPublic = true;
			} elseif ($claim === Visibility::Followers) {
				$sawFollowers = true;
			}
		}

		if ($sawRestricted) {
			return null;
		}
		if ($sawFollowers) {
			return Visibility::Followers;
		}

		return $sawPublic ? Visibility::Public : null;
	}

	/**
	 * The audience the embedded announced object addresses, independent of
	 * the Announce envelope around it.
	 *
	 * @param array<string, mixed> $object
	 *
	 * @return array{0: bool, 1: ?Visibility} whether the object addresses
	 *         anybody at all, and its verified audience when classifiable
	 */
	private function embeddedAudience(array $object, string $actorId, ?string $followersUrl): array
	{
		$public = 'https://www.w3.org/ns/activitystreams#Public';
		$recipients = $this->recipientIds($object);
		if ($recipients === []) {
			return [false, null];
		}
		if (in_array($public, $recipients, true)) {
			return [true, Visibility::Public];
		}

		$author = $object['attributedTo'] ?? null;
		$author = is_array($author) ? ActivityStreams::reference($author) : $author;
		$followers = null;
		if (is_string($author) && $author !== '' && rtrim($author, '/') === rtrim($actorId, '/')) {
			// Only the announcer's own collection is verified metadata: the
			// actor document was checked when the signature resolved. A
			// third party's followers URL is unknown on this path, so a
			// claim addressed to the conventional `{author}/followers`
			// guess fails closed instead of borrowing it — otherwise an
			// Announce could stretch a restricted object into an audience
			// its author never addressed.
			$followers = $this->followersCollection($actorId, $followersUrl);
		}
		if ($followers !== null && in_array($followers, $recipients, true)) {
			return [true, Visibility::Followers];
		}

		return [true, null];
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	public function fromAnnounce(string $actorId, array $activity, ?RemotePost $target = null, ?string $followersUrl = null): RemotePost
	{
		$activityId = $this->activityId($activity);
		$object = $activity['object'] ?? null;
		$objectId = $this->targetId($object, 'Announce');

		$embedded = is_array($object) ? $object : [];
		$content = $this->optionalContent($embedded);
		$contentWarning = $this->contentWarning($embedded);
		// A stored canonical row outranks the announcer's embedded copy: the
		// boost snapshot reconciles to what the origin actually published,
		// and the embedded document only fills what the store does not know.
		$objectType = $target?->objectType
			?? RemoteObjectType::fromActivityType($embedded['type'] ?? null)
			?? RemoteObjectType::Note;
		$metadata = $target?->metadata ?? $this->metadata($embedded, $objectType);
		$audience = $this->announcedAudience($actorId, $activity, $embedded, $target, $followersUrl);

		return new RemotePost(
			activityId: $activityId,
			objectId: $objectId,
			actorId: $actorId,
			kind: RemotePostKind::Boost,
			content: $target?->content ?? $content ?? '',
			contentWarning: $target?->contentWarning ?? $contentWarning,
			publishedAt: $this->publishedAt(
				$activity['published'] ?? null,
				$embedded['published'] ?? null,
				$target === null ? null : Time::format($target->publishedAt),
			),
			objectAuthorId: $target?->objectAuthorId ?? $this->announcedObjectAuthor($embedded),
			objectType: $objectType,
			metadata: $metadata,
			quotedObjectId: $target?->quotedObjectId ?? $this->quotedObjectId($embedded),
			inReplyToId: $target?->inReplyToId ?? $this->referenceId($embedded['inReplyTo'] ?? null),
			audience: $audience,
			replyPolicy: $target?->replyPolicy ?? RemoteReplyPolicy::fromObject($embedded),
			hashtags: $target?->hashtags
				?? $this->hashtags($embedded, $target?->content ?? $content ?? '', []),
		);
	}

	/**
	 * Resolves the target of a Delete or Announce.
	 */
	public function targetId(mixed $object, string $context): string
	{
		if (is_string($object) && trim($object) !== '') {
			$id = trim($object);
		} elseif (is_array($object)) {
			$id = $this->objectId($object, $context);
		} else {
			throw new InboxRejectedException(
				'invalid_activity',
				'A ' . $context . ' needs an object id.',
			);
		}

		if (mb_strlen($id) > RemotePost::MAX_ID_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The object id is too long.');
		}

		return $id;
	}

	/**
	 * The updated version of a stored post.
	 *
	 * The embedded object must be the stored one and written by the same
	 * actor; the timestamp is the peer's version marker, used to refuse an
	 * older update after a newer one has been applied.
	 *
	 * Mutable fields merge over the stored row: a field the revision does not
	 * mention keeps its stored value, while a field it carries — even emptied —
	 * replaces it, so an edit can clear a warning, a title or media. Identity
	 * fields (object id, author, published time, quote and reply targets) are
	 * immutable and always stay with the stored row.
	 *
	 * @param array<string, mixed> $activity
	 */
	public function fromUpdate(RemotePost $target, array $activity, ?string $followersUrl = null): RemotePost
	{
		$object = $activity['object'] ?? null;
		if (!is_array($object)) {
			throw new InboxRejectedException('invalid_activity', 'An Update needs an embedded object.');
		}

		return $this->revisionPost(
			$target,
			$object,
			$this->updatedAt($object, $activity['published'] ?? null),
			$this->updateAudienceClaim($target->actorId, $activity, $followersUrl),
		);
	}

	/**
	 * Re-applies a revision an Update claimed before its Create arrived.
	 *
	 * The held object is the same sanitized embedded object the inbox
	 * validated when it buffered the edit, so it goes through the same merge
	 * as a live Update — against the post the Create just stored.
	 *
	 * @param array<string, mixed> $revision
	 */
	public function applyRevision(
		RemotePost $target,
		array $revision,
		DateTimeImmutable $updatedAt,
		?Visibility $audienceClaim,
	): RemotePost {
		return $this->revisionPost($target, $revision, $updatedAt, $audienceClaim);
	}

	/**
	 * The stored post with the revision's mutable fields merged in.
	 *
	 * @param array<string, mixed> $object
	 */
	private function revisionPost(
		RemotePost $target,
		array $object,
		DateTimeImmutable $updatedAt,
		?Visibility $audienceClaim,
	): RemotePost {
		$updated = $this->revision($target, $target->actorId, $object, $updatedAt, $audienceClaim);

		if ($updated['objectId'] !== $target->objectId) {
			throw new InboxRejectedException(
				'invalid_activity',
				'The updated object does not match the stored post.',
			);
		}

		return new RemotePost(
			activityId: $target->activityId,
			objectId: $target->objectId,
			actorId: $target->actorId,
			kind: $target->kind,
			content: $updated['content'],
			contentWarning: $updated['contentWarning'],
			publishedAt: $target->publishedAt,
			objectAuthorId: $target->objectAuthorId,
			deletedAt: $target->deletedAt,
			updatedAt: $updated['updatedAt'],
			objectType: $updated['objectType'],
			metadata: $updated['metadata'],
			quotedObjectId: $target->quotedObjectId,
			inReplyToId: $target->inReplyToId,
			audience: $updated['audience'],
			// A revision that carries no policy keeps the stored one: an
			// ambiguous edit must not silently drop a reply restriction.
			replyPolicy: RemoteReplyPolicy::fromObject($object) ?? $target->replyPolicy,
			hashtags: $this->hashtags(
				$object,
				$updated['content'],
				array_diff($target->hashtags, Hashtags::extract(strip_tags($target->content))),
			),
		);
	}

	/**
	 * The hashtag set a held revision leaves when only its text survived.
	 *
	 * A pending Update whose payload was too large to keep degrades to its
	 * resolved text; like a revision with no `tag` field, the AP-derived tags
	 * of the stored post are preserved and the body is re-scanned.
	 *
	 * @return list<string>
	 */
	public function revisionHashtags(RemotePost $base, string $content): array
	{
		return $this->hashtags(
			[],
			$content,
			array_diff($base->hashtags, Hashtags::extract(strip_tags($base->content))),
		);
	}

	/**
	 * The normalized hashtag set an object claims.
	 *
	 * Two carriers exist: `#tag` markers in the body and `Hashtag` entries in
	 * `tag`. The stored set is their union, so a peer that declares tags
	 * without writing them in the text still surfaces in tag timelines. When
	 * the object carries no `tag` field at all, `$keptTags` — the AP-derived
	 * portion of the stored set — is preserved, matching how the emoji
	 * catalog treats an ambiguous revision.
	 *
	 * @param array<string, mixed> $object
	 * @param list<string> $keptTags
	 *
	 * @return list<string>
	 */
	private function hashtags(array $object, string $content, array $keptTags): array
	{
		$tags = Hashtags::extract(strip_tags($content));
		$apTags = array_key_exists('tag', $object)
			? $this->tagHashtags($object['tag'])
			: $keptTags;

		foreach ($apTags as $tag) {
			if (!in_array($tag, $tags, true)) {
				$tags[] = $tag;
			}
		}

		return $tags;
	}

	/**
	 * The normalized names of an object's `Hashtag` tag entries.
	 *
	 * @return list<string>
	 */
	private function tagHashtags(mixed $tags): array
	{
		if (!is_array($tags)) {
			return [];
		}

		$result = [];
		$seen = [];
		$scanned = 0;
		foreach ($tags as $tag) {
			if (++$scanned > 256) {
				break;
			}

			if (!is_array($tag) || strtolower((string) ($tag['type'] ?? '')) !== 'hashtag') {
				continue;
			}

			$name = $tag['name'] ?? null;
			if (!is_string($name)) {
				continue;
			}

			$normalized = Hashtags::normalize($name);
			if ($normalized === null || isset($seen[$normalized])) {
				continue;
			}

			$seen[$normalized] = true;
			$result[] = $normalized;
		}

		return $result;
	}

	/**
	 * The audience an Update claims, or null when it addresses nobody.
	 *
	 * An edit may narrow who may see a post but never widen it: applying a
	 * widened claim would silently publish restricted content, so a widening
	 * claim is rejected instead of stored.
	 *
	 * @param array<string, mixed> $activity
	 */
	public function resolveUpdateAudience(?Visibility $current, ?Visibility $claim): ?Visibility
	{
		if ($claim === null || $current === null) {
			return $claim ?? $current;
		}

		$rank = static fn (Visibility $v): int => match ($v) {
			Visibility::Public => 0,
			Visibility::Unlisted => 1,
			Visibility::Followers => 2,
			Visibility::Direct => 3,
		};

		if ($rank($claim) < $rank($current)) {
			throw new InboxRejectedException(
				'unsupported_audience',
				'The remote update would widen the post audience.',
			);
		}

		return $claim;
	}

	/**
	 * The most restrictive audience the Update's recipients assert.
	 *
	 * @param array<string, mixed> $activity
	 */
	private function updateAudienceClaim(string $actorId, array $activity, ?string $followersUrl): ?Visibility
	{
		$public = 'https://www.w3.org/ns/activitystreams#Public';
		$followers = $this->followersCollection($actorId, $followersUrl);
		$recipients = [];
		foreach ([$activity, is_array($activity['object'] ?? null) ? $activity['object'] : []] as $document) {
			$recipients = [...$recipients, ...$this->recipientIds($document)];
		}

		if ($recipients === []) {
			return null;
		}
		if (in_array($public, $recipients, true)) {
			return Visibility::Public;
		}
		if (in_array($followers, $recipients, true)) {
			return Visibility::Followers;
		}

		return Visibility::Direct;
	}

	/**
	 * The same validated edit, held until its post arrives.
	 *
	 * @param array<string, mixed> $activity
	 */
	public function pendingUpdate(
		string $actorId,
		array $activity,
		DateTimeImmutable $receivedAt,
		?string $followersUrl = null,
	): PendingRemoteUpdate {
		$object = $activity['object'] ?? null;
		if (!is_array($object)) {
			throw new InboxRejectedException('invalid_activity', 'An Update needs an embedded object.');
		}

		// There is no stored post to merge over yet, so the revision is
		// resolved against an empty base and validated like a Create: it must
		// leave content or typed metadata to render. The sanitized object is
		// held with the entry so the full revision — not just the text — is
		// applied when the Create arrives.
		$updated = $this->revision(
			null,
			$actorId,
			$object,
			$this->updatedAt($object, $activity['published'] ?? null),
			$this->updateAudienceClaim($actorId, $activity, $followersUrl),
		);
		$activityId = $activity['id'] ?? null;

		return new PendingRemoteUpdate(
			objectId: $updated['objectId'],
			actorId: $actorId,
			activityId: is_string($activityId) ? $activityId : $updated['objectId'],
			content: $updated['content'],
			contentWarning: $updated['contentWarning'],
			updatedAt: $updated['updatedAt'],
			receivedAt: $receivedAt,
			// The widening check runs when the pending edit is applied to the
			// created post; the claim is stored unresolved until then.
			audience: $updated['audience'],
			revision: $this->revisionPayload($object),
		);
	}

	/**
	 * The mutable fields an Update's embedded object resolves to.
	 *
	 * `$base` is the stored post the revision merges over, or null when the
	 * revision is validated before its post exists. A field absent from the
	 * object keeps the base value; a field present — even emptied — replaces
	 * it, which is how an edit clears a warning, a title or media.
	 *
	 * @param array<string, mixed> $object
	 *
	 * @return array{objectId: string, content: string, contentWarning: ?string, objectType: RemoteObjectType, metadata: ?RemoteObjectMetadata, updatedAt: DateTimeImmutable, audience: ?Visibility}
	 */
	private function revision(
		?RemotePost $base,
		string $actorId,
		array $object,
		DateTimeImmutable $updatedAt,
		?Visibility $audienceClaim,
	): array {
		$objectAuthor = $this->objectAuthor($object, $actorId);
		if ($objectAuthor !== $actorId) {
			throw new InboxRejectedException(
				'actor_mismatch',
				'The updated object belongs to another actor.',
			);
		}

		$content = $this->optionalContent($object);
		if ($content !== null && mb_strlen($content) > PendingRemoteUpdate::MAX_CONTENT_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The updated content is too long.');
		}

		$type = RemoteObjectType::fromActivityType($object['type'] ?? null) ?? $base?->objectType ?? RemoteObjectType::Note;
		$newContent = $content ?? $base?->content ?? '';
		$metadata = $this->updateMetadata($object, $type, $base?->metadata, $newContent);

		// Like a Create, a revision must leave something to render: a media-only
		// or typed object may have no body, but content and metadata cannot
		// both end up empty.
		if (trim($newContent) === '' && $metadata === null) {
			throw new InboxRejectedException(
				'invalid_activity',
				'An updated object needs content or typed metadata.',
			);
		}

		return [
			'objectId' => $this->objectId($object, 'Update'),
			'content' => $newContent,
			'contentWarning' => array_key_exists('summary', $object) && $object['summary'] !== null
				? $this->contentWarning($object)
				: $base?->contentWarning,
			'objectType' => $type,
			'metadata' => $metadata,
			'updatedAt' => $updatedAt,
			'audience' => $this->resolveUpdateAudience($base?->audience, $audienceClaim),
		];
	}

	/**
	 * The embedded object reduced to the fields a later merge reads.
	 *
	 * Holding the sanitized object — rather than only the resolved text — is
	 * what lets an early Update apply its full revision when the Create
	 * arrives. Only whitelisted fields are kept, attachment lists are capped,
	 * and an oversized payload degrades to the text-only behaviour instead of
	 * growing the buffer.
	 *
	 * @param array<string, mixed> $object
	 *
	 * @return array<string, mixed>|null
	 */
	private function revisionPayload(array $object): ?array
	{
		$fields = [
			'id', 'type', 'attributedTo', 'content', 'contentMap', 'summary', 'name',
			'startTime', 'endTime', 'location', 'externalParticipationUrl',
			'eventStatus', 'duration', 'icon', 'image', 'url', 'updated',
			'attachments', 'attachment', 'tag', 'emoji',
		];

		$payload = [];
		foreach ($fields as $field) {
			if (array_key_exists($field, $object)) {
				$payload[$field] = $object[$field];
			}
		}

		foreach (['attachments', 'attachment', 'tag'] as $field) {
			if (isset($payload[$field]) && is_array($payload[$field]) && count($payload[$field]) > 32) {
				$payload[$field] = array_slice($payload[$field], 0, 32);
			}
		}

		$json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!is_string($json) || mb_strlen($json) > 65_536) {
			return null;
		}

		return $payload;
	}

	/**
	 * The peer's revision marker for an activity's embedded object.
	 *
	 * Creates and Updates order against the same value: the object's
	 * `updated`, else the activity's `published`, else the local clock when
	 * the peer reports no timestamp at all.
	 *
	 * @param array<string, mixed> $activity
	 */
	public function sourceRevision(array $activity): DateTimeImmutable
	{
		$object = $activity['object'] ?? null;

		return $this->updatedAt(is_array($object) ? $object : [], $activity['published'] ?? null);
	}

	/**
	 * The peer's version marker for an update.
	 *
	 * `updated` is the ActivityStreams property for a modified object. A peer
	 * that omits it still gets a monotonic value from its activity, and a
	 * malformed one falls back to the clock rather than rejecting an edit whose
	 * identity checks passed.
	 *
	 * @param array<string, mixed> $object
	 */
	private function updatedAt(array $object, mixed $activityPublished): DateTimeImmutable
	{
		$value = $object['updated'] ?? $activityPublished;
		if (is_string($value) && trim($value) !== '') {
			try {
				return Time::toSecondPrecision(new DateTimeImmutable(trim($value)));
			} catch (Exception) {
				// Fall through to the clock.
			}
		}

		return Time::toSecondPrecision($this->clock->now());
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private function activityId(array $activity): string
	{
		$id = $activity['id'] ?? null;
		if (!is_string($id) || trim($id) === '') {
			throw new InboxRejectedException('invalid_activity', 'An activity needs a string "id".');
		}

		$id = trim($id);
		if (mb_strlen($id) > RemotePost::MAX_ID_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The activity id is too long.');
		}

		return $id;
	}

	/**
	 * @param array<string, mixed> $object
	 */
	private function objectId(array $object, string $context): string
	{
		$id = $object['id'] ?? null;
		if (!is_string($id) || trim($id) === '') {
			throw new InboxRejectedException('invalid_activity', 'A ' . $context . ' object needs an id.');
		}

		$id = trim($id);
		if (mb_strlen($id) > RemotePost::MAX_ID_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The object id is too long.');
		}

		return $id;
	}

	/**
	 * @param array<string, mixed> $object
	 */
	private function contentWarning(array $object): ?string
	{
		$summary = $object['summary'] ?? null;
		if ($summary === null) {
			return null;
		}

		if (!is_string($summary)) {
			throw new InboxRejectedException('invalid_activity', 'A content warning must be a string.');
		}

		$summary = trim($summary);
		if ($summary === '') {
			return null;
		}

		if (mb_strlen($summary) > RemotePost::MAX_WARNING_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The content warning is too long.');
		}

		return $summary;
	}

	/**
	 * The quoted object of a Note.
	 *
	 * FEP-044f sends `quote` (a string or an object with an id); older peers
	 * send only the legacy `quoteUrl`. The reference is stored as a target
	 * only: a foreign authorization is never trusted, and this instance does
	 * not render the quoted content from a peer's word alone.
	 *
	 * @param array<string, mixed> $object
	 */
	private function quotedObjectId(array $object): ?string
	{
		$value = $object['quote'] ?? ($object['quoteUrl'] ?? null);
		if ($value === null) {
			return null;
		}

		$id = is_array($value) ? ($value['id'] ?? ($value['href'] ?? null)) : $value;
		if (!is_string($id) || trim($id) === '') {
			return null;
		}

		$id = trim($id);
		if (mb_strlen($id) > RemotePost::MAX_ID_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The quoted object id is too long.');
		}

		$scheme = parse_url($id, PHP_URL_SCHEME);
		if ($scheme !== 'http' && $scheme !== 'https') {
			throw new InboxRejectedException('invalid_activity', 'The quoted object must be an http(s) URL.');
		}

		return $id;
	}

	private function referenceId(mixed $value): ?string
	{
		if ($value === null || $value === '') {
			return null;
		}

		// AS2 allows inReplyTo to carry a list of ancestor references and
		// real peers send it that way. The first resolvable entry wins,
		// matching RemoteThreadFetcher::firstId so the stored parent agrees
		// with what a later thread fetch computes for the same object.
		if (is_array($value) && array_is_list($value)) {
			foreach ($value as $entry) {
				try {
					$id = $this->referenceId($entry);
				} catch (InboxRejectedException) {
					continue;
				}
				if ($id !== null) {
					return $id;
				}
			}

			return null;
		}

		$id = is_array($value) ? ($value['id'] ?? $value['@id'] ?? $value['href'] ?? null) : $value;
		if (!is_string($id) || trim($id) === '' || mb_strlen(trim($id)) > RemotePost::MAX_ID_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The reply target must have a valid id.');
		}

		$id = trim($id);
		$scheme = parse_url($id, PHP_URL_SCHEME);
		if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
			throw new InboxRejectedException('invalid_activity', 'The reply target must be an http(s) URL.');
		}

		return $id;
	}

	/**
	 * @param array<string, mixed> $object
	 */
	private function optionalContent(array $object): ?string
	{
		$content = $object['content'] ?? null;
		if ($content === null) {
			return null;
		}

		if (!is_string($content)) {
			throw new InboxRejectedException('invalid_activity', 'Announced content must be a string.');
		}

		return $content;
	}

	/**
	 * @param array<string, mixed> $object
	 */
	private function objectAuthor(array $object, string $fallback): string
	{
		$author = $object['attributedTo'] ?? null;
		$author = $author === null ? $fallback : ActivityStreams::reference($author);
		if (!is_string($author) || $author === '') {
			throw new InboxRejectedException('invalid_activity', 'The object author must be an actor id.');
		}

		if (mb_strlen($author) > RemotePost::MAX_ACTOR_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The object author id is too long.');
		}

		return $author;
	}

	/**
	 * @param array<string, mixed> $object
	 */
	private function announcedObjectAuthor(array $object): ?string
	{
		$author = $object['attributedTo'] ?? null;
		if ($author === null) {
			return null;
		}

		$author = ActivityStreams::reference($author);
		if (!is_string($author) || $author === '') {
			throw new InboxRejectedException('invalid_activity', 'The announced author must be an actor id.');
		}

		if (mb_strlen($author) > RemotePost::MAX_ACTOR_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The announced author id is too long.');
		}

		return $author;
	}

	/**
	 * The metadata an Update claims, merged over the stored metadata.
	 *
	 * Each part keeps its stored value while the revision does not mention it
	 * and is replaced — including cleared — once the revision carries the
	 * field. An Event is replaced as a unit when any schedule field appears;
	 * media merges per component so an edit can retitle a Video without
	 * re-sending its sources. `$content` is the body the revision leaves
	 * behind, which the language claim is verified against.
	 *
	 * @param array<string, mixed> $object
	 */
	private function updateMetadata(
		array $object,
		RemoteObjectType $type,
		?RemoteObjectMetadata $base,
		string $content,
	): ?RemoteObjectMetadata
	{
		$title = array_key_exists('name', $object) ? $this->title($object) : $base?->title;

		$event = null;
		if ($type === RemoteObjectType::Event) {
			$eventClaimed = false;
			foreach (['startTime', 'endTime', 'location', 'externalParticipationUrl', 'eventStatus'] as $field) {
				if (array_key_exists($field, $object)) {
					$eventClaimed = true;
					break;
				}
			}

			if ($eventClaimed) {
				$event = $this->event($object, $title ?? $base?->event?->name);
			} elseif ($base?->event !== null) {
				// A retitled event keeps its schedule; the card name follows
				// the object's name like it did at creation.
				$event = $base->event;
				if (array_key_exists('name', $object)) {
					$event = new RemoteEventMetadata(
						name: $title ?? $event->name,
						startsAt: $event->startsAt,
						endsAt: $event->endsAt,
						location: $event->location,
						participationUrl: $event->participationUrl,
						status: $event->status,
						allDay: $event->allDay,
						place: $event->place,
					);
				}
			}
		}

		$media = $type->isMedia() ? $this->updateMedia($object, $base?->media) : null;

		// The language claim is verified against the content the revision
		// leaves behind: new text without a matching contentMap proves
		// nothing, so a stale claim is cleared rather than kept.
		$language = $base?->language;
		if (array_key_exists('contentMap', $object)
			|| (array_key_exists('content', $object) && $object['content'] !== null)
		) {
			$language = $this->contentLanguage($object, $content);
		}

		$emojis = array_key_exists('tag', $object) || array_key_exists('emoji', $object)
			? $this->emojiCatalog($object)
			: ($base?->emojis ?? []);

		if ($title === null && $event === null && $media === null
			&& $language === null && $emojis === []
		) {
			return null;
		}

		return new RemoteObjectMetadata($title, $event, $media, $language, $emojis);
	}

	/**
	 * The media metadata an Update claims, merged per component over the
	 * stored media. `duration`, the thumbnail (`icon`/`image`) and the source
	 * list (`url`) are independent claims: each present field replaces its
	 * stored counterpart, each absent one keeps it.
	 *
	 * @param array<string, mixed> $object
	 */
	private function updateMedia(array $object, ?RemoteMediaMetadata $base): ?RemoteMediaMetadata
	{
		$duration = array_key_exists('duration', $object)
			? $this->durationSeconds($object['duration'])
			: $base?->durationSeconds;

		$thumbnail = $base?->thumbnailUrl;
		if (array_key_exists('icon', $object) || array_key_exists('image', $object)) {
			$thumbnail = $this->url($object['icon'] ?? ($object['image'] ?? null), 'icon');
		}

		$sources = $base?->sources ?? [];
		if (array_key_exists('url', $object)) {
			$sources = $this->mediaSources($object);
		}

		return $this->buildMedia($duration, $thumbnail, $sources);
	}

	/**
	 * @param array<string, mixed> $object
	 */
	private function metadata(array $object, RemoteObjectType $type): ?RemoteObjectMetadata
	{
		$title = $this->title($object);
		$event = $type === RemoteObjectType::Event ? $this->event($object, $title) : null;
		$media = $type->isMedia() ? $this->media($object) : null;
		$language = $this->contentLanguage($object);
		$emojis = $this->emojiCatalog($object);

		if ($title === null && $event === null && $media === null
			&& $language === null && $emojis === []
		) {
			return null;
		}

		return new RemoteObjectMetadata($title, $event, $media, $language, $emojis);
	}

	/**
	 * The language the stored content provably is, or null.
	 *
	 * ActivityStreams software that translates posts (Misskey, Pleroma,
	 * GoToSocial) sends `contentMap`: a language-tag → HTML map beside the
	 * default `content`. The language is only reported when the stored body
	 * is byte-identical to exactly one tagged translation — an unmatched or
	 * ambiguous map proves nothing, so the result stays null rather than
	 * guessing from the actor's instance or the text itself.
	 *
	 * @param array<string, mixed> $object
	 */
	private function contentLanguage(array $object, ?string $storedContent = null): ?string
	{
		$map = $object['contentMap'] ?? null;
		if (!is_array($map)) {
			return null;
		}

		$content = $storedContent ?? $object['content'] ?? null;
		if (!is_string($content)) {
			return null;
		}

		$language = null;
		$scanned = 0;
		foreach ($map as $tag => $text) {
			if (++$scanned > 64) {
				break;
			}

			if (!is_string($tag) || !is_string($text) || $text !== $content) {
				continue;
			}

			if (mb_strlen($tag) > RemoteObjectMetadata::MAX_LANGUAGE_LENGTH
				|| preg_match('/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/D', $tag) !== 1
			) {
				continue;
			}

			if ($language !== null && $language !== $tag) {
				// Two different languages claim the identical stored text.
				return null;
			}

			$language = $tag;
		}

		return $language;
	}

	/**
	 * The custom emoji the object itself declares, verified at ingest.
	 *
	 * Two carriers exist: ActivityStreams `Emoji` entries in `tag` (Mastodon,
	 * Pixelfed, PeerTube) and Misskey's `emoji` map of shortcode → icon URL.
	 * An entry only survives with an absolute https icon — the same rule
	 * emoji reactions already enforce — so a peer cannot mint emoji pointing
	 * at arbitrary or credentialed URLs. Shortcodes are stored without the
	 * surrounding colons, the shape Mastodon clients expect.
	 *
	 * @param array<string, mixed> $object
	 *
	 * @return list<array{shortcode: string, url: string}>
	 */
	private function emojiCatalog(array $object): array
	{
		$emojis = [];
		$seen = [];

		$add = function (mixed $name, mixed $icon) use (&$emojis, &$seen): void {
			if (!is_string($name)) {
				return;
			}

			$shortcode = $this->emojiShortcode($name);
			if ($shortcode === null || isset($seen[$shortcode])
				|| count($emojis) >= RemoteObjectMetadata::MAX_EMOJIS
			) {
				return;
			}

			$url = RemoteEmoji::iconUrl($icon);
			if ($url === null) {
				return;
			}

			$seen[$shortcode] = true;
			$emojis[] = ['shortcode' => $shortcode, 'url' => $url];
		};

		$tags = $object['tag'] ?? null;
		if (is_array($tags)) {
			// The scan is bounded: a post realistically carries a handful of
			// tags, and emoji past the cap are simply not stored.
			$scanned = 0;
			foreach ($tags as $tag) {
				if (++$scanned > 256) {
					break;
				}

				if (!is_array($tag) || ActivityStreams::typeName($tag['type'] ?? null) !== 'Emoji') {
					continue;
				}

				$add($tag['name'] ?? null, $tag['icon'] ?? null);
			}
		}

		$map = $object['emoji'] ?? null;
		if (is_array($map)) {
			$scanned = 0;
			foreach ($map as $name => $icon) {
				if (++$scanned > 256) {
					break;
				}

				$add($name, $icon);
			}
		}

		return $emojis;
	}

	/**
	 * The stored form of an emoji name: `:code:` and `code@host.tld` both
	 * normalize to `code` / `code@host.tld`, the shortcode shape the Mastodon
	 * API reports. Anything outside the bounded charset is not an emoji name.
	 */
	private function emojiShortcode(string $name): ?string
	{
		$name = trim($name);
		if (str_starts_with($name, ':')) {
			$name = substr($name, 1);
		}
		if (str_ends_with($name, ':')) {
			$name = substr($name, 0, -1);
		}

		if ($name === '' || mb_strlen($name) > RemoteObjectMetadata::MAX_SHORTCODE_LENGTH
			|| preg_match('/^[A-Za-z0-9_+.-]{1,50}(?:@[A-Za-z0-9._-]+)?$/D', $name) !== 1
		) {
			return null;
		}

		return $name;
	}

	/**
	 * A title is plain text. Peers send HTML in `name`, and a card must not
	 * turn that into markup, so the tags are stripped before storage.
	 *
	 * @param array<string, mixed> $object
	 */
	private function title(array $object): ?string
	{
		$name = $object['name'] ?? null;
		if ($name === null) {
			return null;
		}

		if (!is_string($name)) {
			throw new InboxRejectedException('invalid_activity', 'A name must be a string.');
		}

		$title = trim(html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		if ($title === '') {
			return null;
		}

		if (mb_strlen($title) > RemoteObjectMetadata::MAX_TITLE_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The title is too long.');
		}

		return $title;
	}

	/**
	 * @param array<string, mixed> $object
	 */
	private function event(array $object, ?string $title): RemoteEventMetadata
	{
		$name = $title ?? $this->title($object);
		if ($name === null) {
			throw new InboxRejectedException('invalid_activity', 'An event needs a name.');
		}

		$startsAt = $this->eventTimestamp($object['startTime'] ?? null);
		if ($startsAt === null) {
			throw new InboxRejectedException('invalid_activity', 'An event needs a valid startTime.');
		}

		$endsAt = $this->eventTimestamp($object['endTime'] ?? null);

		try {
			$place = $this->place($object['location'] ?? null);

			return new RemoteEventMetadata(
				name: $name,
				startsAt: $startsAt[0],
				endsAt: $endsAt[0] ?? null,
				location: $place?->name,
				participationUrl: $this->url($object['externalParticipationUrl'] ?? null, 'externalParticipationUrl'),
				status: RemoteEventStatus::fromActivityValue($object['eventStatus'] ?? null),
				allDay: $startsAt[1] || ($endsAt[1] ?? false),
				place: $place,
			);
		} catch (\InvalidArgumentException $exception) {
			throw new InboxRejectedException('invalid_activity', $exception->getMessage());
		}
	}

	/**
	 * An event bound is either an RFC 3339 instant or, for an all-day event,
	 * a bare calendar date. The flag tells the two apart so exports keep the
	 * peer's all-day semantics instead of guessing a timezone.
	 *
	 * @return array{0: DateTimeImmutable, 1: bool}|null the instant and whether it was a date
	 */
	private function eventTimestamp(mixed $value): ?array
	{
		if ($value === null) {
			return null;
		}

		if (!is_string($value) || trim($value) === '') {
			throw new InboxRejectedException('invalid_activity', 'An event timestamp must be a string.');
		}

		$value = trim($value);
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1) {
			try {
				$day = new DateTimeImmutable($value . 'T00:00:00Z');
			} catch (Exception) {
				throw new InboxRejectedException('invalid_activity', 'An event timestamp is invalid.');
			}

			// DateTimeImmutable rolls impossible dates over (2026-02-30
			// becomes March 2nd); a calendar date must round-trip exactly.
			if ($day->format('Y-m-d') !== $value) {
				throw new InboxRejectedException('invalid_activity', 'An event timestamp is invalid.');
			}

			return [Time::toSecondPrecision($day), true];
		}

		if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
			throw new InboxRejectedException('invalid_activity', 'An event timestamp is not RFC 3339.');
		}

		try {
			return [Time::toSecondPrecision(new DateTimeImmutable($value)), false];
		} catch (Exception) {
			throw new InboxRejectedException('invalid_activity', 'An event timestamp is invalid.');
		}
	}

	/**
	 * The place an Event's `location` claims, kept exactly as published.
	 *
	 * A bare string is a name only; a Place object may add an `address`
	 * (a string or a PostalAddress whose parts are joined in order) and
	 * coordinates from `latitude`/`longitude` or a `geo` GeoCoordinates
	 * object. Out-of-range coordinates are dropped rather than stored —
	 * a malformed fix must not reject the whole event, and nothing is
	 * ever inferred or completed locally.
	 */
	private function place(mixed $value): ?RemotePlaceMetadata
	{
		if ($value === null) {
			return null;
		}

		if (is_string($value)) {
			return $this->placeFromName($value);
		}

		if (!is_array($value)) {
			throw new InboxRejectedException('invalid_activity', 'An event location must be a string or a place name.');
		}

		$name = $value['name'] ?? null;
		if ($name === null) {
			return null;
		}

		if (!is_string($name)) {
			throw new InboxRejectedException('invalid_activity', 'An event location must be a string or a place name.');
		}

		$place = $this->placeFromName($name);
		if ($place === null) {
			return null;
		}

		[$latitude, $longitude] = $this->placeCoordinates($value);

		return new RemotePlaceMetadata(
			name: $place->name,
			address: $this->placeAddress($value['address'] ?? null),
			latitude: $latitude,
			longitude: $longitude,
		);
	}

	private function placeFromName(string $name): ?RemotePlaceMetadata
	{
		$location = trim(html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		if ($location === '') {
			return null;
		}

		if (mb_strlen($location) > RemotePlaceMetadata::MAX_NAME_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The event location is too long.');
		}

		return new RemotePlaceMetadata(name: $location);
	}

	/**
	 * A PostalAddress arrives either as one string or as an object whose
	 * parts (`streetAddress`, `addressLocality`, `addressRegion`,
	 * `postalCode`, `addressCountry`) are joined in that order. Anything
	 * else is ignored: an unreadable address must not hide the place name.
	 */
	private function placeAddress(mixed $value): ?string
	{
		if (is_string($value)) {
			$address = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		} elseif (is_array($value)) {
			$parts = [];
			foreach (['streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry'] as $part) {
				$piece = $value[$part] ?? null;
				if (is_string($piece)) {
					$piece = trim(html_entity_decode(strip_tags($piece), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
					if ($piece !== '') {
						$parts[] = $piece;
					}
				}
			}
			$address = implode(', ', $parts);
		} else {
			return null;
		}

		if ($address === '') {
			return null;
		}

		if (mb_strlen($address) > RemotePlaceMetadata::MAX_ADDRESS_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The event location address is too long.');
		}

		return $address;
	}

	/**
	 * The position of a Place, read from the flat `latitude`/`longitude`
	 * properties or from a `geo` GeoCoordinates object. Coordinates are a
	 * pair: when either side is missing or out of range both are dropped,
	 * so a malformed fix never rejects the event nor survives half-stored.
	 *
	 * @param array<string, mixed> $place
	 *
	 * @return array{0: ?float, 1: ?float}
	 */
	private function placeCoordinates(array $place): array
	{
		$source = $place;
		if (($place['latitude'] ?? null) === null
			&& ($place['longitude'] ?? null) === null
			&& is_array($place['geo'] ?? null)) {
			$source = $place['geo'];
		}

		$latitude = $this->coordinateValue($source['latitude'] ?? null, -90.0, 90.0);
		$longitude = $this->coordinateValue($source['longitude'] ?? null, -180.0, 180.0);

		if ($latitude === null || $longitude === null) {
			return [null, null];
		}

		return [$latitude, $longitude];
	}

	private function coordinateValue(mixed $value, float $minimum, float $maximum): ?float
	{
		if (is_int($value) || is_float($value)) {
			$coordinate = (float) $value;
		} elseif (is_string($value) && is_numeric($value)) {
			$coordinate = (float) $value;
		} else {
			return null;
		}

		return $coordinate >= $minimum && $coordinate <= $maximum ? $coordinate : null;
	}

	/**
	 * @param array<string, mixed> $object
	 */
	private function media(array $object): ?RemoteMediaMetadata
	{
		return $this->buildMedia(
			$this->durationSeconds($object['duration'] ?? null),
			$this->url($object['icon'] ?? ($object['image'] ?? null), 'icon'),
			$this->mediaSources($object),
		);
	}

	/**
	 * @param array<string, string> $sources
	 */
	private function buildMedia(?int $duration, ?string $thumbnail, array $sources): ?RemoteMediaMetadata
	{
		if ($duration === null && $thumbnail === null && $sources === []) {
			return null;
		}

		try {
			return new RemoteMediaMetadata($duration, $thumbnail, $sources);
		} catch (\InvalidArgumentException $exception) {
			throw new InboxRejectedException('invalid_activity', $exception->getMessage());
		}
	}

	/**
	 * The playable sources of a media object, keyed by media type.
	 *
	 * @param array<string, mixed> $object
	 *
	 * @return array<string, string>
	 */
	private function mediaSources(array $object): array
	{
		$sources = [];
		$rawSources = $object['url'] ?? null;
		if (is_string($rawSources) || (is_array($rawSources) && !array_is_list($rawSources))) {
			$rawSources = [$rawSources];
		}

		if (is_array($rawSources)) {
			foreach ($rawSources as $index => $source) {
				$url = $this->url($source, 'url');
				if ($url === null) {
					continue;
				}

				$label = is_array($source) && is_string($source['mediaType'] ?? null) && trim($source['mediaType']) !== ''
					? trim($source['mediaType'])
					: 'source' . $index;
				$sources[$label] = $url;

				if (count($sources) >= RemoteMediaMetadata::MAX_SOURCES) {
					break;
				}
			}
		}

		return $sources;
	}

	private function durationSeconds(mixed $value): ?int
	{
		if (!is_string($value) || preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/D', trim($value), $matches) !== 1) {
			return null;
		}

		$days = isset($matches[1]) && $matches[1] !== '' ? (int) $matches[1] : 0;
		$hours = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : 0;
		$minutes = isset($matches[3]) && $matches[3] !== '' ? (int) $matches[3] : 0;
		$seconds = isset($matches[4]) && $matches[4] !== '' ? (int) $matches[4] : 0;
		$total = $days * 86_400 + $hours * 3_600 + $minutes * 60 + $seconds;

		if ($total < 1 || $total > RemoteMediaMetadata::MAX_DURATION_SECONDS) {
			return null;
		}

		return $total;
	}

	/**
	 * A URL from a string or an ActivityStreams Link object. Only absolute
	 * http(s) URLs are accepted; a peer cannot smuggle a `javascript:` link
	 * into a card or a participation button.
	 */
	private function url(mixed $value, string $field): ?string
	{
		if ($value === null) {
			return null;
		}

		$url = is_array($value) ? ($value['href'] ?? ($value['url'] ?? null)) : $value;
		if ($url === null) {
			return null;
		}

		if (!is_string($url)) {
			throw new InboxRejectedException('invalid_activity', 'The ' . $field . ' must be a URL string.');
		}

		$url = trim($url);
		if ($url === '') {
			return null;
		}

		if (mb_strlen($url) > RemoteMediaMetadata::MAX_URL_LENGTH) {
			throw new InboxRejectedException('invalid_activity', 'The ' . $field . ' is too long.');
		}

		$scheme = parse_url($url, PHP_URL_SCHEME);
		$host = parse_url($url, PHP_URL_HOST);
		if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)
			|| !is_string($host) || $host === ''
		) {
			throw new InboxRejectedException('invalid_activity', 'The ' . $field . ' must be an absolute http(s) URL.');
		}

		return $url;
	}

	private function publishedAt(mixed ...$values): DateTimeImmutable
	{
		foreach ($values as $value) {
			if ($value === null) {
				continue;
			}

			if (!is_string($value) || trim($value) === '') {
				throw new InboxRejectedException('invalid_activity', 'A published timestamp must be a string.');
			}

			$value = trim($value);
			if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
				throw new InboxRejectedException('invalid_activity', 'A published timestamp is not RFC 3339.');
			}

			try {
				return Time::toSecondPrecision(new DateTimeImmutable($value));
			} catch (Exception) {
				throw new InboxRejectedException('invalid_activity', 'A published timestamp is invalid.');
			}
		}

		return Time::toSecondPrecision($this->clock->now());
	}
}
