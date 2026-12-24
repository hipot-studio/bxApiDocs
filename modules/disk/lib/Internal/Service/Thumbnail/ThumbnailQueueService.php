<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Entity\Thumbnail\ThumbnailQueueItem;
use Bitrix\Disk\Internal\Enum\Thumbnail\ThumbnailKind;
use Bitrix\Disk\Internal\Model\ThumbnailQueueTable;
use Bitrix\Disk\Internal\Repository\Thumbnail\ThumbnailQueueRepository;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\ProxyType;
use Bitrix\Main\Type\DateTime;

/**
 * Puts files into the queue of background thumbnails. A file is skipped when its kind gets no thumbnail or
 * is switched off, when it is too large, when it already has work (a refusal is final),
 * or when its b_file already has a thumbnail picture. Nothing here throws: a failure is logged and the
 * file stays with its icon. A display may resume a parked obsolete upload while retaining its send accounting.
 */
final class ThumbnailQueueService
{
	public function __construct(
		private readonly ThumbnailQueueRepository $repository = new ThumbnailQueueRepository(),
		private readonly ThumbnailKindResolver $kindResolver = new ThumbnailKindResolver(),
	)
	{
	}

	/**
	 * A new version of a file. A new document version replaces the pending rows of earlier ones
	 * and waits out a series of saves; a video waits for the frame taken by the browser.
	 * Outside user, group and common storages nothing is queued eagerly: there a document version
	 * only takes the place of a row already waiting after a showing.
	 */
	public function enqueueForVersion(File $file, bool $isFirstVersion): void
	{
		try
		{
			// The transformer cannot open a document encrypted with a password.
			if ($file->isLink() || $file->isPasswordProtected())
			{
				return;
			}

			$storageWithThumbnails = $this->isStorageWithThumbnails($file);
			$fileId = (int)$file->getFileId();
			$objectId = (int)$file->getId();
			$kind = $this->resolveKind($fileId, (string)$file->getName(), (int)$file->getSize());
			if ($kind === null || ($kind !== ThumbnailKind::Document && !$storageWithThumbnails))
			{
				return;
			}

			$priority = ThumbnailQueueTable::PRIORITY_UPLOAD;
			$isEager = true;
			if ($kind === ThumbnailKind::Document)
			{
				$dropped = $this->repository->deletePendingOfObjectExcept($objectId, $fileId);
				$isEager = $storageWithThumbnails && ThumbnailSettings::isDocumentEagerEnabled();
				if (!$isEager)
				{
					if ($dropped <= 0)
					{
						return;
					}

					// the shown document is being edited: its row moves to the newest version after the series
					$priority = ThumbnailQueueTable::PRIORITY_LAZY;
				}
			}

			$notBefore = new DateTime();
			$delay = match ($kind)
			{
				ThumbnailKind::Document => $isFirstVersion && $isEager
					? 0
					: ThumbnailSettings::getDocumentPauseSeconds(),
				ThumbnailKind::Video => ThumbnailSettings::getVideoFrameGraceSeconds(),
				ThumbnailKind::Svg => 0,
			};
			if ($delay > 0)
			{
				$notBefore->add("+{$delay} seconds");
			}

			$this->addIfNoPreview($fileId, $objectId, $kind, $priority, $notBefore);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception, ['objectId' => $file->getId()]);
		}
	}

	/** Queues only current video content returned by deletion of the head version. */
	public function enqueueForCurrentVideo(File $file): void
	{
		try
		{
			if ($file->isLink() || !$this->isStorageWithThumbnails($file))
			{
				return;
			}

			$fileId = (int)$file->getFileId();
			$objectId = (int)$file->getId();
			$kind = $this->resolveKind($fileId, (string)$file->getName(), (int)$file->getSize());
			if (
				$kind !== ThumbnailKind::Video
				|| !empty($this->repository->findFileIdsWithPreviewImage([$fileId]))
			)
			{
				return;
			}

			$notBefore = (new DateTime())->add('+' . ThumbnailSettings::getVideoFrameGraceSeconds() . ' seconds');
			$this->repository->reactivateDroppedForCurrentVideo($fileId, $objectId, $notBefore);
			$this->repository->add($this->createItem(
				$fileId,
				$objectId,
				$kind,
				ThumbnailQueueTable::PRIORITY_UPLOAD,
				$notBefore,
			));
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception, ['objectId' => $file->getId()]);
		}
	}

	/**
	 * A file attached through disk.uf.file. A video is left to the conversion the attachment orders itself,
	 * a version pinned to the attachment and, without the eager option, a document are queued only when
	 * they are shown.
	 */
	public function enqueueForAttachment(AttachedObject $attached): void
	{
		try
		{
			if ($attached->isSpecificVersion())
			{
				return;
			}

			$file = $attached->getFile()?->getRealObject();
			if (!$file instanceof File)
			{
				return;
			}

			$fileId = (int)$file->getFileId();
			$kind = $this->resolveKind($fileId, (string)$file->getName(), (int)$file->getSize());
			if (
				$kind === null
				|| $kind === ThumbnailKind::Video
				|| ($kind === ThumbnailKind::Document && !ThumbnailSettings::isDocumentEagerEnabled())
			)
			{
				return;
			}

			$this->addIfNoPreview(
				$fileId,
				(int)$file->getId(),
				$kind,
				ThumbnailQueueTable::PRIORITY_UPLOAD,
				new DateTime(),
			);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception, ['attachedObjectId' => $attached->getId()]);
		}
	}

	/**
	 * Files shown without a thumbnail. Candidates go in the order of the page, and no more than the lazy
	 * limit of them are queued.
	 *
	 * @param array<array{fileId: int, objectId: int, name: string, size: int}> $candidates for a link -
	 *   the b_file, object, name and size of its original
	 * @return int number of queued files
	 */
	public function enqueueLazy(array $candidates): int
	{
		try
		{
			$limit = ThumbnailSettings::getLazyLimit();
			if ($limit <= 0)
			{
				return 0;
			}

			$items = [];
			foreach ($candidates as $candidate)
			{
				$fileId = (int)($candidate['fileId'] ?? 0);
				if (isset($items[$fileId]))
				{
					continue;
				}

				$kind = $this->resolveKind(
					$fileId,
					(string)($candidate['name'] ?? ''),
					(int)($candidate['size'] ?? 0),
				);
				if ($kind === null)
				{
					continue;
				}

				$items[$fileId] = $this->createItem(
					$fileId,
					(int)($candidate['objectId'] ?? 0),
					$kind,
					ThumbnailQueueTable::PRIORITY_LAZY,
					new DateTime(),
				);
			}

			if (empty($items))
			{
				return 0;
			}

			$fileIds = array_keys($items);
			$skipped = array_flip(array_merge(
				$this->repository->findQueuedFileIds(
					$fileIds,
					includeDropped: false,
					includeHistoricalUploads: false,
				),
				$this->repository->findFileIdsWithPreviewImage($fileIds),
			));
			$items = array_diff_key($items, $skipped);
			$items = array_slice($items, 0, $limit);
			$videoFileIds = [];
			foreach ($items as $item)
			{
				if ($item->getKind() === ThumbnailKind::Video)
				{
					$videoFileIds[] = (int)$item->getFileId();
				}
			}

			$resumed = $this->repository->reactivateDroppedForLazy($videoFileIds);

			return $resumed + $this->repository->addMany($items);
		}
		catch (\Throwable $exception)
		{
			$this->logFailure($exception, ['candidates' => count($candidates)]);

			return 0;
		}
	}

	private function resolveKind(int $fileId, string $diskName, int $size): ?ThumbnailKind
	{
		if ($fileId <= 0)
		{
			return null;
		}

		$kind = $this->kindResolver->resolve($diskName);
		if ($kind === null || !ThumbnailSettings::isKindEnabled($kind))
		{
			return null;
		}

		return $this->kindResolver->isWithinSizeLimit($kind, $size) ? $kind : null;
	}

	private function addIfNoPreview(
		int $fileId,
		int $objectId,
		ThumbnailKind $kind,
		int $priority,
		DateTime $notBefore,
	): void
	{
		if (!empty($this->repository->findFileIdsWithPreviewImage([$fileId])))
		{
			return;
		}

		$this->repository->add($this->createItem($fileId, $objectId, $kind, $priority, $notBefore));
	}

	private function createItem(
		int $fileId,
		int $objectId,
		ThumbnailKind $kind,
		int $priority,
		DateTime $notBefore,
	): ThumbnailQueueItem
	{
		return (new ThumbnailQueueItem())
			->setFileId($fileId)
			->setObjectId($objectId)
			->setKind($kind)
			->setPriority($priority)
			->setStatus(ThumbnailQueueTable::STATUS_PENDING)
			->setNotBefore($notBefore)
		;
	}

	private function isStorageWithThumbnails(File $file): bool
	{
		$proxyType = $file->getStorage()?->getProxyType();

		return $proxyType instanceof ProxyType\User
			|| $proxyType instanceof ProxyType\Group
			|| $proxyType instanceof ProxyType\Common
		;
	}

	private function logFailure(\Throwable $exception, array $context): void
	{
		LoggerFactory::create('thumbnail', feature: 'thumbnail')->error(
			'Thumbnail could not be queued: {message}',
			['message' => $exception->getMessage()] + $context,
		);
	}
}
