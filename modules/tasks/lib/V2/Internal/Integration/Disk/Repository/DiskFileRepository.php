<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Disk\Repository;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Type\AttachedObjectCollection;
use Bitrix\Disk\Uf\FileUserType;
use Bitrix\Disk\Uf\Integration\DiskUploaderController;
use Bitrix\Disk\UrlManager as DiskUrlManager;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\FileTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Entity\DiskFileCollection;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Repository\Mapper\DiskFileMapper;
use Bitrix\Tasks\V2\Internal\Repository\TaskReadRepositoryInterface;
use Bitrix\UI\FileUploader\FileInfo;
use Bitrix\UI\FileUploader\PreviewImage;
use Bitrix\UI\FileUploader\PreviewImageOptions;

class DiskFileRepository implements DiskFileRepositoryInterface
{
	public function __construct(
		private readonly DiskFileMapper $diskFileMapper,
		private readonly TaskReadRepositoryInterface $taskReadRepository,
	)
	{

	}

	public function getByIds(array $ids): DiskFileCollection
	{
		if (!Loader::includeModule('disk'))
		{
			return new DiskFileCollection();
		}

		$files = DiskUploaderController::getFileInfo($ids);

		return $this->diskFileMapper->mapToCollection($files);
	}

	public function getByAttachmentContext(AttachmentContext $context): DiskFileCollection
	{
		if (!Loader::includeModule('disk'))
		{
			return new DiskFileCollection();
		}

		$ids = $context->getAttachmentIds();
		if (empty($ids))
		{
			return new DiskFileCollection();
		}

		$attachments = AttachedObject::loadBatchById($ids, ['OBJECT', 'VERSION']);
		$attachmentsById = [];
		$fileIds = [];
		$userFieldManager = Driver::getInstance()->getUserFieldManager();
		foreach ($attachments as $attachment)
		{
			$attachmentId = (int)$attachment->getId();
			$entityId = $context->getEntityId($attachmentId);
			if (
				$entityId === null
				|| !$userFieldManager->belongsToEntity($attachment, $context->userFieldEntityType, $entityId)
			)
			{
				continue;
			}

			$fileId = (int)$attachment->getFileId();
			if ($fileId <= 0)
			{
				continue;
			}

			$attachmentsById[$attachmentId] = $attachment;
			$fileIds[$fileId] = $fileId;
		}

		if (empty($fileIds))
		{
			return new DiskFileCollection();
		}

		$fileRows = FileTable::getList([
			'select' => ['ID', 'WIDTH', 'HEIGHT', 'FILE_SIZE', 'CONTENT_TYPE', 'FILE_NAME', 'ORIGINAL_NAME'],
			'filter' => ['@ID' => array_values($fileIds)],
		])->fetchAll();
		$fileRowsById = array_column($fileRows, null, 'ID');

		$files = [];
		foreach ($ids as $id)
		{
			$attachment = $attachmentsById[$id] ?? null;
			$fileRow = $attachment === null ? null : ($fileRowsById[$attachment->getFileId()] ?? null);
			if ($attachment === null || $fileRow === null)
			{
				continue;
			}

			$files[] = $this->createAttachmentFileInfo($attachment, $fileRow)->jsonSerialize();
		}

		return $this->diskFileMapper->mapToCollection($files);
	}

	public function getObjectIdsByAttachmentIds(array $attachmentIds): array
	{
		if (!Loader::includeModule('disk'))
		{
			return [];
		}

		$attachments = $this->getAttachments($attachmentIds);

		if ($attachments === null)
		{
			return [];
		}

		$attachmentMap = [];
		foreach ($attachments as $attachment)
		{
			$attachmentMap[(int)$attachment->getObjectId()] = (int)$attachment->getId();
		}

		return $attachmentMap;
	}

	public function getUniqueAttachmentIdsByObjectIds(array $attachmentIds): array
	{
		if (!Loader::includeModule('disk'))
		{
			return [];
		}

		$attachments = $this->getAttachments($attachmentIds);

		if ($attachments === null)
		{
			return [];
		}

		$attachmentIdsByObjectId = [];
		$ambiguousObjectIds = [];
		foreach ($attachments as $attachment)
		{
			$objectId = (int)$attachment->getObjectId();
			if (isset($ambiguousObjectIds[$objectId]))
			{
				continue;
			}

			if (isset($attachmentIdsByObjectId[$objectId]))
			{
				unset($attachmentIdsByObjectId[$objectId]);
				$ambiguousObjectIds[$objectId] = true;

				continue;
			}

			$attachmentIdsByObjectId[$objectId] = (int)$attachment->getId();
		}

		return $attachmentIdsByObjectId;
	}

	public function getOwnerIdsByFileIds(array $fileIds, int $taskId): array
	{
		if (!Loader::includeModule('disk'))
		{
			return [];
		}

		if (empty($fileIds))
		{
			return [];
		}

		$currentAttachmentIds = $this->taskReadRepository->getAttachmentIds($taskId);
		Collection::normalizeArrayValuesByInt($currentAttachmentIds, false);

		if (empty($currentAttachmentIds))
		{
			return [];
		}

		$currentAttachmentIdsMap = array_fill_keys($currentAttachmentIds, true);
		$attachmentIds = $this->resolveAttachmentIds($fileIds, $currentAttachmentIds, $currentAttachmentIdsMap);

		$attachments = $this->getAttachments(array_keys($attachmentIds));

		if ($attachments === null)
		{
			return [];
		}

		$attachmentMap = [];
		foreach ($attachments as $attachment)
		{
			$fileId = $attachmentIds[(int)$attachment->getId()] ?? null;

			if ($fileId !== null)
			{
				$attachmentMap[$fileId] = (int)$attachment->getCreatedBy();
			}
		}

		return $attachmentMap;
	}

	private function createAttachmentFileInfo(AttachedObject $attachment, array $fileRow): FileInfo
	{
		$attachmentId = (int)$attachment->getId();
		$fileId = (int)$attachment->getFileId();
		$fileName = $attachment->getName();

		$fileInfo = new FileInfo(
			$attachmentId,
			$fileName,
			(string)($fileRow['CONTENT_TYPE'] ?? ''),
			(int)($fileRow['FILE_SIZE'] ?? 0),
		);
		$fileInfo->setFileId($fileId);
		$fileInfo->setWidth((int)($fileRow['WIDTH'] ?? 0));
		$fileInfo->setHeight((int)($fileRow['HEIGHT'] ?? 0));
		$fileInfo->setCustomData([
			'objectId' => (int)$attachment->getObjectId(),
			'createdBy' => (int)$attachment->getObject()?->getCreatedBy(),
		]);

		$downloadUrl = UrlManager::getInstance()->create(
			'disk.attachedObject.download',
			['attachedObjectId' => $attachmentId],
		);
		$fileInfo->setDownloadUrl((string)$downloadUrl);

		if (!$fileInfo->isImage())
		{
			return $fileInfo;
		}

		$fileRow['ORIGINAL_NAME'] = $fileName;
		if (DiskUploaderController::shouldTreatImageAsFile($fileRow))
		{
			$fileInfo->setTreatImageAsFile(true);

			return $fileInfo;
		}

		$previewOptions = ['width' => 1200, 'height' => 1200];
		$previewUrl = DiskUrlManager::getUrlToActionShowUfFile($attachmentId, $previewOptions);
		$rectangle = PreviewImage::getSize($fileInfo, new PreviewImageOptions($previewOptions));
		$fileInfo->setPreviewUrl($previewUrl, $rectangle->getWidth(), $rectangle->getHeight());

		return $fileInfo;
	}

	private function resolveAttachmentIds(
		array $fileIds,
		array $currentAttachmentIds,
		array $currentAttachmentIdsMap,
	): array
	{
		$objectIdsByAttachmentId = null;
		$attachmentIds = [];

		foreach ($fileIds as $fileId)
		{
			[$type, $realValue] = FileUserType::detectType($fileId);
			if ($type === FileUserType::TYPE_NEW_OBJECT)
			{
				if ($objectIdsByAttachmentId === null)
				{
					$objectIdsByAttachmentId = $this->getUniqueAttachmentIdsByObjectIds($currentAttachmentIds);
				}

				$realValue = (int)$realValue;
				if (isset($objectIdsByAttachmentId[$realValue]))
				{
					$attachmentIds[$objectIdsByAttachmentId[$realValue]] = $fileId;
				}
			}
			elseif (isset($currentAttachmentIdsMap[(int)$realValue]))
			{
				$attachmentIds[(int)$realValue] = $fileId;
			}
		}

		return $attachmentIds;
	}

	protected function getAttachments(array $attachmentIds): ?AttachedObjectCollection
	{
		Collection::normalizeArrayValuesByInt($attachmentIds, false);

		if (empty($attachmentIds))
		{
			return null;
		}

		/** @var AttachedObjectCollection $attachments */
		$attachments = AttachedObjectCollection::createByIds(...$attachmentIds);

		return $attachments;
	}

}
