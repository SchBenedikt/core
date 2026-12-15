<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Service;

use AlohaSocial\Core\Domain\Federation\RemotePost;
use AlohaSocial\Core\Domain\Federation\RemotePostRepository;
use AlohaSocial\Core\Domain\LinkCard\LinkCard;
use AlohaSocial\Core\Domain\Media\Attachment;
use AlohaSocial\Core\Domain\Media\AttachmentPresenter;
use AlohaSocial\Core\Domain\Media\AttachmentRepository;
use AlohaSocial\Core\Domain\Media\MediaKind;
use AlohaSocial\Core\Domain\Media\RemoteMediaSource;
use AlohaSocial\Core\Domain\Media\MediaMetadataStripper;
use AlohaSocial\Core\Domain\Media\MediaProcessingState;
use AlohaSocial\Core\Domain\Media\MediaRendition;
use AlohaSocial\Core\Domain\Media\MediaRenditionRepository;
use AlohaSocial\Core\Domain\Media\NativeMediaProbe;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\PostRepository;
use AlohaSocial\Core\Domain\Timeline\TimelineEntry;
use AlohaSocial\Core\Jobs\JobQueue;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Platform\Clock\Clock;
use AlohaSocial\Core\Platform\Config\Config;
use AlohaSocial\Core\Platform\Image\ImageProcessingException;
use AlohaSocial\Core\Platform\Image\ImageProcessor;
use AlohaSocial\Core\Platform\Image\ProcessedImage;
use AlohaSocial\Core\Platform\Media\MediaProcessingException;
use AlohaSocial\Core\Platform\Media\MediaProbe;
use AlohaSocial\Core\Platform\Media\MediaProcessor;
use AlohaSocial\Core\Platform\Media\MediaTranscoder;
use AlohaSocial\Core\Platform\Media\ProcessedMedia;
use AlohaSocial\Core\Platform\Media\ProcessedRendition;
use AlohaSocial\Core\Platform\Storage\BlobStore;
use AlohaSocial\Core\Service\LinkCard\LinkCardService;
use AlohaSocial\Core\Support\IdGenerator;
use AlohaSocial\Core\Support\Time;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function array_map;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function max;
use function min;
use function preg_replace;
use function str_ends_with;
use function str_replace;
use function strlen;
use function substr;
use function substr_count;
use function trim;

/**
 * Uploads and presents images.
 *
 * The bytes are validated and decoded before either blob is written. The
 * original is stored untouched; the thumbnail is a separate object. A failure
 * at any later step removes both blobs (with durable retries for transient
 * storage errors) and leaves no metadata row, so a client never gets a
 * half-created attachment.
 */
final class MediaService implements AttachmentPresenter
{
	public const CONFIG_APP = 'social';

	public const CONFIG_MAX_BYTES = 'media.max_bytes';

	public const CONFIG_MAX_VIDEO_BYTES = 'media.max_video_bytes';

	public const CONFIG_MAX_AUDIO_BYTES = 'media.max_audio_bytes';

	public const CONFIG_THUMBNAIL_MAX_DIMENSION = 'media.thumbnail_max_dimension';

	/**
	 * Operator-tightenable decode ceilings. The Attachment constants stay
	 * the absolute maximum; these keys only ever lower them (a 40 MP
	 * decode is ~160 MB of bitmap, which small hosts cannot afford per
	 * concurrent upload). Zero or absent means the domain default.
	 */
	public const CONFIG_MAX_DIMENSION = 'media.max_dimension';

	public const CONFIG_MAX_PIXELS = 'media.max_pixels';

	public const DEFAULT_THUMBNAIL_MAX_DIMENSION = 640;

	/**
	 * Per-owner ceiling on stored video bytes; `0` means unlimited, which is
	 * the default so upgrading never starts refusing established uploads.
	 */
	public const CONFIG_OWNER_VIDEO_QUOTA_BYTES = 'media.owner_video_quota_bytes';

	public function __construct(
		private readonly AttachmentRepository $attachments,
		private readonly PostRepository $posts,
		private readonly BlobStore $blobs,
		private readonly ImageProcessor $images,
		private readonly Config $config,
		private readonly Clock $clock,
		private readonly IdGenerator $ids,
		private readonly ?RemotePostRepository $remotePosts = null,
		private readonly ?MediaProbe $probe = null,
		private readonly ?MediaTranscoder $transcoder = null,
		private readonly ?MediaMetadataStripper $stripper = null,
		private readonly ?MediaBlobDeletion $blobDeletion = null,
		private readonly ?LinkCardService $linkCards = null,
		private readonly ?MediaProcessor $processor = null,
		private readonly ?MediaRenditionRepository $renditions = null,
		private readonly ?JobQueue $queue = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?UserPreferenceService $userPreferences = null,
		private readonly ?AiContentService $aiContent = null,
	) {
	}

	/**
	 * @throws ValidationException when the upload is empty, too large, has an unsupported type or is not decodable
	 * @throws \AlohaSocial\Core\Platform\Storage\StorageException when a blob cannot be written or cleaned up
	 * @throws \AlohaSocial\Core\Platform\Db\DatabaseException when the metadata row cannot be stored
	 */
	public function upload(
		string $ownerId,
		string $bytes,
		?string $altText = null,
		?string $declaredMimeType = null,
		?string $sourceUrl = null,
	): Attachment
	{
		$ownerId = trim($ownerId);
		if ($ownerId === '') {
			throw new ValidationException(['file' => 'An upload needs an owner.']);
		}

		$altText = $altText === null ? null : trim($altText);
		if ($altText === '') {
			$altText = null;
		}

		$sourceUrl = $sourceUrl === null ? null : trim($sourceUrl);
		if ($sourceUrl === '') {
			$sourceUrl = null;
		}

		if ($sourceUrl !== null && mb_strlen($sourceUrl) > Attachment::MAX_SOURCE_URL_LENGTH) {
			throw new ValidationException(['file' => 'The attachment source URL is too long.']);
		}

		$declaredMimeType = $this->normalizeDeclaredMimeType($declaredMimeType);

		if ($sourceUrl !== null) {
			$existing = $this->attachments->findBySourceUrl($sourceUrl);
			if ($existing !== null) {
				return $existing;
			}
		}

		if ($altText !== null && mb_strlen($altText) > Attachment::MAX_ALT_TEXT_LENGTH) {
			throw new ValidationException([
				'alt_text' => 'Alt text may be at most ' . Attachment::MAX_ALT_TEXT_LENGTH . ' characters long.',
			]);
		}

		if ($bytes === '') {
			throw new ValidationException(['file' => 'The uploaded file is empty.']);
		}

		$prepared = $this->prepare($bytes, $declaredMimeType, $ownerId);
		$bytes = $prepared['bytes'];
		$mimeType = $prepared['mimeType'];
		$kind = $prepared['kind'];
		$width = $prepared['width'];
		$height = $prepared['height'];
		$duration = $prepared['durationSeconds'];
		$animated = $prepared['animated'];
		$thumbnail = $prepared['thumbnail'];

		if ($kind === MediaKind::Video) {
			$this->assertVideoQuota($ownerId, strlen($bytes));
		}

		// Derived media is queued, never in the request: the original is
		// already playable, so the upload answers `pending` and a worker
		// fills in poster, renditions and captions. Without a processor the
		// video is `ready` immediately — no ffmpeg is not an error.
		$processing = $kind === MediaKind::Video && $this->processor !== null
			? MediaProcessingState::Pending
			: MediaProcessingState::Ready;

		$id = $this->ids->generate();
		$extension = Attachment::EXTENSIONS[$mimeType];
		$storageKey = 'media/' . $id . '/original.' . $extension;
		$thumbnailKey = $thumbnail === null ? '' : 'media/' . $id . '/thumbnail.' . $extension;

		$attachment = new Attachment(
			id: $id,
			ownerId: $ownerId,
			storageKey: $storageKey,
			thumbnailKey: $thumbnailKey,
			mimeType: $mimeType,
			width: $width,
			height: $height,
			byteSize: strlen($bytes),
			altText: $altText,
			createdAt: Time::toSecondPrecision($this->clock->now()),
			sourceUrl: $sourceUrl,
			kind: $kind,
			durationSeconds: $duration,
			animated: $animated,
			processingState: $processing,
		);

		try {
			$this->blobs->put($storageKey, $bytes);
			if ($thumbnail !== null) {
				$this->blobs->put($thumbnailKey, $thumbnail->bytes);
			}
		} catch (\Throwable $exception) {
			$this->cleanup($storageKey);
			$this->cleanup($thumbnailKey);

			throw $exception;
		}

		try {
			$this->attachments->insert($attachment);
		} catch (\Throwable $exception) {
			$this->cleanup($storageKey);
			$this->cleanup($thumbnailKey);

			if ($sourceUrl !== null) {
				$existing = $this->attachments->findBySourceUrl($sourceUrl);
				if ($existing !== null) {
					return $existing;
				}
			}

			throw $exception;
		}

		if ($processing === MediaProcessingState::Pending) {
			$this->enqueueProcessing($attachment->id);
		}

		return $attachment;
	}

	public function find(string $id): ?Attachment
	{
		return $this->attachments->find($id);
	}

	/**
	 * Probes and validates bytes into the storable form, without touching
	 * metadata or blobs. Shared by {@see upload()} and
	 * {@see replaceRemoteSource()}: both store the same prepared shape, so a
	 * re-fetched remote object goes through the identical probe, declared
	 * type, size, image-strip, thumbnail and video-transcode gates.
	 *
	 * @return array{
	 *   bytes: string,
	 *   mimeType: string,
	 *   kind: MediaKind,
	 *   width: int,
	 *   height: int,
	 *   durationSeconds: int,
	 *   animated: bool,
	 *   thumbnail: ?ProcessedImage,
	 * }
	 *
	 * @throws ValidationException when the bytes fail any gate
	 */
	private function prepare(string $bytes, ?string $declaredMimeType, string $ownerId): array
	{
		$detected = ($this->probe ?? new NativeMediaProbe())->probe($bytes);
		if ($detected === null) {
			throw new ValidationException([
				'file' => 'The uploaded file is not a supported image, video or audio file.',
			]);
		}

		$mimeType = $detected->mimeType;
		$kind = $detected->kind;
		if (!in_array($mimeType, $kind->mimeTypes(), true)) {
			throw new ValidationException(['file' => 'The uploaded file has an unsupported type.']);
		}

		if ($declaredMimeType !== null && $declaredMimeType !== $mimeType) {
			throw new ValidationException(['file' => 'The declared media type does not match the uploaded file.']);
		}

		if (strlen($bytes) > $this->maxBytes($kind)) {
			throw new ValidationException(['file' => 'The uploaded file is too large.']);
		}

		$width = $detected->width;
		$height = $detected->height;
		$duration = $detected->durationSeconds;
		$maxDimension = self::configuredMaxDimension($this->config);
		$maxPixels = self::configuredMaxPixels($this->config);
		if ($kind === MediaKind::Image
			&& ($width < 1 || $height < 1
				|| $width > $maxDimension
				|| $height > $maxDimension
				|| $width * $height > $maxPixels)
		) {
			throw new ValidationException(['file' => 'The image dimensions are not supported.']);
		}

		$thumbnail = null;
		if ($kind === MediaKind::Image) {
			$bytes = ($this->stripper ?? new MediaMetadataStripper())->strip($bytes, $mimeType);

			try {
				$thumbnail = $this->images->thumbnail(
					$bytes,
					$this->thumbnailMaxDimension(),
					$this->thumbnailMaxDimension(),
				);
			} catch (ImageProcessingException) {
				throw new ValidationException(['file' => 'The uploaded file is not a decodable image.']);
			}

			if (!in_array($thumbnail->mimeType, Attachment::IMAGE_MIME_TYPES, true)) {
				throw new ValidationException(['file' => 'The generated thumbnail has an unsupported type.']);
			}
		} elseif ($kind === MediaKind::Video && $this->transcoder !== null) {
			try {
				$transcoded = $this->transcoder->transcode($bytes, $mimeType);
			} catch (\Throwable) {
				throw new ValidationException(['file' => 'The video could not be transcoded.']);
			}

			if ($transcoded === null) {
				throw new ValidationException(['file' => 'The video could not be transcoded.']);
			}

			$verified = ($this->probe ?? new NativeMediaProbe())->probe($transcoded->bytes);
			if ($verified === null || $verified->kind !== MediaKind::Video) {
				throw new ValidationException(['file' => 'The transcoded video is not playable.']);
			}

			$bytes = $transcoded->bytes;
			$mimeType = $verified->mimeType;
			$width = $verified->width;
			$height = $verified->height;
			$duration = $verified->durationSeconds;
		}

		return [
			'bytes' => $bytes,
			'mimeType' => $mimeType,
			'kind' => $kind,
			'width' => $width,
			'height' => $height,
			'durationSeconds' => $duration,
			'animated' => $detected->animated,
			'thumbnail' => $thumbnail,
		];
	}

	/**
	 * Whether a post still links this attachment.
	 *
	 * This is deliberately the same repository rule used by post creation.
	 * Soft-deleted posts count, because their link rows survive the tombstone.
	 */
	public function isAttachedToPost(Attachment $attachment): bool
	{
		return $this->posts->isAttachmentLinked($attachment->id)
			|| ($this->remotePosts?->isAttachmentLinked($attachment->id) ?? false);
	}

	/**
	 * Changes only the description of an existing attachment.
	 *
	 * Callers that expose this operation must first check ownership and that
	 * the attachment is not linked to a post. The bytes and storage keys are
	 * never touched here.
	 *
	 * @throws ValidationException when the description is too long
	 */
	public function updateAltText(Attachment $attachment, ?string $altText): Attachment
	{
		$altText = $altText === null ? null : trim($altText);
		if ($altText === '') {
			$altText = null;
		}

		if ($altText !== null && mb_strlen($altText) > Attachment::MAX_ALT_TEXT_LENGTH) {
			throw new ValidationException([
				'alt_text' => 'Alt text may be at most ' . Attachment::MAX_ALT_TEXT_LENGTH . ' characters long.',
			]);
		}

		$updated = $attachment->withAltText($altText);
		$this->attachments->updateAltText($updated->id, $altText);

		return $updated;
	}

	/**
	 * Changes the focal point of an attachment. Both coordinates are given; a
	 * null pair clears it. Ownership and attachment state are the caller's
	 * responsibility, like {@see updateAltText()}.
	 */
	public function updateFocus(Attachment $attachment, ?float $focusX, ?float $focusY): Attachment
	{
		$updated = $attachment->withFocus($focusX, $focusY);
		$this->attachments->updateFocus($updated->id, $focusX, $focusY);

		return $updated;
	}

	/**
	 * The polling shape a client reads while a video is processed.
	 *
	 * @return array<string, mixed>
	 */
	public function processingStatus(Attachment $attachment): array
	{
		$renditions = $this->renditions?->forAttachment($attachment->id) ?? [];

		return [
			'id' => $attachment->id,
			'state' => $attachment->processingState->value,
			'error' => $attachment->processingError,
			'attempts' => $attachment->processingAttempts,
			'renditions' => count($renditions),
			'playlist_url' => $renditions === [] ? null : $this->mediaUrl($attachment, 'playlist'),
			'captions_url' => $attachment->captionsKey === null
				? null
				: $this->mediaUrl($attachment, 'captions'),
		];
	}

	/**
	 * The HLS master playlist over the stored rungs, derived on read so it
	 * can never name a rendition that is not there. Null when the attachment
	 * has no renditions — a video without a processor simply has none.
	 */
	public function masterPlaylist(Attachment $attachment): ?string
	{
		if ($attachment->processingState !== MediaProcessingState::Ready || $this->renditions === null) {
			return null;
		}

		$rungs = $this->renditions->forAttachment($attachment->id);
		if ($rungs === []) {
			return null;
		}

		$lines = ['#EXTM3U', '#EXT-X-VERSION:7'];

		if ($attachment->captionsKey !== null) {
			$language = $this->captionLanguage($attachment);
			$lines[] = '#EXT-X-MEDIA:TYPE=SUBTITLES,GROUP-ID="subs",NAME="' . $language . '",'
				. 'DEFAULT=YES,AUTOSELECT=YES,LANGUAGE="' . $language . '",URI="'
				. $this->mediaUrl($attachment, 'captions') . '"';
		}

		foreach ($rungs as $rung) {
			$lines[] = '#EXT-X-STREAM-INF:BANDWIDTH=' . $rung->bandwidth
				. ',RESOLUTION=' . $rung->width . 'x' . $rung->height
				. ($attachment->captionsKey !== null ? ',SUBTITLES="subs"' : '');
			$lines[] = $this->mediaUrl($attachment, 'renditions/' . $rung->ordinal);
		}

		return implode("\n", $lines) . "\n";
	}

	/**
	 * The media playlist of one rung, with the stored `{media}` placeholder
	 * already resolved to the authorized media URL.
	 */
	public function renditionPlaylist(Attachment $attachment, int $ordinal): ?string
	{
		$rendition = $this->rendition($attachment, $ordinal);
		if ($rendition === null) {
			return null;
		}

		return str_replace(
			ProcessedRendition::MEDIA_URI_PLACEHOLDER,
			$this->mediaUrl($attachment, 'renditions/' . $ordinal . '/media'),
			$rendition->playlist,
		);
	}

	public function rendition(Attachment $attachment, int $ordinal): ?MediaRendition
	{
		return $this->renditions?->find($attachment->id, $ordinal);
	}

	/**
	 * A slice of one rung's media bytes for a byte-range request. The whole
	 * blob is read because the BlobStore port has no range operation; hosts
	 * with large renditions can back the store with a ranged reader later
	 * without changing this contract.
	 */
	public function readRendition(MediaRendition $rendition, int $offset, int $length): string
	{
		$bytes = $this->blobs->read($rendition->storageKey);

		return substr($bytes, $offset, max(0, $length));
	}

	/**
	 * The stored WebVTT caption track, when the processor wrote one.
	 */
	public function readCaptions(Attachment $attachment): ?string
	{
		if ($attachment->captionsKey === null) {
			return null;
		}

		return $this->blobs->read($attachment->captionsKey);
	}

	/**
	 * Marks the attachment as being worked on. Only the job handler calls
	 * this; the transition is validated so a replayed job cannot resurrect
	 * a cancelled or finished upload.
	 */
	public function beginProcessing(Attachment $attachment, int $attempts): Attachment
	{
		$this->assertTransition($attachment, MediaProcessingState::Processing);

		$updated = $attachment->withProcessing(MediaProcessingState::Processing, null, $attempts);
		$this->attachments->updateProcessing($updated->id, $updated->processingState, null, $attempts);

		return $updated;
	}

	/**
	 * Stores everything the processor produced and marks the attachment
	 * ready. Safe to run twice: derived objects from an earlier attempt are
	 * removed before the new set is written, so a retried job converges on
	 * exactly one ladder.
	 *
	 * @throws MediaProcessingException when a rendition is malformed
	 * @throws \AlohaSocial\Core\Platform\Storage\StorageException when a blob cannot be written
	 * @throws \AlohaSocial\Core\Platform\Db\DatabaseException when a row cannot be stored
	 */
	public function completeProcessing(
		Attachment $attachment,
		ProcessedMedia $processed,
		int $attempts,
	): void {
		$this->assertTransition($attachment, MediaProcessingState::Ready);

		$this->replaceDerivedMedia($attachment, $processed);
		$this->attachments->updateProcessing(
			$attachment->id,
			MediaProcessingState::Ready,
			null,
			$attempts,
		);
	}

	/**
	 * Records a terminal processing failure. The reason is a bounded stable
	 * string: it is shown to the owner on the status route, so it must never
	 * carry decoder output, paths or payload fragments.
	 */
	public function failProcessing(Attachment $attachment, string $reason, int $attempts): void
	{
		$this->assertTransition($attachment, MediaProcessingState::Failed);

		$reason = trim($reason);
		if ($reason === '') {
			$reason = 'media_processing_failed';
		}
		if (mb_strlen($reason) > 255) {
			$reason = mb_substr($reason, 0, 255);
		}

		$this->attachments->updateProcessing(
			$attachment->id,
			MediaProcessingState::Failed,
			$reason,
			$attempts,
		);
	}

	/**
	 * Cancels queued or running processing. The stored original is untouched;
	 * a job that already reserved the work re-checks the state and exits.
	 */
	public function cancelProcessing(Attachment $attachment): Attachment
	{
		$this->assertTransition($attachment, MediaProcessingState::Cancelled);

		$updated = $attachment->withProcessing(
			MediaProcessingState::Cancelled,
			null,
			$attachment->processingAttempts,
		);
		$this->attachments->updateProcessing(
			$updated->id,
			$updated->processingState,
			null,
			$updated->processingAttempts,
		);

		return $updated;
	}

	/**
	 * Sends a failed or cancelled attachment back to `pending` and queues a
	 * fresh processing job. The attempt counter restarts: a manual retry is
	 * a new run, not another failure of the old one.
	 */
	public function retryProcessing(Attachment $attachment): void
	{
		$this->assertTransition($attachment, MediaProcessingState::Pending);

		$this->attachments->updateProcessing(
			$attachment->id,
			MediaProcessingState::Pending,
			null,
			0,
		);
		$this->enqueueProcessing($attachment->id);
	}

	public function findBySourceUrl(string $sourceUrl): ?Attachment
	{
		return $this->attachments->findBySourceUrl($sourceUrl);
	}

	/**
	 * Stores the HTTP validators a later conditional fetch can reuse for this
	 * remote source URL. Called by the federation importer after a successful
	 * fetch; never exposed to uploads that have no remote origin.
	 */
	public function recordRemoteSource(
		string $sourceUrl,
		?string $etag,
		?string $lastModified,
		string $fingerprint,
	): void {
		$this->attachments->recordRemoteSource($sourceUrl, $etag, $lastModified, $fingerprint);
	}

	public function remoteSourceFor(string $sourceUrl): ?RemoteMediaSource
	{
		return $this->attachments->remoteSourceFor($sourceUrl);
	}

	/**
	 * Replaces the stored bytes of an existing remote attachment in place.
	 *
	 * Used when a revision reports the same media URL but the object behind
	 * it changed: the attachment id (and therefore every post link and its
	 * per-post alt text) survives, while the original, thumbnail, renditions
	 * and captions are regenerated from the new bytes. The new storage key
	 * may differ when the probed MIME type changed, so the old blobs are
	 * removed only after the replacement is fully stored.
	 *
	 * @throws ValidationException when the new bytes fail any upload gate
	 */
	public function replaceRemoteSource(
		Attachment $attachment,
		string $bytes,
		?string $declaredMimeType,
		string $ownerId,
	): Attachment {
		if ($attachment->sourceUrl === null) {
			throw new ValidationException(['file' => 'Only remote media can be refreshed.']);
		}

		if ($bytes === '') {
			throw new ValidationException(['file' => 'The uploaded file is empty.']);
		}

		$prepared = $this->prepare($bytes, $declaredMimeType, $ownerId);
		$bytes = $prepared['bytes'];
		$mimeType = $prepared['mimeType'];
		$kind = $prepared['kind'];
		$width = $prepared['width'];
		$height = $prepared['height'];
		$duration = $prepared['durationSeconds'];
		$animated = $prepared['animated'];
		$thumbnail = $prepared['thumbnail'];

		if ($kind === MediaKind::Video) {
			$this->assertVideoQuota($ownerId, strlen($bytes));
		}

		$processing = $kind === MediaKind::Video && $this->processor !== null
			? MediaProcessingState::Pending
			: MediaProcessingState::Ready;

		$extension = Attachment::EXTENSIONS[$mimeType];
		$storageKey = 'media/' . $attachment->id . '/original.' . $extension;
		$thumbnailKey = $thumbnail === null ? '' : 'media/' . $attachment->id . '/thumbnail.' . $extension;

		$updated = $attachment->withSource(
			storageKey: $storageKey,
			thumbnailKey: $thumbnailKey,
			mimeType: $mimeType,
			width: $width,
			height: $height,
			byteSize: strlen($bytes),
			kind: $kind,
			durationSeconds: $duration,
			animated: $animated,
			processingState: $processing,
		);

		// Derived media belongs to the old bytes: drop it before the row
		// changes so a failed write can never serve stale renditions.
		$this->deleteRenditions($attachment);
		$this->cleanup($attachment->captionsKey ?? '');

		$writtenKeys = [];
		try {
			$this->blobs->put($storageKey, $bytes);
			$writtenKeys[] = $storageKey;
			if ($thumbnail !== null) {
				$this->blobs->put($thumbnailKey, $thumbnail->bytes);
				$writtenKeys[] = $thumbnailKey;
			}
		} catch (\Throwable $exception) {
			foreach ($writtenKeys as $key) {
				$this->cleanup($key);
			}
			throw $exception;
		}

		try {
			$this->attachments->update($updated);
		} catch (\Throwable $exception) {
			foreach ($writtenKeys as $key) {
				$this->cleanup($key);
			}
			throw $exception;
		}

		// The replacement is stored: the old originals and previews go away.
		if ($attachment->storageKey !== $storageKey) {
			$this->cleanup($attachment->storageKey);
		}
		if ($attachment->thumbnailKey !== '' && $attachment->thumbnailKey !== $thumbnailKey) {
			$this->cleanup($attachment->thumbnailKey);
		}

		if ($processing === MediaProcessingState::Pending) {
			$this->enqueueProcessing($attachment->id);
		}

		return $updated;
	}

	/**
	 * Removes an unattached metadata row and its blobs. The conditional delete
	 * checks local and remote post links atomically so a failed import cleanup
	 * cannot remove bytes that another durable post has started using.
	 */
	public function discard(Attachment $attachment): void
	{
		if (!$this->attachments->deleteIfUnattached($attachment->id)) {
			return;
		}

		$this->deleteRenditions($attachment);
		$this->cleanup($attachment->captionsKey ?? '');
		$this->cleanup($attachment->storageKey);
		$this->cleanup($attachment->thumbnailKey);
	}

	/**
	 * @throws \AlohaSocial\Core\Platform\Storage\StorageException when the blob is missing or unreadable
	 */
	public function read(Attachment $attachment, bool $thumbnail = false): string
	{
		// Video and audio have no generated preview; a caller that asks for
		// one gets the original rather than an empty path, and the presenter
		// never advertises a thumbnail URL that does not exist.
		$key = $thumbnail && $attachment->thumbnailKey !== ''
			? $attachment->thumbnailKey
			: $attachment->storageKey;

		return $this->blobs->read($key);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function present(Attachment $attachment): array
	{
		$data = $attachment->toArray();
		$data['url'] = $this->url($attachment);
		$data['thumbnail_url'] = $attachment->thumbnailKey === '' ? null : $this->url($attachment, true);

		return $data;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function presentPost(Post $post, ?string $viewerId = null): array
	{
		$data = $post->toArray();
		$attachments = array_values($this->forIds($post->attachmentIds));
		if ($attachments !== []) {
			$data['attachments'] = array_map(fn (Attachment $attachment): array => $this->present($attachment), $attachments);
		}

		$data = $this->applyViewerPolicy($data, $post->contentWarning, $viewerId);
		$data['ai_generated'] = $this->aiContent?->isAiGenerated($post->content) ?? false;

		$card = $this->linkCards?->cardForPost($post);
		if ($card !== null) {
			$data['link_card'] = $this->presentLinkCard($card);
		}

		return $data;
	}

	/**
	 * Attachments by id, presented in the requested order.
	 *
	 * Used where the ids come from somewhere other than the live post — a
	 * revision snapshot, for example — so the caller keeps its own ordering
	 * and an id that no longer resolves is simply absent.
	 *
	 * @param list<string> $ids
	 *
	 * @return array<string, array<string, mixed>> keyed by attachment id
	 */
	public function presentAttachments(array $ids): array
	{
		$presented = [];
		foreach ($this->forIds($ids) as $id => $attachment) {
			$presented[$id] = $this->present($attachment);
		}

		return $presented;
	}

	/**
	 * The note attachments of a post, in link order.
	 *
	 * A public or unlisted post may reference its media from a federated
	 * document: the binary route serves it to anybody so a peer can fetch it,
	 * and the id is unguessable. A followers-only or direct post sends no
	 * attachment links, because a peer fetching its note has no identity on
	 * the media route: {@see MediaAccess} would answer 404 to that anonymous
	 * request, and advertising a dead URL (or opening the route to everyone)
	 * are both worse than omitting it. Authenticated remote fetch is a separate
	 * feature; it must not be simulated by publishing the blob URL.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function presentActivityAttachments(Post $post): array
	{
		if (!$post->visibility->isPubliclyVisible()) {
			return [];
		}

		$attachments = $this->forIds($post->attachmentIds);

		$presented = [];
		foreach ($attachments as $attachment) {
			$entry = [
				'type' => match ($attachment->kind) {
					MediaKind::Image => 'Image',
					MediaKind::Video => 'Video',
					MediaKind::Audio => 'Audio',
				},
				'url' => $this->url($attachment),
				'mediaType' => $attachment->mimeType,
			];

			if ($attachment->width > 0 && $attachment->height > 0) {
				$entry['width'] = $attachment->width;
				$entry['height'] = $attachment->height;
			}

			if ($attachment->durationSeconds > 0) {
				$entry['duration'] = $this->duration($attachment->durationSeconds);
			}

			// An absent alternative text is not the same as an empty one; only
			// send the property when the author supplied a description.
			if ($attachment->altText !== null) {
				$entry['name'] = $attachment->altText;
			}

			$presented[] = $entry;
		}

		return $presented;
	}

	/**
	 * The `Video` projection of a post, when it is exactly one video.
	 *
	 * Strict video peers refuse an object without a playable duration and a
	 * poster image, so either missing keeps the post a `Note`. The poster is
	 * the attachment's thumbnail variant; its declared size is the geometry
	 * the thumbnail pipeline produces, and its type comes from the stored
	 * key's extension.
	 *
	 * @return array{
	 *   media_type: string,
	 *   url: string,
	 *   width: int,
	 *   height: int,
	 *   size: int,
	 *   duration_seconds: int,
	 *   icon: array<string, mixed>,
	 *   alt: ?string,
	 * }|null
	 */
	public function presentActivityVideo(Post $post): ?array
	{
		if (!$post->visibility->isPubliclyVisible()) {
			return null;
		}

		if (count($post->attachmentIds) !== 1) {
			return null;
		}

		$attachments = $this->forIds($post->attachmentIds);
		if (count($attachments) !== 1) {
			return null;
		}

		$attachment = array_values($attachments)[0];
		if ($attachment->kind !== MediaKind::Video
			|| $attachment->durationSeconds < 1
			|| $attachment->thumbnailKey === ''
		) {
			return null;
		}

		$iconType = self::thumbnailMimeType($attachment->thumbnailKey);
		if ($iconType === null) {
			return null;
		}

		[$iconWidth, $iconHeight] = $this->thumbnailDimensions($attachment);

		return [
			'media_type' => $attachment->mimeType,
			'url' => $this->url($attachment),
			'width' => $attachment->width,
			'height' => $attachment->height,
			'size' => $attachment->byteSize,
			'duration_seconds' => $attachment->durationSeconds,
			'icon' => [
				'type' => 'Image',
				'mediaType' => $iconType,
				'url' => $this->url($attachment, true),
				'width' => $iconWidth,
				'height' => $iconHeight,
			],
			'alt' => $attachment->altText,
		];
	}

	/**
	 * The MIME type a thumbnail key's extension stands for, or null when the
	 * key does not name a still image.
	 */
	private static function thumbnailMimeType(string $thumbnailKey): ?string
	{
		return match (true) {
			str_ends_with($thumbnailKey, '.jpg'), str_ends_with($thumbnailKey, '.jpeg') => 'image/jpeg',
			str_ends_with($thumbnailKey, '.png') => 'image/png',
			str_ends_with($thumbnailKey, '.webp') => 'image/webp',
			str_ends_with($thumbnailKey, '.gif') => 'image/gif',
			default => null,
		};
	}

	/**
	 * The dimensions the thumbnail pipeline produces for this attachment:
	 * aspect preserved, bounded by the configured maximum side, never
	 * upscaled. An unprobed video reports 0, which peers accept as unknown.
	 *
	 * @return array{0: int, 1: int}
	 */
	private function thumbnailDimensions(Attachment $attachment): array
	{
		$width = $attachment->width;
		$height = $attachment->height;
		if ($width < 1 || $height < 1) {
			return [0, 0];
		}

		$max = $this->thumbnailMaxDimension();
		$scale = min(1.0, $max / $width, $max / $height);

		return [
			max(1, (int) round($width * $scale)),
			max(1, (int) round($height * $scale)),
		];
	}

	/**
	 * Alternative texts of several posts, keyed by post id.
	 *
	 * A keyword filter has to see the description as well as the body; doing
	 * it here reuses the one batched attachment query the presenter already
	 * needs instead of loading each attachment separately.
	 *
	 * @param list<Post> $posts
	 *
	 * @return array<string, list<string>>
	 */
	public function altTextsForPosts(array $posts): array
	{
		$ids = [];
		foreach ($posts as $post) {
			foreach ($post->attachmentIds as $attachmentId) {
				$ids[$attachmentId] = true;
			}
		}

		$attachments = $this->forIds(array_keys($ids));
		$result = [];
		foreach ($posts as $post) {
			$texts = [];
			foreach ($post->attachmentIds as $attachmentId) {
				$altText = $attachments[$attachmentId]->altText ?? null;
				if ($altText !== null && $altText !== '') {
					$texts[] = $altText;
				}
			}

			$result[$post->id] = $texts;
		}

		return $result;
	}

	/**
	 * @param list<Post> $posts
	 *
	 * @return list<array<string, mixed>>
	 */
	public function presentPosts(array $posts, ?string $viewerId = null): array
	{
		// Cards hydrate in one batch for the whole page; their images join the
		// same attachment lookup so a list response stays a constant number of
		// queries.
		$cards = $this->linkCards?->cardsForPosts(array_map(
			static fn (Post $post): string => $post->id,
			array_values($posts),
		)) ?? [];

		$imageIds = [];
		foreach ($cards as $card) {
			if ($card->imageAttachmentId !== null) {
				$imageIds[] = $card->imageAttachmentId;
			}
		}
		$cardImages = $this->forIds(array_values(array_unique($imageIds)));

		// Attachments hydrate for the whole page in one lookup (the
		// per-post forIds() call this replaces cost one query per post).
		$allAttachmentIds = [];
		foreach ($posts as $post) {
			foreach ($post->attachmentIds as $attachmentId) {
				$allAttachmentIds[$attachmentId] = true;
			}
		}
		$attachmentsById = $this->forIds(array_keys($allAttachmentIds));

		$result = [];
		foreach ($posts as $post) {
			$data = $post->toArray();
			$attachments = [];
			$seenAttachmentIds = [];
			foreach ($post->attachmentIds as $attachmentId) {
				if (!isset($seenAttachmentIds[$attachmentId]) && isset($attachmentsById[$attachmentId])) {
					$seenAttachmentIds[$attachmentId] = true;
					$attachments[] = $attachmentsById[$attachmentId];
				}
			}
			if ($attachments !== []) {
				$data['attachments'] = array_map(fn (Attachment $attachment): array => $this->present($attachment), $attachments);
			}

			$card = $cards[$post->id] ?? null;
			if ($card !== null) {
				$data['link_card'] = $this->presentLinkCard($card, $cardImages);
			}

			$data = $this->applyViewerPolicy($data, $post->contentWarning, $viewerId);
			$data['ai_generated'] = $this->aiContent?->isAiGenerated($post->content) ?? false;

			$result[] = $data;
		}

		return $result;
	}

	/**
	 * @param list<TimelineEntry> $entries
	 *
	 * @return list<array<string, mixed>>
	 */
	public function presentTimelineEntries(array $entries, ?string $viewerId = null): array
	{
		$postIds = [];
		$remoteIds = [];
		foreach ($entries as $entry) {
			// A local entry has a visibility; a remote entry deliberately has
			// none and resolves its attachments through the federation link.
			if ($entry->visibility !== null) {
				$postIds[] = $entry->id;
			} else {
				$remoteIds[] = $entry->id;
			}
		}

		$idsByPost = $this->posts->attachmentIdsFor(array_values(array_unique($postIds)));

		// Local poll hydration rides the same batch: timeline entries are a
		// slim projection without the poll, and clients of the home feed
		// render (and vote on) polls from this payload alone.
		$pollsByPost = $postIds === []
			? []
			: $this->posts->findMany(array_values(array_unique($postIds)));
		$idsByRemotePost = $this->remotePosts === null
			? []
			: $this->remotePosts->attachmentIdsFor(array_values(array_unique($remoteIds)));

		// Per-post alt text lives on the remote link row: a shared attachment
		// can carry a different description for every post that references it,
		// and a post without one must not inherit another post's wording.
		$altTextsByRemotePost = $this->remotePosts === null
			? []
			: $this->remotePosts->attachmentAltTextsFor(array_values(array_unique($remoteIds)));

		// Cards hydrate in the same batch as attachments: one query for the
		// page's local cards, one for the remote posts' verified metadata.
		// Remote cards never trigger a fetch — they reuse what the peer
		// signed and the factory already validated.
		$linkCards = $this->linkCards?->cardsForPosts(array_values(array_unique($postIds))) ?? [];
		$remoteById = $this->remotePosts === null || $remoteIds === []
			? []
			: $this->remotePosts->findByActivityIds(array_values(array_unique($remoteIds)));

		$allIds = [];
		foreach (array_merge($idsByPost, $idsByRemotePost) as $ids) {
			foreach ($ids as $id) {
				$allIds[$id] = true;
			}
		}
		foreach ($linkCards as $card) {
			if ($card->imageAttachmentId !== null) {
				$allIds[$card->imageAttachmentId] = true;
			}
		}

		$attachments = $this->forIds(array_keys($allIds));

		$result = [];
		foreach ($entries as $entry) {
			$data = $entry->toArray();
			$isRemote = $entry->visibility === null;
			$ids = $isRemote
				? ($idsByRemotePost[$entry->id] ?? [])
				: ($idsByPost[$entry->id] ?? []);
			$linkAlts = $isRemote ? ($altTextsByRemotePost[$entry->id] ?? null) : null;
			$presented = [];
			foreach ($ids as $id) {
				if (isset($attachments[$id])) {
					$presentedEntry = $this->present($attachments[$id]);
					// A per-post description wins over the shared attachment's
					// own; a link without one falls back to it, which is the
					// wording whichever post supplied at import time.
					$linkAlt = $linkAlts[$id] ?? null;
					if ($linkAlt !== null && $linkAlt !== '') {
						$presentedEntry['alt_text'] = $linkAlt;
					}
					$presented[] = $presentedEntry;
				}
			}

			if ($presented !== []) {
				$data['attachments'] = $presented;
			}

			if ($entry->visibility !== null) {
				$poll = ($pollsByPost[$entry->id] ?? null)?->poll;
				if ($poll !== null) {
					$data['poll'] = $poll->toArray();
				}

				$card = $linkCards[$entry->id] ?? null;
				if ($card !== null) {
					$data['link_card'] = $this->presentLinkCard($card, $attachments);
				}
			} else {
				$remoteCard = $this->remoteLinkCard($remoteById[$entry->id] ?? null, $entry->isBoost());
				if ($remoteCard !== null) {
					$data['link_card'] = $remoteCard;
				}
			}

			$data = $this->applyViewerPolicy($data, $entry->contentWarning, $viewerId);
			$data['ai_generated'] = $this->aiContent?->isAiGenerated($entry->content) ?? false;

			$result[] = $data;
		}

		return $result;
	}

	/**
	 * Applies the viewing reader's media display policy to one presented
	 * post or timeline entry.
	 *
	 * The policy only governs media somebody marked sensitive — in this
	 * model that is a post carrying a content warning, the same mark the
	 * Mastodon `sensitive` flag writes. `show_all` leaves the payload
	 * untouched; `default` flags each attachment for client-side blur (the
	 * bytes stay reachable so one press can reveal them, matching the
	 * documented policy); `hide_all` withholds the URLs entirely so nothing
	 * can be drawn. An anonymous reader or a reader without stored
	 * preferences gets the instance default through the same service.
	 *
	 * @param array<string, mixed> $data
	 *
	 * @return array<string, mixed>
	 */
	private function applyViewerPolicy(array $data, ?string $contentWarning, ?string $viewerId): array
	{
		if ($contentWarning === null || $this->userPreferences === null) {
			return $data;
		}

		$attachments = $data['attachments'] ?? null;
		if (!is_array($attachments) || $attachments === []) {
			return $data;
		}

		// An anonymous reader never chose a policy, so the instance default
		// applies — the same fallback a signed-in reader without a stored
		// choice gets.
		$policy = $viewerId === null
			? $this->userPreferences->instanceMediaPolicy()
			: $this->userPreferences->mediaPolicy($this->userPreferences->preference($viewerId))['policy'];
		if ($policy === 'show_all') {
			return $data;
		}

		foreach ($attachments as $index => $attachment) {
			if (!is_array($attachment)) {
				continue;
			}

			if ($policy === 'hide_all') {
				$attachment['url'] = null;
				$attachment['thumbnail_url'] = null;
				$attachment['media_hidden'] = true;
			} else {
				$attachment['media_blurred'] = true;
			}

			$attachments[$index] = $attachment;
		}

		$data['attachments'] = $attachments;

		return $data;
	}

	/**
	 * The card shape of a stored link preview. The image is served through
	 * the media route — the attachment was imported by the guarded fetcher —
	 * so a client never contacts the origin server that published the page.
	 *
	 * @param array<string, Attachment> $attachments already-loaded attachments keyed by id
	 *
	 * @return array<string, mixed>
	 */
	public function presentLinkCard(LinkCard $card, ?array $attachments = null): array
	{
		if ($this->linkCards === null) {
			return [
				'url' => $card->url,
				'title' => $card->title,
				'description' => $card->description,
				'image_url' => null,
			];
		}

		$imageUrl = null;
		if ($card->imageAttachmentId !== null) {
			$attachment = $attachments !== null
				? ($attachments[$card->imageAttachmentId] ?? null)
				: $this->attachments->find($card->imageAttachmentId);
			if ($attachment !== null) {
				$imageUrl = $this->url($attachment);
			}
		}

		return $this->linkCards->present($card, $imageUrl);
	}

	/**
	 * The card of a remote post comes from its signed, already-validated
	 * metadata: no fetch is ever made for a remote link.
	 *
	 * @return array<string, mixed>|null
	 */
	private function remoteLinkCard(?RemotePost $post, bool $isBoost): ?array
	{
		if ($post === null || $isBoost || $post->deletedAt !== null) {
			return null;
		}

		if ($post->audience !== null && !$post->audience->isPubliclyVisible()) {
			return null;
		}

		$title = $post->metadata?->title;
		if ($title === null) {
			return null;
		}

		return [
			'url' => $post->objectId,
			'title' => $title,
			'description' => null,
			'image_url' => null,
		];
	}

	/**
	 * @return array<string, Attachment> keyed by id, in the requested order
	 * @param list<string> $ids
	 */
	private function forIds(array $ids): array
	{
		$found = $this->attachments->findMany($ids);
		$ordered = [];
		foreach ($ids as $id) {
			if (isset($found[$id])) {
				$ordered[$id] = $found[$id];
			}
		}

		return $ordered;
	}

	private function normalizeDeclaredMimeType(?string $declared): ?string
	{
		if ($declared === null) {
			return null;
		}

		$declared = strtolower(trim(explode(';', $declared, 2)[0]));
		if ($declared === '' || $declared === 'application/octet-stream') {
			return null;
		}

		$declared = match ($declared) {
			'image/jpg', 'image/pjpeg' => 'image/jpeg',
			'audio/mp3' => 'audio/mpeg',
			'audio/x-wav', 'audio/wave' => 'audio/wav',
			default => $declared,
		};

		if (!in_array($declared, Attachment::ALLOWED_MIME_TYPES, true)) {
			throw new ValidationException([
				'file' => 'Only JPEG, PNG, WebP and GIF images, MP4/WebM video and MP3/M4A/Ogg/WAV audio are supported.',
			]);
		}

		return $declared;
	}

	private function maxBytes(MediaKind $kind): int
	{
		$key = match ($kind) {
			MediaKind::Image => self::CONFIG_MAX_BYTES,
			MediaKind::Video => self::CONFIG_MAX_VIDEO_BYTES,
			MediaKind::Audio => self::CONFIG_MAX_AUDIO_BYTES,
		};

		$configured = $this->config->getInt(self::CONFIG_APP, $key, $kind->maxBytes());

		return max(1, min($kind->maxBytes(), $configured));
	}

	/**
	 * The configured per-side decode ceiling, clamped to the domain
	 * maximum. Shared with the image processor wiring so the upload
	 * validation and the GD decode guard enforce the same bound.
	 */
	public static function configuredMaxDimension(Config $config): int
	{
		$configured = $config->getInt(self::CONFIG_APP, self::CONFIG_MAX_DIMENSION, Attachment::MAX_DIMENSION);

		return max(1, min(Attachment::MAX_DIMENSION, $configured));
	}

	/**
	 * The configured total-pixel decode ceiling, clamped to the domain
	 * maximum; see {@see configuredMaxDimension()}.
	 */
	public static function configuredMaxPixels(Config $config): int
	{
		$configured = $config->getInt(self::CONFIG_APP, self::CONFIG_MAX_PIXELS, Attachment::MAX_PIXELS);

		return max(1, min(Attachment::MAX_PIXELS, $configured));
	}

	private function thumbnailMaxDimension(): int
	{
		$configured = $this->config->getInt(
			self::CONFIG_APP,
			self::CONFIG_THUMBNAIL_MAX_DIMENSION,
			self::DEFAULT_THUMBNAIL_MAX_DIMENSION,
		);

		return max(1, min(2000, $configured));
	}

	/**
	 * An ActivityStreams duration is an ISO 8601 duration, not seconds.
	 */
	private function duration(int $seconds): string
	{
		$hours = intdiv($seconds, 3600);
		$minutes = intdiv($seconds % 3600, 60);
		$rest = $seconds % 60;

		$value = 'PT';
		if ($hours > 0) {
			$value .= $hours . 'H';
		}
		if ($minutes > 0) {
			$value .= $minutes . 'M';
		}
		if ($rest > 0 || $value === 'PT') {
			$value .= $rest . 'S';
		}

		return $value;
	}

	private function url(Attachment $attachment, bool $thumbnail = false): string
	{
		$base = trim((string) $this->config->get(self::CONFIG_APP, 'instance.url', ''));
		$base = $base === '' ? '' : rtrim($base, '/');
		$path = '/api/v1/media/' . rawurlencode($attachment->id) . ($thumbnail ? '?variant=thumbnail' : '');

		return $base . $path;
	}

	private function assertTransition(Attachment $attachment, MediaProcessingState $next): void
	{
		if (!$attachment->processingState->canTransitionTo($next)) {
			throw new MediaProcessingException('media_processing_invalid_transition');
		}
	}

	private function assertVideoQuota(string $ownerId, int $incomingBytes): void
	{
		$quota = $this->config->getInt(self::CONFIG_APP, self::CONFIG_OWNER_VIDEO_QUOTA_BYTES, 0);
		if ($quota <= 0) {
			return;
		}

		if ($this->attachments->videoBytesForOwner($ownerId) + $incomingBytes > $quota) {
			throw new ValidationException(['file' => 'The account video storage quota is exhausted.']);
		}
	}

	private function enqueueProcessing(string $attachmentId): void
	{
		if ($this->queue === null) {
			return;
		}

		try {
			$this->queue->push(JobType::MEDIA_PROCESS, ['attachment_id' => $attachmentId]);
		} catch (\Throwable $exception) {
			($this->logger ?? new NullLogger())->warning('Media processing job could not be queued.', [
				'attachment_id' => $attachmentId,
				'reason' => 'media_process_enqueue_failed',
				'exception' => $exception,
			]);
		}
	}

	/**
	 * Writes every derived blob first and only then touches metadata, so a
	 * storage failure can never leave a row pointing at a missing object.
	 * Rows are replaced wholesale: a retried run converges on one ladder.
	 */
	private function replaceDerivedMedia(Attachment $attachment, ProcessedMedia $processed): void
	{
		$this->deleteRenditions($attachment);

		$writtenKeys = [];
		$posterKey = null;
		$captionKey = null;
		$storedRenditions = [];

		try {
			if ($processed->posterBytes !== null && $processed->posterMimeType !== null) {
				$extension = Attachment::EXTENSIONS[$processed->posterMimeType] ?? 'jpg';
				$posterKey = 'media/' . $attachment->id . '/poster.' . $extension;
				$this->blobs->put($posterKey, $processed->posterBytes);
				$writtenKeys[] = $posterKey;
			}

			if ($processed->captions !== null) {
				$captionKey = 'media/' . $attachment->id . '/captions.vtt';
				$this->blobs->put($captionKey, $processed->captions);
				$writtenKeys[] = $captionKey;
			}

			if ($this->renditions !== null) {
				foreach ($processed->renditions as $ordinal => $rendition) {
					$storedRenditions[] = $this->writeRendition($attachment, $ordinal, $rendition, $writtenKeys);
				}

				// Rows land before the metadata flips: a row without its blob
				// is impossible (the blob was just written), and a blob
				// without a row is cleaned up by the catch below.
				foreach ($storedRenditions as $rendition) {
					$this->renditions->insert($rendition);
				}
			}
		} catch (\Throwable $exception) {
			foreach ($writtenKeys as $key) {
				$this->cleanup($key);
			}
			$this->renditions?->deleteForAttachment($attachment->id);

			throw $exception;
		}

		if ($posterKey !== null) {
			if ($attachment->thumbnailKey !== '' && $attachment->thumbnailKey !== $posterKey) {
				$this->cleanup($attachment->thumbnailKey);
			}
			$this->attachments->updateThumbnailKey($attachment->id, $posterKey);
		} elseif ($attachment->thumbnailKey !== '') {
			$this->cleanup($attachment->thumbnailKey);
			$this->attachments->updateThumbnailKey($attachment->id, '');
		}

		if ($captionKey !== null) {
			if ($attachment->captionsKey !== null && $attachment->captionsKey !== $captionKey) {
				$this->cleanup($attachment->captionsKey);
			}
			$this->attachments->updateCaptions($attachment->id, $captionKey, $processed->captionLanguage);
		} elseif ($attachment->captionsKey !== null) {
			$this->cleanup($attachment->captionsKey);
			$this->attachments->updateCaptions($attachment->id, null, null);
		}
	}

	/**
	 * @param list<string> $writtenKeys collects blob keys for failure cleanup
	 */
	private function writeRendition(
		Attachment $attachment,
		int $ordinal,
		ProcessedRendition $rendition,
		array &$writtenKeys,
	): MediaRendition {
		if (substr_count($rendition->playlist, ProcessedRendition::MEDIA_URI_PLACEHOLDER) !== 1) {
			throw new MediaProcessingException('media_rendition_playlist_invalid');
		}

		$extension = Attachment::EXTENSIONS[$rendition->mimeType] ?? 'mp4';
		$key = 'media/' . $attachment->id . '/rendition-' . $ordinal . '.' . $extension;
		$this->blobs->put($key, $rendition->bytes);
		$writtenKeys[] = $key;

		return new MediaRendition(
			id: $this->ids->generate(),
			attachmentId: $attachment->id,
			ordinal: $ordinal,
			storageKey: $key,
			playlist: $rendition->playlist,
			mimeType: $rendition->mimeType,
			width: $rendition->width,
			height: $rendition->height,
			bandwidth: $rendition->bandwidth,
			byteSize: strlen($rendition->bytes),
			createdAt: Time::toSecondPrecision($this->clock->now()),
		);
	}

	private function deleteRenditions(Attachment $attachment): void
	{
		if ($this->renditions === null) {
			return;
		}

		foreach ($this->renditions->deleteForAttachment($attachment->id) as $rendition) {
			$this->cleanup($rendition->storageKey);
		}
	}

	private function captionLanguage(Attachment $attachment): string
	{
		$language = $attachment->captionLanguage ?? 'en';

		// A playlist attribute is not a place for arbitrary processor text.
		return preg_replace('/[^A-Za-z0-9-]/', '', $language) ?: 'en';
	}

	private function mediaUrl(Attachment $attachment, string $suffix): string
	{
		$base = trim((string) $this->config->get(self::CONFIG_APP, 'instance.url', ''));
		$base = $base === '' ? '' : rtrim($base, '/');

		return $base . '/api/v1/media/' . rawurlencode($attachment->id) . '/' . $suffix;
	}

	private function cleanup(string $key): void
	{
		if ($key === '') {
			return;
		}
		if ($this->blobDeletion !== null) {
			$this->blobDeletion->delete($key);
			return;
		}

		try {
			$this->blobs->delete($key);
		} catch (\Throwable) {
			// A cleanup failure must not hide the original write/DB error.
		}
	}
}
