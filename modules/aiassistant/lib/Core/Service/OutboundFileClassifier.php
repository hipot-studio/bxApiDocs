<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Dto\CallbackDataDto;
use Bitrix\AiAssistant\Core\Dto\OutboundFileClassificationDto;
use Bitrix\AiAssistant\Core\Enum\OutboundFileFallbackReason;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Entity\File\FileCollection;
use Bitrix\Im\V2\Entity\File\FileItem;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

/**
 * Splits the files of an AI answer between the file block, the gallery block and the file tail before
 * the answer is published.
 *
 * The choice of the block is made once for the whole set and never file by file: one non-gallery file
 * among the accepted ones sends the whole set to the file block, and a set of gallery files alone keeps
 * the gallery it has today.
 *
 * Read-only by contract: the answer may still not be published after the split, so the classifier must not
 * raise content versions, post messages or write anything else.
 */
class OutboundFileClassifier
{
	/**
	 * Copy of the protected FileValidationService::MAX_GALLERY_SIZE of im
	 * (im/lib/V2/Message/BlocksBuilder/Validation/FileValidationService.php), which has no public reader.
	 * OutboundFileClassifierTest fails once the two values drift apart.
	 */
	public const MAX_GALLERY_SIZE = 10;

	/**
	 * Copy of the protected FileValidationService::MAX_FILE_BLOCK_SIZE of the same class of im, closed for
	 * reading in the same way. im cuts the excess of a block without an error, so a divergence would be
	 * silent in production and is made loud by OutboundFileClassifierTest instead.
	 */
	public const MAX_FILE_BLOCK_SIZE = 10;

	/**
	 * @param bool $galleryAvailable whether this portal shows the gallery block, see GalleryBlockAvailability
	 * @param bool $fileBlockAvailable whether this portal shows the file block, see FileBlockAvailability.
	 *     The default is the state of the portal option the block is kept behind: a caller that has not
	 *     asked gets the behaviour of the portal without the block, never a block the portal would refuse.
	 */
	public function classify(
		CallbackDataDto $callbackData,
		bool $galleryAvailable = true,
		bool $fileBlockAvailable = false,
	): ?OutboundFileClassificationDto
	{
		$diskFileIds = $this->getOutboundFileIdCollector()->collect(
			$callbackData->responseBody['outbound_files'] ?? null,
			journalPrefix: 'classify',
		);
		if ($diskFileIds === [])
		{
			return null;
		}

		if (!Loader::includeModule('disk') || !Loader::includeModule('im'))
		{
			return null;
		}

		$chatId = $callbackData->chatContext->chatId;
		$chatFolderId = (int)$this->resolveChatFolderId($chatId);
		if ($chatFolderId <= 0)
		{
			$this->getTracedLogger()->error(sprintf(
				'classify: chat %d has no disk folder, dropping %d file(s)',
				$chatId,
				count($diskFileIds),
			));

			return null;
		}

		$files = $this->loadFileItems($diskFileIds, $chatId);

		$acceptedFileIds = [];
		$galleryTypedFileIds = [];
		$undeliveredImageCount = 0;
		$folderRejectedCount = 0;
		$missingFileCount = 0;

		foreach ($diskFileIds as $diskFileId)
		{
			$file = $files[$diskFileId] ?? null;
			if ($file === null)
			{
				// Nothing is left on the disk to tell a picture from a document, so what such a loss is
				// called is decided below, once the type of the whole set is known.
				$missingFileCount++;
				$this->getTracedLogger()->error(sprintf(
					'classify: disk file %d of chat %d not found, the answer cannot deliver it',
					$diskFileId,
					$chatId,
				));

				continue;
			}

			$isGalleryFile = $file->isGalleryType();
			if (!$this->belongsToChatFolder($file, $chatFolderId))
			{
				if ($isGalleryFile)
				{
					$undeliveredImageCount++;
				}
				else
				{
					$folderRejectedCount++;
				}

				$this->getTracedLogger()->error(sprintf(
					'classify: rejected disk file %d outside chat %d folder %d',
					$diskFileId,
					$chatId,
					$chatFolderId,
				));

				continue;
			}

			$acceptedFileIds[] = $diskFileId;
			if ($isGalleryFile)
			{
				$galleryTypedFileIds[$diskFileId] = true;
			}
		}

		$fallbackReasons = [];
		if ($folderRejectedCount > 0)
		{
			$fallbackReasons[OutboundFileFallbackReason::FolderRejected->value] = $folderRejectedCount;
		}

		$isFileBlockSet = count($galleryTypedFileIds) < count($acceptedFileIds);

		// A set with a file of another kind in it is no longer the image generation flow, so an id the
		// disk does not resolve is told about as a file: the picture counter speaks a phrase about
		// pictures, and a reader who asked for documents would be told about something else entirely.
		// A set of pictures alone - and a set nothing of which resolved, which is what that flow looks
		// like when the disk lost it whole - keeps counting the loss as a picture.
		if ($missingFileCount > 0)
		{
			if ($isFileBlockSet)
			{
				$fallbackReasons[OutboundFileFallbackReason::FileMissing->value] = $missingFileCount;
			}
			else
			{
				$undeliveredImageCount += $missingFileCount;
			}
		}

		if ($isFileBlockSet && $fileBlockAvailable)
		{
			$fileBlockFileIds = array_slice($acceptedFileIds, 0, self::MAX_FILE_BLOCK_SIZE);
			$tailFileIds = array_slice($acceptedFileIds, self::MAX_FILE_BLOCK_SIZE);
			if ($tailFileIds !== [])
			{
				$fallbackReasons[OutboundFileFallbackReason::BlockLimit->value] = count($tailFileIds);
			}

			return new OutboundFileClassificationDto(
				galleryFileIds: [],
				undeliveredImageCount: $undeliveredImageCount,
				tailFileIds: $tailFileIds,
				fileBlockFileIds: $fileBlockFileIds,
				fallbackReasons: $fallbackReasons,
			);
		}

		// The set gets no block of its own, so the portal keeps the split it had before the file block:
		// gallery plus tail. Sending the whole set to the tail instead would take a working gallery away
		// from an answer only because the file block is closed, so the reason is recorded and left silent.
		if ($acceptedFileIds !== [] && ($isFileBlockSet || !$galleryAvailable))
		{
			$fallbackReasons[OutboundFileFallbackReason::BlockUnavailable->value] = count($acceptedFileIds);
		}

		$galleryCandidates = [];
		$tailFileIds = [];
		foreach ($acceptedFileIds as $diskFileId)
		{
			if ($galleryAvailable && isset($galleryTypedFileIds[$diskFileId]))
			{
				$galleryCandidates[] = $diskFileId;
			}
			else
			{
				$tailFileIds[] = $diskFileId;
			}
		}

		$galleryFileIds = array_slice($galleryCandidates, 0, self::MAX_GALLERY_SIZE);
		$undeliveredImageCount += count($galleryCandidates) - count($galleryFileIds);

		return new OutboundFileClassificationDto(
			galleryFileIds: $galleryFileIds,
			undeliveredImageCount: $undeliveredImageCount,
			tailFileIds: $tailFileIds,
			fallbackReasons: $fallbackReasons,
		);
	}

	protected function getOutboundFileIdCollector(): OutboundFileIdCollector
	{
		return new OutboundFileIdCollector($this->getTracedLogger());
	}

	protected function resolveChatFolderId(int $chatId): ?int
	{
		return Chat::getInstance($chatId)->getDiskFolderId();
	}

	/**
	 * The files are read once and their disk models are preloaded: the block validator of im resolves the very
	 * same files right after the classification.
	 *
	 * @param int[] $diskFileIds
	 * @return array<int, FileItem> keyed by disk file id, missing files are absent
	 */
	protected function loadFileItems(array $diskFileIds, int $chatId): array
	{
		$files = FileCollection::initByDiskFilesIds($diskFileIds, $chatId);
		FileCollection::addDiskFilesToPreload($files->getDiskFiles());

		$fileItems = [];
		foreach ($files as $file)
		{
			$fileItems[$file->getDiskFileId()] = $file;
		}

		return $fileItems;
	}

	protected function belongsToChatFolder(FileItem $file, int $chatFolderId): bool
	{
		return (int)$file->getDiskFile()?->getParentId() === $chatFolderId;
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
