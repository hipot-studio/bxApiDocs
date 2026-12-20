<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Enum\Thumbnail\ThumbnailKind;
use Bitrix\Disk\Internal\Model\ThumbnailQueueTable;
use Bitrix\Disk\Internal\Repository\Thumbnail\FilePreviewRepository;
use Bitrix\Disk\Internal\Repository\Thumbnail\ThumbnailQueueRepository;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internals\VersionTable;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\Viewer\PreviewManager;

/**
 * Takes the first frame of a video the browser of its uploader has taken and makes it the thumbnail of the
 * current version. The frame comes from the browser and is not trusted: it is taken only for a video whose
 * current version the user has just uploaded and that has no thumbnail yet, and only as a real jpeg or png
 * within the limits of bytes and size. The queue row of the version is closed, so no command is sent for it.
 */
final class VideoFrameAcceptor
{
	public const ERROR_NOT_FOUND = 'VIDEO_FRAME_NOT_FOUND';
	public const ERROR_NOT_VIDEO = 'VIDEO_FRAME_NOT_VIDEO';
	public const ERROR_NOT_AUTHOR = 'VIDEO_FRAME_NOT_AUTHOR';
	public const ERROR_VERSION_EXPIRED = 'VIDEO_FRAME_VERSION_EXPIRED';
	public const ERROR_CONTENT_CHANGED = 'VIDEO_FRAME_CONTENT_CHANGED';
	public const ERROR_PREVIEW_EXISTS = 'VIDEO_FRAME_PREVIEW_EXISTS';
	public const ERROR_INVALID_FRAME = 'VIDEO_FRAME_INVALID';
	public const ERROR_SAVE = 'VIDEO_FRAME_SAVE';

	public const MAX_BYTES = 1048576;
	public const MAX_WIDTH = 1280;
	public const MAX_HEIGHT = 720;
	public const MAX_VERSION_AGE_SECONDS = 1800;

	// The browser rounds the size of the frame it fits into the box.
	private const SIZE_TOLERANCE = 2;

	private const SIGNATURES = [
		'image/jpeg' => "\xFF\xD8\xFF",
		'image/png' => "\x89PNG\r\n\x1A\n",
	];
	private const EXTENSIONS = [
		'image/jpeg' => 'jpg',
		'image/png' => 'png',
	];

	public function __construct(
		private readonly ThumbnailKindResolver $kindResolver = new ThumbnailKindResolver(),
		private readonly ThumbnailQueueRepository $repository = new ThumbnailQueueRepository(),
		private readonly ThumbnailOutcomeRecorder $recorder = new ThumbnailOutcomeRecorder(),
		private readonly ThumbnailReadyNotifier $notifier = new ThumbnailReadyNotifier(),
		private readonly PreviewManager $previewManager = new PreviewManager(),
		private readonly FilePreviewRepository $previews = new FilePreviewRepository(),
	)
	{
	}

	/**
	 * @param File $file the file or a link to it; the frame goes to the original
	 * @param array $frame the uploaded file of the request: name, type, tmp_name, size, error
	 * @param int|null $contentSize size of the video the frame is taken from, null when it is not checked
	 */
	public function accept(File $file, int $userId, array $frame, ?int $contentSize = null): Result
	{
		try
		{
			return $this->acceptInner($file, $userId, $frame, $contentSize);
		}
		catch (\Throwable $exception)
		{
			LoggerFactory::create(id: 'thumbnail', feature: 'thumbnail')->error(
				'Video frame was not accepted: {message}',
				['message' => $exception->getMessage(), 'objectId' => $file->getId()],
			);

			return $this->reject(self::ERROR_SAVE);
		}
	}

	private function acceptInner(File $file, int $userId, array $frame, ?int $contentSize): Result
	{
		$original = $file->getRealObject();
		if (!$original instanceof File)
		{
			return $this->reject(self::ERROR_NOT_FOUND);
		}

		if ($this->kindResolver->resolve((string)$original->getName()) !== ThumbnailKind::Video)
		{
			return $this->reject(self::ERROR_NOT_VIDEO);
		}

		$bFileId = (int)$original->getFileId();
		if ($bFileId <= 0)
		{
			return $this->reject(self::ERROR_NOT_FOUND);
		}

		$versionError = $this->checkCurrentVersion((int)$original->getId(), $bFileId, $userId);
		if ($versionError !== null)
		{
			return $this->reject($versionError);
		}

		// The user may have put another content into the file while the frame of the former one was on its way.
		if ($contentSize !== null && $contentSize !== (int)$original->getSize())
		{
			return $this->reject(self::ERROR_CONTENT_CHANGED);
		}

		if ($this->hasPreviewImage($bFileId))
		{
			return $this->reject(self::ERROR_PREVIEW_EXISTS);
		}

		$frameFile = $this->normalizeFrame($frame);
		if ($frameFile === null)
		{
			return $this->reject(self::ERROR_INVALID_FRAME);
		}

		$frameFile['MODULE_ID'] = 'main';
		$previewImageId = (int)\CFile::SaveFile($frameFile, 'main_preview');
		if ($previewImageId <= 0)
		{
			return $this->reject(self::ERROR_SAVE);
		}

		// The picture of the transformer may have come while the frame was being saved: it wins.
		if ($this->hasPreviewImage($bFileId))
		{
			\CFile::Delete($previewImageId);

			return $this->reject(self::ERROR_PREVIEW_EXISTS);
		}

		$saveResult = $this->previewManager->setPreviewImageId($bFileId, $previewImageId);
		if (!$saveResult->isSuccess())
		{
			\CFile::Delete($previewImageId);

			return $this->reject(self::ERROR_SAVE);
		}

		$item = $this->repository->findByFileId($bFileId);
		if ($item !== null && !in_array($item->getStatus(), ThumbnailQueueTable::DONE_STATUSES, true))
		{
			$this->recorder->recordDone($item);
		}

		$this->notifier->notify($bFileId);

		return new Result();
	}

	/**
	 * The b_file of the file must be a version the user has uploaded no longer than the age limit ago.
	 * The uploader is OBJECT_UPDATED_BY: a join of the new content into the last version rewrites it,
	 * whereas CREATED_BY keeps whoever made the row.
	 */
	private function checkCurrentVersion(int $objectId, int $bFileId, int $userId): ?string
	{
		if ($userId <= 0)
		{
			return self::ERROR_NOT_AUTHOR;
		}

		$version = VersionTable::query()
			->setSelect(['OBJECT_UPDATED_BY', 'CREATE_TIME'])
			->where('OBJECT_ID', $objectId)
			->where('FILE_ID', $bFileId)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;
		if (!is_array($version) || (int)$version['OBJECT_UPDATED_BY'] !== $userId)
		{
			return self::ERROR_NOT_AUTHOR;
		}

		$createTime = $version['CREATE_TIME'];
		if (
			!$createTime instanceof DateTime
			|| $createTime->getTimestamp() < time() - self::MAX_VERSION_AGE_SECONDS
		)
		{
			return self::ERROR_VERSION_EXPIRED;
		}

		return null;
	}

	private function hasPreviewImage(int $bFileId): bool
	{
		return $this->previews->hasPreviewImage($bFileId);
	}

	/**
	 * Name, type and size of the frame are taken from its bytes, never from the request.
	 *
	 * @return array|null the file array to save, or null when the frame is not a picture within the limits
	 */
	private function normalizeFrame(array $frame): ?array
	{
		if (isset($frame['error']) && (int)$frame['error'] !== UPLOAD_ERR_OK)
		{
			return null;
		}

		$path = $frame['tmp_name'] ?? null;
		if (
			!is_string($path)
			|| $path === ''
			|| preg_match('#^[a-z][a-z0-9+.-]*://#i', $path)
			|| !is_file($path)
		)
		{
			return null;
		}

		$size = (int)filesize($path);
		if ($size <= 0 || $size > self::MAX_BYTES)
		{
			return null;
		}

		$contentType = $this->detectContentType($path);
		if ($contentType === null)
		{
			return null;
		}

		$fileArray = [
			'name' => 'video-frame.' . self::EXTENSIONS[$contentType],
			'type' => $contentType,
			'tmp_name' => $path,
			'size' => $size,
			'error' => UPLOAD_ERR_OK,
		];

		$checkError = \CFile::CheckImageFile(
			$fileArray,
			self::MAX_BYTES,
			self::MAX_WIDTH + self::SIZE_TOLERANCE,
			self::MAX_HEIGHT + self::SIZE_TOLERANCE,
		);
		if ($checkError !== null && $checkError !== '')
		{
			return null;
		}

		return $fileArray;
	}

	private function detectContentType(string $path): ?string
	{
		$handle = fopen($path, 'rb');
		if ($handle === false)
		{
			return null;
		}
		$head = (string)fread($handle, 8);
		fclose($handle);

		foreach (self::SIGNATURES as $contentType => $signature)
		{
			if (str_starts_with($head, $signature))
			{
				return $contentType;
			}
		}

		return null;
	}

	private function reject(string $code): Result
	{
		return (new Result())->addError(new Error('Video frame was not accepted', $code));
	}
}
