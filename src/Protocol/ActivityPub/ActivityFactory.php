<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Protocol\ActivityPub;

use AlohaSocial\Core\Domain\Federation\Block;
use AlohaSocial\Core\Domain\Federation\FollowedActor;
use AlohaSocial\Core\Domain\Media\AttachmentPresenter;
use AlohaSocial\Core\Domain\Post\Boost;
use AlohaSocial\Core\Domain\Federation\RemotePoll;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\QuoteGrant;
use AlohaSocial\Core\Domain\Post\ReplyGrant;
use AlohaSocial\Core\Domain\Post\ReplyRule;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Domain\Story\Story;
use AlohaSocial\Core\Exceptions\ConfigurationException;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Service\EmojiService;
use AlohaSocial\Core\Support\Time;
use DateTimeImmutable;
use InvalidArgumentException;

use function array_unique;
use function array_values;
use function hash;
use function hexdec;
use function in_array;
use function is_string;
use function mb_substr;
use function sprintf;
use function strtok;
use function substr;

/**
 * Builds the ActivityStreams documents this instance sends.
 *
 * The ids are derived from the instance URL and the post id, so the same post
 * always produces the same document id — which is what makes a retried
 * delivery idempotent for the receiving server.
 */
final class ActivityFactory
{
	public const CONTEXT = 'https://www.w3.org/ns/activitystreams';

	public const PUBLIC_COLLECTION = 'https://www.w3.org/ns/activitystreams#Public';

	public const FEP_044F_CONTEXT = 'https://w3id.org/fep/044f';

	public const CONFIG_APP = 'social';

	public const CONFIG_URL = 'instance.url';

	public function __construct(
		private readonly Config $config,
		private readonly ?AttachmentPresenter $attachments = null,
		private readonly ?EmojiService $emojis = null,
	) {
	}

	/**
	 * @throws ConfigurationException when the instance URL is missing or not http(s)
	 */
	public function baseUrl(): string
	{
		$url = $this->config->get(self::CONFIG_APP, self::CONFIG_URL);
		if (!is_string($url) || trim($url) === '') {
			throw new ConfigurationException(
				'The instance URL is not configured (' . self::CONFIG_APP . '/' . self::CONFIG_URL . ').',
			);
		}

		$url = rtrim(trim($url), '/');
		$scheme = parse_url($url, PHP_URL_SCHEME);
		if ($scheme !== 'https' && $scheme !== 'http') {
			throw new ConfigurationException('The instance URL must be an absolute http(s) URL: ' . $url);
		}

		return $url;
	}

	public function actorId(string $userId): string
	{
		return $this->baseUrl() . '/@' . rawurlencode($userId);
	}

	/**
	 * A stable actor deletion activity, compatible with the legacy Nextcloud id.
	 *
	 * @return array<string, mixed>
	 */
	public function deleteActor(string $userId): array
	{
		$actorId = $this->actorId($userId);

		return [
			'@context' => self::CONTEXT,
			'id' => $actorId . '#delete',
			'type' => 'Delete',
			'actor' => $actorId,
			'to' => [self::PUBLIC_COLLECTION],
			'object' => $actorId,
		];
	}

	/**
	 * The server-wide inbox advertised by every local actor.
	 *
	 * One endpoint accepts content for all local accounts; the individual
	 * inbox stays the target for Follow and Undo, which are actor-specific.
	 */
	public function sharedInboxId(): string
	{
		return $this->baseUrl() . '/inbox/shared';
	}

	public function keyId(string $userId): string
	{
		return $this->actorId($userId) . '#main-key';
	}

	public function followersId(string $userId): string
	{
		return $this->actorId($userId) . '/followers';
	}

	/**
	 * The following URL the actor document advertises and the collection
	 * route serves.
	 */
	public function followingId(string $userId): string
	{
		return $this->actorId($userId) . '/following';
	}

	/**
	 * The outbox URL the actor document advertises and the outbox route
	 * serves. One function, so a peer never has to guess the id.
	 */
	public function outboxId(string $userId): string
	{
		return $this->actorId($userId) . '/outbox';
	}

	/**
	 * A profile Update's id changes with the profile's update time, while the
	 * actor id and key id stay stable. A retry of one edit therefore carries
	 * the same activity id.
	 */
	public function actorUpdateId(string $userId, DateTimeImmutable $at): string
	{
		return $this->actorId($userId) . '#updates/' . rawurlencode(Time::format($at));
	}

	/**
	 * A signed profile Update whose object is the complete actor document.
	 *
	 * It is addressed to the account's followers, not to the public
	 * collection: a profile is public, but an update delivery is fan-out.
	 *
	 * @param array<string, mixed> $actorDocument
	 *
	 * @return array<string, mixed>
	 */
	public function updateActor(string $userId, array $actorDocument, DateTimeImmutable $at): array
	{
		return [
			'@context' => self::CONTEXT,
			'id' => $this->actorUpdateId($userId, $at),
			'type' => 'Update',
			'actor' => $this->actorId($userId),
			'published' => Time::format($at),
			'to' => [$this->followersId($userId)],
			'object' => $actorDocument,
		];
	}

	/**
	 * A Move id derived from both actor URLs.
	 *
	 * The stable pair makes a retried move the same activity for a peer and
	 * prevents a second move record for the same destination. Post ids, keys
	 * and actor URLs are deliberately not part of the transformation.
	 */
	public function moveId(string $originActorId, string $targetActorId): string
	{
		return $this->baseUrl() . '/api/v1/account-moves/'
			. rawurlencode(substr(hash('sha256', $originActorId . "\0" . $targetActorId), 0, 32));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function move(string $originActorId, string $targetActorId): array
	{
		return [
			'@context' => self::CONTEXT,
			'id' => $this->moveId($originActorId, $targetActorId),
			'type' => 'Move',
			'actor' => $originActorId,
			'object' => $originActorId,
			'target' => $targetActorId,
			'to' => [$targetActorId],
		];
	}

	public function followId(string $followedId): string
	{
		return $this->baseUrl() . '/api/v1/following/' . rawurlencode($followedId) . '/follow';
	}

	/**
	 * @return array<string, mixed>
	 */
	public function followActor(string $localUserId, FollowedActor $followed): array
	{
		return [
			'@context' => self::CONTEXT,
			'id' => $this->followId($followed->id),
			'type' => 'Follow',
			'actor' => $this->actorId($localUserId),
			'object' => $followed->actorId,
			'to' => [$followed->actorId],
		];
	}

	/**
	 * An Undo of a Follow, embedding the original Follow so the peer can match
	 * it without storing the activity id itself.
	 *
	 * @return array<string, mixed>
	 */
	public function undoFollow(string $localUserId, FollowedActor $followed): array
	{
		$follow = $this->followActor($localUserId, $followed);

		return [
			'@context' => self::CONTEXT,
			'id' => $this->followId($followed->id) . '/undo',
			'type' => 'Undo',
			'actor' => $follow['actor'],
			'object' => $follow,
			'to' => [$followed->actorId],
		];
	}

	public function noteId(Post $post): string
	{
		return $this->noteIdFor($post->id);
	}

	public function noteIdFor(string $postId): string
	{
		return $this->baseUrl() . '/api/v1/posts/' . rawurlencode($postId);
	}

	/**
	 * The replies collection of one local post, addressed under the author's
	 * actor URL the way the reference's `/@{username}/{token}/replies` is.
	 */
	public function postRepliesId(string $authorId, string $postId): string
	{
		return $this->postCollectionId($authorId, $postId, 'replies');
	}

	/**
	 * The likes collection of one local post: the observed members, never a
	 * peer-reported total.
	 */
	public function postLikesId(string $authorId, string $postId): string
	{
		return $this->postCollectionId($authorId, $postId, 'likes');
	}

	/**
	 * The shares collection of one local post: the observed `Announce`
	 * members under the name ActivityStreams peers already use.
	 */
	public function postSharesId(string $authorId, string $postId): string
	{
		return $this->postCollectionId($authorId, $postId, 'shares');
	}

	private function postCollectionId(string $authorId, string $postId, string $kind): string
	{
		return $this->actorId($authorId) . '/' . rawurlencode($postId) . '/' . $kind;
	}

	/**
	 * The reverse of {@see noteIdFor()}, for activities that name one of our
	 * posts. A foreign URL, an extra path segment or another base is not ours.
	 */
	public function postIdFromUrl(string $url): ?string
	{
		$prefix = $this->baseUrl() . '/api/v1/posts/';
		if (!str_starts_with($url, $prefix)) {
			return null;
		}

		$id = rawurldecode(substr($url, strlen($prefix)));
		if ($id === '' || str_contains($id, '/') || str_contains($id, '?')) {
			return null;
		}

		return $id;
	}

	/**
	 * The FEP-044f QuoteRequest id of one local quoting post.
	 */
	public function quoteRequestId(string $quotePostId): string
	{
		return $this->noteIdFor($quotePostId) . '/quote-request';
	}

	/**
	 * The dereferenceable authorization document id of a quote grant.
	 */
	public function quoteAuthorizationId(string $grantId): string
	{
		return $this->baseUrl() . '/api/v1/quote-authorizations/' . rawurlencode($grantId);
	}

	/**
	 * A FEP-044f QuoteRequest: the quoting post asks to quote the object.
	 *
	 * @return array<string, mixed>
	 */
	public function quoteRequest(
		string $localUserId,
		string $quotePostId,
		string $quotedObjectId,
		string $targetActorId,
	): array {
		return [
			'@context' => [self::CONTEXT, self::FEP_044F_CONTEXT],
			'id' => $this->quoteRequestId($quotePostId),
			'type' => 'QuoteRequest',
			'actor' => $this->actorId($localUserId),
			'object' => $quotedObjectId,
			'instrument' => $this->noteIdFor($quotePostId),
			'to' => [$targetActorId],
		];
	}

	/**
	 * The quoted author's Accept, embedding the request it answers.
	 *
	 * `result` is the authorization document itself, so the requester can
	 * check the exact grant before it publishes the quote.
	 *
	 * @param array<string, mixed> $request
	 *
	 * @return array<string, mixed>
	 */
	public function acceptQuoteRequest(string $localUserId, array $request, QuoteGrant $grant): array
	{
		$activity = [
			'@context' => [self::CONTEXT, self::FEP_044F_CONTEXT],
			'id' => $this->quoteAuthorizationId($grant->id) . '/accept',
			'type' => 'Accept',
			'actor' => $this->actorId($localUserId),
			'object' => $request,
			'result' => $this->quoteAuthorization($grant),
		];

		if ($grant->actorId !== '') {
			$activity['to'] = [$grant->actorId];
		}

		return $activity;
	}

	/**
	 * @param array<string, mixed> $request
	 *
	 * @return array<string, mixed>
	 */
	public function rejectQuoteRequest(string $localUserId, array $request, string $targetActorId): array
	{
		return [
			'@context' => [self::CONTEXT, self::FEP_044F_CONTEXT],
			'id' => (string) ($request['id'] ?? $this->baseUrl()) . '/reject',
			'type' => 'Reject',
			'actor' => $this->actorId($localUserId),
			'object' => $request,
			'to' => [$targetActorId],
		];
	}

	/**
	 * The dereferenceable FEP-044f QuoteAuthorization.
	 *
	 * @return array<string, mixed>
	 */
	public function quoteAuthorization(QuoteGrant $grant): array
	{
		return [
			'@context' => [self::CONTEXT, self::FEP_044F_CONTEXT],
			'id' => $this->quoteAuthorizationId($grant->id),
			'type' => 'QuoteAuthorization',
			'attributedTo' => $grant->quotedActorId,
			'interactingObject' => $grant->interactingObjectId,
			'interactionTarget' => $grant->quotedObjectId,
		];
	}

	/**
	 * The dereferenceable authorization document id of a reply grant.
	 */
	public function replyAuthorizationId(string $grantId): string
	{
		return $this->baseUrl() . '/api/v1/reply-authorizations/' . rawurlencode($grantId);
	}

	/**
	 * The post author's Accept of a gts:ReplyRequest. `result` is the
	 * authorization URL the requester dereferences, matching what
	 * GoToSocial's own servers send.
	 *
	 * @param array<string, mixed> $request
	 *
	 * @return array<string, mixed>
	 */
	public function acceptReplyRequest(string $localUserId, array $request, ReplyGrant $grant): array
	{
		return [
			'@context' => [self::CONTEXT],
			'id' => $this->replyAuthorizationId($grant->id) . '/accept',
			'type' => 'Accept',
			'actor' => $this->actorId($localUserId),
			'object' => $request,
			'result' => $this->replyAuthorizationId($grant->id),
			'to' => [$grant->replyActorId],
		];
	}

	/**
	 * The post author's Reject of a gts:ReplyRequest.
	 *
	 * @param array<string, mixed> $request
	 *
	 * @return array<string, mixed>
	 */
	public function rejectReplyRequest(string $localUserId, array $request, string $targetActorId): array
	{
		return [
			'@context' => [self::CONTEXT],
			'id' => (string) ($request['id'] ?? $this->baseUrl()) . '/reject',
			'type' => 'Reject',
			'actor' => $this->actorId($localUserId),
			'object' => $request,
			'to' => [$targetActorId],
		];
	}

	/**
	 * The dereferenceable ReplyAuthorization document.
	 *
	 * @return array<string, mixed>
	 */
	public function replyAuthorization(ReplyGrant $grant): array
	{
		return [
			'@context' => [self::CONTEXT],
			'id' => $this->replyAuthorizationId($grant->id),
			'type' => 'ReplyAuthorization',
			'attributedTo' => $this->actorId($grant->authorId),
			'interactingObject' => $grant->replyObjectId,
			'interactionTarget' => $grant->targetObjectId,
		];
	}

	/**
	 * @param bool $asVideo serialize the object as a `Video` for peers that
	 *                      need that shape; falls back to the `Note` when the
	 *                      post cannot make a valid one. The object id, the
	 *                      activity id and the audience are identical either
	 *                      way, so a peer never sees two objects.
	 *
	 * @return array<string, mixed>
	 */
	public function createNote(Post $post, bool $asVideo = false): array
	{
		$audience = $this->audience($post);

		return [
			'@context' => self::CONTEXT,
			'id' => $this->noteId($post) . '/activity',
			'type' => 'Create',
			'actor' => $this->actorId($post->authorId),
			'published' => Time::format($post->publishedAt),
			'to' => $audience['to'],
			'cc' => $audience['cc'],
			'object' => $this->note($post, $asVideo),
		];
	}

	/**
	 * An Update of the same note.
	 *
	 * The object keeps the id its Create used, and the activity id carries the
	 * revision: a retried delivery of one edit is one activity for the peer,
	 * while the next edit is a version it has not applied yet. A resend that
	 * is not an edit — the photo tag list changed — passes a discriminator so
	 * its activity id stays unique instead of colliding with the last edit's.
	 *
	 * @return array<string, mixed>
	 */
	public function updateNote(Post $post, DateTimeImmutable $at, bool $asVideo = false, ?string $discriminator = null): array
	{
		$audience = $this->audience($post);
		$object = $this->note($post, $asVideo);
		// Mastodon only treats an Update as an edit when the object carries a
		// newer `updated` timestamp; without it the content change is ignored.
		$object['updated'] = Time::format($at);

		return [
			'@context' => self::CONTEXT,
			'id' => $this->noteId($post) . '/update/' . $post->revision
				. ($discriminator === null ? '' : '/' . $discriminator),
			'type' => 'Update',
			'actor' => $this->actorId($post->authorId),
			'published' => Time::format($at),
			'to' => $audience['to'],
			'cc' => $audience['cc'],
			'object' => $object,
		];
	}

	/**
	 * The note as a standalone dereferenceable document.
	 *
	 * Peers resolve the object id of an inbound or outbound activity by
	 * fetching it; the reply is the same note Create and Update embed,
	 * wrapped in a context so the document stands alone.
	 *
	 * @return array<string, mixed>
	 */
	public function noteDocument(Post $post): array
	{
		return ['@context' => self::CONTEXT] + $this->note($post);
	}

	/**
	 * The note document itself, shared by Create and Update.
	 *
	 * @return array<string, mixed>
	 */
	private function note(Post $post, bool $asVideo = false): array
	{
		$actor = $this->actorId($post->authorId);
		$noteId = $this->noteId($post);
		$audience = $this->audience($post);

		$note = [
			'id' => $noteId,
			'type' => 'Note',
			'attributedTo' => $actor,
			// Plain text for now: the core does not render HTML, and claiming
			// text/html over an unescaped string would be a cross-server XSS.
			'content' => $post->content,
			'mediaType' => 'text/plain',
			'published' => Time::format($post->publishedAt),
			'to' => $audience['to'],
			'cc' => $audience['cc'],
			'sensitive' => $post->contentWarning !== null,
		];

		if ($post->contentWarning !== null) {
			$note['summary'] = $post->contentWarning;
		}

		if ($post->poll !== null) {
			// A poll is a Question on the wire, not a Note with poll-shaped
			// extras: peers only render voting UI (and accept vote replies
			// against the options) for oneOf/anyOf. Counts ride in each
			// option's replies collection, mirroring what our own inbox
			// import reads back; endTime carries the expiry (the factory
			// has no clock, so no `closed` marker is stamped here).
			$note['type'] = 'Question';
			$options = [];
			foreach ($post->poll->options as $option) {
				$options[] = [
					'type' => 'Note',
					'name' => $option->title,
					'replies' => [
						'type' => 'Collection',
						'totalItems' => $option->votesCount,
					],
				];
			}
			$note[$post->poll->multiple ? 'anyOf' : 'oneOf'] = $options;
			$note['endTime'] = Time::format($post->poll->expiresAt);
			$note['votersCount'] = $post->poll->votersCount;
		}

		if ($post->language !== null) {
			$note['contentMap'] = [$post->language => $post->content];
		}

		if ($post->remoteParentObjectId !== null) {
			// A remote parent keeps its canonical object id — rewriting it to
			// a local URL would break the thread on every peer.
			$note['inReplyTo'] = $post->remoteParentObjectId;
		} elseif ($post->inReplyToId !== null) {
			$note['inReplyTo'] = $this->baseUrl()
				. '/api/v1/posts/' . rawurlencode($post->inReplyToId);
		}

		// The remote parent author is a conversation participant: putting it
		// in cc lets the peer render and notify the reply correctly without
		// widening the declared audience.
		if ($post->remoteParentAuthorId !== null
			&& !in_array($post->remoteParentAuthorId, $note['cc'], true)
		) {
			$note['cc'][] = $post->remoteParentAuthorId;
		}

		// Every post advertises its engagement collections so an AP peer can
		// resolve the same observed membership the REST collections serve.
		// The links are plain URLs: the collections enforce the visibility
		// rule themselves, so advertising them on a restricted post leaks
		// nothing the document did not already say.
		$note['replies'] = $this->postRepliesId($post->authorId, $post->id);
		$note['likes'] = $this->postLikesId($post->authorId, $post->id);
		$note['shares'] = $this->postSharesId($post->authorId, $post->id);

		// Only an accepted quote is advertised. A pending or rejected quote
		// must not make a peer render an unapproved reference, and the
		// authorization is what lets the quoted author verify the grant.
		if ($post->quotedObjectId !== null && $post->quoteState?->isAccepted() === true) {
			$note['quote'] = $post->quotedObjectId;
			$note['quoteUrl'] = $post->quotedObjectId;
			if ($post->quoteAuthorizationId !== null) {
				$note['quoteAuthorization'] = $post->quoteAuthorizationId;
			}
		}

		// The same serialized note is what delivery and the outbox send, so
		// the attachment url is built once from the media service and every
		// consumer sees the identical entry.
		$attachments = $this->attachments?->presentActivityAttachments($post) ?? [];
		if ($attachments !== []) {
			$note['attachment'] = $attachments;
		}

		// A restricted reply rule is published as the interactionPolicy
		// canReply clause GoToSocial and Mastodon read: the automaticApproval
		// list names the author's actor id and every account the rule admits.
		// The stored snapshot keeps this layer free of follow and list state;
		// a post without one still names its author so the author is never
		// locked out of their own thread.
		if (ReplyRule::fromStored($post->replyRule)->isRestricted()) {
			$grantees = $post->replyGrantees === [] ? [$actor] : $post->replyGrantees;
			$note['interactionPolicy'] = [
				'canReply' => [
					'automaticApproval' => array_values(array_unique($grantees)),
				],
			];
		}

		// Custom emoji are advertised as ActivityStreams Emoji tags pointing at
		// this instance's stable icon URL, so a peer renders the same verified
		// image instead of guessing at the shortcode. Only catalog emoji are
		// tagged; an unknown `:shortcode:` stays plain text.
		$emojiTags = $this->emojis?->activityTags($post->content) ?? [];
		if ($emojiTags !== []) {
			$note['tag'] = $emojiTags;
		}

		return $asVideo ? $this->videoNote($note, $post) : $note;
	}

	/**
	 * The note reshaped as the `Video` object video-first peers publish.
	 *
	 * The object keeps the note's id, actor, audience, body and attachment
	 * list — only the type and the media fields change, so a peer that
	 * fetched the canonical document and one that got this variant still
	 * agree on what the post is. `attachment` stays for Mastodon-family
	 * readers that understand it but not `Video`.
	 *
	 * A post that cannot satisfy the strict shape — not exactly one video,
	 * no playable duration, no poster — stays the `Note` it was: a rejected
	 * `Video` would hide the post entirely, which is worse than a plain one.
	 *
	 * @param array<string, mixed> $note
	 *
	 * @return array<string, mixed>
	 */
	private function videoNote(array $note, Post $post): array
	{
		$video = $this->attachments?->presentActivityVideo($post);
		if ($video === null) {
			return $note;
		}

		$note['type'] = 'Video';
		// Video-first peers accept markdown or html bodies only; the core
		// stores plain text, which is valid markdown.
		$note['mediaType'] = 'text/markdown';
		$note['name'] = $this->videoName($note, $video['alt']);
		$note['uuid'] = $this->videoUuid((string) $note['id']);
		$note['updated'] = Time::format($post->editedAt ?? $post->publishedAt);
		$note['duration'] = 'PT' . $video['duration_seconds'] . 'S';
		$note['icon'] = [$video['icon']];
		$note['url'] = [
			[
				'type' => 'Link',
				'mediaType' => 'text/html',
				'href' => $note['id'],
			],
			[
				'type' => 'Link',
				'mediaType' => $video['media_type'],
				'href' => $video['url'],
				'width' => $video['width'],
				'height' => $video['height'],
				'size' => $video['size'],
			],
		];
		$note['views'] = 0;
		$note['state'] = 1;
		$note['waitTranscoding'] = false;
		$note['downloadEnabled'] = true;
		$note['isLiveBroadcast'] = false;

		return $note;
	}

	/**
	 * What to call the video: the author's first line where they wrote one,
	 * else the alt text, else a placeholder — `name` is how the video is
	 * listed and a blank row is worse than a dull one.
	 *
	 * @param array<string, mixed> $note
	 */
	private function videoName(array $note, ?string $alt): string
	{
		$content = is_string($note['content'] ?? null) ? $note['content'] : '';
		foreach ([$content, $alt] as $candidate) {
			if (!is_string($candidate)) {
				continue;
			}

			$firstLine = trim((string) strtok($candidate, "\n"));
			if ($firstLine !== '') {
				return mb_substr($firstLine, 0, 120);
			}
		}

		return 'Video';
	}

	/**
	 * A UUID derived from the object id, since strict peers refuse a `Video`
	 * without one and a redelivered video must be the same video. Version 4
	 * is the only version their validator accepts.
	 */
	private function videoUuid(string $objectId): string
	{
		$hash = hash('sha1', 'alohasocial:video:' . $objectId);

		return sprintf(
			'%s-%s-4%s-%x%s-%s',
			substr($hash, 0, 8),
			substr($hash, 8, 4),
			substr($hash, 13, 3),
			// the variant: one of 8, 9, a or b
			(hexdec($hash[16]) & 0x3) | 0x8,
			substr($hash, 17, 3),
			substr($hash, 20, 12),
		);
	}

	/**
	 * A Pixelfed-compatible Story object, addressed only to followers.
	 *
	 * The Story is never added to the public collection. The attachment URL
	 * is supplied by the caller because the media service owns local URLs;
	 * a remote-imported story passes its stored remote URL through unchanged.
	 *
	 * @return array<string, mixed>
	 */
	public function story(Story $story, ?string $attachmentUrl = null, ?string $mediaType = null): array
	{
		$object = [
			'id' => $story->objectId,
			'type' => 'Story',
			'attributedTo' => $this->actorId($story->ownerId),
			'content' => $story->caption,
			'mediaType' => 'text/plain',
			'published' => Time::format($story->createdAt),
			'endTime' => Time::format($story->expiresAt),
			'to' => [$this->followersId($story->ownerId)],
		];

		$url = $attachmentUrl ?? $story->remoteMediaUrl;
		if ($url !== null) {
			$object['attachment'] = [[
				'type' => 'Document',
				'mediaType' => $mediaType ?? 'application/octet-stream',
				'url' => $url,
			]];
		}

		return $object;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function addStory(Story $story, ?string $attachmentUrl = null, ?string $mediaType = null): array
	{
		return [
			'@context' => self::CONTEXT,
			'id' => $story->objectId . '/activity',
			'type' => 'Add',
			'actor' => $this->actorId($story->ownerId),
			'published' => Time::format($story->createdAt),
			'to' => [$this->followersId($story->ownerId)],
			'object' => $this->story($story, $attachmentUrl, $mediaType),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function deleteStory(Story $story, DateTimeImmutable $at): array
	{
		return [
			'@context' => self::CONTEXT,
			'id' => $story->objectId . '/delete',
			'type' => 'Delete',
			'actor' => $this->actorId($story->ownerId),
			'published' => Time::format($at),
			'to' => [$this->followersId($story->ownerId)],
			'object' => [
				'id' => $story->objectId,
				'type' => 'Tombstone',
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function deleteNote(Post $post, DateTimeImmutable $at): array
	{
		$audience = $this->audience($post);
		$noteId = $this->noteId($post);

		return [
			'@context' => self::CONTEXT,
			'id' => $noteId . '/delete',
			'type' => 'Delete',
			'actor' => $this->actorId($post->authorId),
			'published' => Time::format($at),
			'to' => $audience['to'],
			'cc' => $audience['cc'],
			'object' => [
				'id' => $noteId,
				'type' => 'Tombstone',
			],
		];
	}

	/**
	 * An Accept of a remote Follow.
	 *
	 * The original Follow is embedded unchanged, so the peer can match the
	 * Accept to its request without having stored the activity id itself.
	 *
	 * @param array<string, mixed> $follow
	 *
	 * @return array<string, mixed>
	 */
	public function rejectFollow(string $localUserId, string $followerId, array $follow): array
	{
		$activity = [
			'@context' => self::CONTEXT,
			'id' => $this->baseUrl() . '/api/v1/followers/' . rawurlencode($followerId) . '/reject',
			'type' => 'Reject',
			'actor' => $this->actorId($localUserId),
			'object' => $follow,
		];

		$target = $follow['actor'] ?? null;
		if (is_string($target) && $target !== '') {
			$activity['to'] = [$target];
		}

		return $activity;
	}

	/**
	 * @param array<string, mixed> $follow
	 *
	 * @return array<string, mixed>
	 */
	public function acceptFollow(string $localUserId, string $followerId, array $follow): array
	{
		$activity = [
			'@context' => self::CONTEXT,
			'id' => $this->baseUrl() . '/api/v1/followers/' . rawurlencode($followerId) . '/accept',
			'type' => 'Accept',
			'actor' => $this->actorId($localUserId),
			'object' => $follow,
		];

		$target = $follow['actor'] ?? null;
		if (is_string($target) && $target !== '') {
			$activity['to'] = [$target];
		}

		return $activity;
	}

	/**
	 * @return array{to: list<string>, cc: list<string>}
	 */
	private function audience(Post $post): array
	{
		$followers = $this->followersId($post->authorId);

		return match ($post->visibility) {
			Visibility::Public => [
				'to' => [self::PUBLIC_COLLECTION],
				'cc' => [$followers],
			],
			Visibility::Unlisted => [
				'to' => [$followers],
				'cc' => [self::PUBLIC_COLLECTION],
			],
			Visibility::Followers => [
				'to' => [$followers],
				'cc' => [],
			],
			Visibility::Direct => [
				'to' => array_map(fn (string $recipientId): string => $this->actorId($recipientId), $post->recipientIds),
				'cc' => [],
			],
		};
	}

	/**
	 * The Like id of one local account on one object.
	 *
	 * Without `$at` the id is derived from the pair, which keeps legacy rows
	 * and their Undo addressable. A timestamp makes each new lifecycle —
	 * like, undo, like again — a distinct activity id, so a receiver's replay
	 * log cannot swallow the second Like as a retransmission.
	 */
	public function likeId(string $localUserId, string $objectId, ?DateTimeImmutable $at = null): string
	{
		return $this->interactionId('likes', $localUserId, $objectId, $at?->format('U.u') ?? '');
	}

	/**
	 * @return array<string, mixed>
	 */
	public function like(string $localUserId, string $objectId, ?string $activityId = null): array
	{
		return [
			'@context' => self::CONTEXT,
			'id' => $activityId ?? $this->likeId($localUserId, $objectId),
			'type' => 'Like',
			'actor' => $this->actorId($localUserId),
			'object' => $objectId,
		];
	}

	/**
	 * @param ?string $likeActivityId the stored Like's activity id; the Undo
	 *                               embeds it unchanged and derives its own id
	 *                               from it, so each lifecycle stays unique
	 *
	 * @return array<string, mixed>
	 */
	public function undoLike(string $localUserId, string $objectId, ?string $likeActivityId = null): array
	{
		$likeActivityId ??= $this->likeId($localUserId, $objectId);

		return [
			'@context' => self::CONTEXT,
			'id' => $likeActivityId . '/undo',
			'type' => 'Undo',
			'actor' => $this->actorId($localUserId),
			'object' => $this->like($localUserId, $objectId, $likeActivityId),
		];
	}

	/** Stable identity for sharing a remote object with followers. */
	public function remoteBoostId(string $localUserId, string $objectId, ?DateTimeImmutable $at = null): string
	{
		return $this->interactionId('boosts', $localUserId, $objectId, $at?->format('U.u') ?? '');
	}

	/** @return array<string, mixed> */
	public function announceRemote(string $localUserId, string $objectId, ?string $activityId = null): array
	{
		$actor = $this->actorId($localUserId);
		return [
			'@context' => self::CONTEXT,
			'id' => $activityId ?? $this->remoteBoostId($localUserId, $objectId),
			'type' => 'Announce',
			'actor' => $actor,
			'object' => $objectId,
			'to' => [self::PUBLIC_COLLECTION],
			'cc' => [$actor . '/followers'],
		];
	}

	/** @return array<string, mixed> */
	public function undoRemoteAnnounce(string $localUserId, string $objectId, ?string $activityId = null): array
	{
		$activityId ??= $this->remoteBoostId($localUserId, $objectId);
		return [
			'@context' => self::CONTEXT,
			'id' => $activityId . '/undo',
			'type' => 'Undo',
			'actor' => $this->actorId($localUserId),
			'object' => $this->announceRemote($localUserId, $objectId, $activityId),
		];
	}

	public function reactionId(string $localUserId, string $objectId, string $emoji, ?DateTimeImmutable $at = null): string
	{
		return $this->interactionId('reactions', $localUserId, $objectId, $emoji . ($at?->format('U.u') ?? ''));
	}

	/**
	 * A FEP-044f EmojiReact. `content` is the emoji itself; the core only
	 * sends Unicode emoji, so no custom-emoji tag is attached.
	 *
	 * @return array<string, mixed>
	 */
	public function emojiReact(string $localUserId, string $objectId, string $emoji, ?string $activityId = null): array
	{
		return [
			'@context' => self::CONTEXT,
			'id' => $activityId ?? $this->reactionId($localUserId, $objectId, $emoji),
			'type' => 'EmojiReact',
			'actor' => $this->actorId($localUserId),
			'object' => $objectId,
			'content' => $emoji,
		];
	}

	/**
	 * @param ?string $reactionActivityId the stored EmojiReact's activity id;
	 *                                    the Undo embeds it unchanged and
	 *                                    derives its own id from it
	 *
	 * @return array<string, mixed>
	 */
	public function undoEmojiReact(string $localUserId, string $objectId, string $emoji, ?string $reactionActivityId = null): array
	{
		$reactionActivityId ??= $this->reactionId($localUserId, $objectId, $emoji);

		return [
			'@context' => self::CONTEXT,
			'id' => $reactionActivityId . '/undo',
			'type' => 'Undo',
			'actor' => $this->actorId($localUserId),
			'object' => $this->emojiReact($localUserId, $objectId, $emoji, $reactionActivityId),
		];
	}

	private function interactionId(string $kind, string $localUserId, string $objectId, string $emoji): string
	{
		return $this->baseUrl() . '/api/v1/' . $kind . '/' . rawurlencode(substr(hash(
			'sha256',
			$localUserId . "\0" . $objectId . "\0" . $emoji,
		), 0, 32));
	}

	/**
	 * A signed vote on a remote Question.
	 *
	 * Mastodon sends one `Note` per selected choice, with the option title as
	 * `name` and the question URL as `inReplyTo`. The activity id is derived
	 * from the voter, the question and the choice, so retrying the same vote
	 * cannot count twice on the receiving side.
	 *
	 * @return array<string, mixed>
	 */
	public function pollVote(string $localUserId, RemotePoll $poll, int $position, DateTimeImmutable $at): array
	{
		$title = $poll->optionTitle($position);
		if ($title === null) {
			throw new InvalidArgumentException('The poll has no such option.');
		}

		$actorId = $this->actorId($localUserId);
		$digest = substr(hash('sha256', $poll->objectId . "\n" . $localUserId . "\n" . $title), 0, 32);
		$noteId = $this->baseUrl() . '/api/v1/poll-votes/' . $digest;

		return [
			'@context' => self::CONTEXT,
			'id' => $noteId . '/activity',
			'type' => 'Create',
			'actor' => $actorId,
			'published' => Time::format($at),
			'to' => [$poll->actorId],
			'object' => [
				'id' => $noteId,
				'type' => 'Note',
				'attributedTo' => $actorId,
				'inReplyTo' => $poll->objectId,
				'name' => $title,
				'to' => [$poll->actorId],
				'published' => Time::format($at),
			],
		];
	}

	public function boostId(Boost $boost): string
	{
		return $this->baseUrl() . '/api/v1/boosts/' . rawurlencode($boost->id);
	}

	/**
	 * The Announce that shares a public or unlisted post.
	 *
	 * A boost is always addressed to the public collection: boosting a post
	 * whose audience is narrower would turn the booster into a new audience
	 * member and leak it to the booster's followers.
	 *
	 * @return array<string, mixed>
	 */
	public function announce(Boost $boost): array
	{
		$actor = $this->actorId($boost->userId);

		return [
			'@context' => self::CONTEXT,
			'id' => $this->boostId($boost) . '/activity',
			'type' => 'Announce',
			'actor' => $actor,
			'published' => Time::format($boost->createdAt),
			'object' => $this->noteIdFor($boost->postId),
			'to' => [self::PUBLIC_COLLECTION],
			'cc' => [$this->followersId($boost->userId)],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function undoAnnounce(Boost $boost): array
	{
		return [
			'@context' => self::CONTEXT,
			'id' => $this->boostId($boost) . '/activity/undo',
			'type' => 'Undo',
			'actor' => $this->actorId($boost->userId),
			'object' => $this->announce($boost),
			'to' => [self::PUBLIC_COLLECTION],
			'cc' => [$this->followersId($boost->userId)],
		];
	}

	public function blockId(Block $block): string
	{
		return $this->baseUrl() . '/api/v1/blocks/' . rawurlencode($block->id) . '/block';
	}

	/**
	 * A remote actor is blocked for one local account. The object is the
	 * actor URL, not a local block id, and `to` addresses that actor so a
 * peer can match the activity to its own account.
	 *
	 * @return array<string, mixed>
	 */
	public function blockActor(Block $block): array
	{
		return [
			'@context' => self::CONTEXT,
			'id' => $this->blockId($block),
			'type' => 'Block',
			'actor' => $this->actorId($block->localUserId),
			'object' => $block->actorId,
			'to' => [$block->actorId],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function undoBlock(Block $block): array
	{
		return [
			'@context' => self::CONTEXT,
			'id' => $this->blockId($block) . '/undo',
			'type' => 'Undo',
			'actor' => $this->actorId($block->localUserId),
			'object' => $this->blockActor($block),
			'to' => [$block->actorId],
		];
	}
}
