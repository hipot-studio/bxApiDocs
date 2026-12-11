<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Disk\Folder;
use Bitrix\Disk\File;
use Bitrix\Disk\Storage;
use Bitrix\UI\RichText\Disk\ContextProvider as RichTextContextProvider;
use Throwable;

final class ContextProvider implements RichTextContextProvider
{
	public function getWritableField(array $identity, int $userId): ?array
	{
		if ((new Capability())->resolveMode(false, false) !== Capability::MODE_UPLOAD || $userId < 1)
		{
			return null;
		}

		$entityTypeId = $identity['entityTypeId'] ?? null;
		$ufId = $identity['ufId'] ?? null;
		$itemId = $identity['itemId'] ?? null;
		$categoryId = $identity['categoryId'] ?? null;
		if (!is_int($entityTypeId) || $entityTypeId < 1 || !is_int($ufId) || $ufId < 1
			|| ($itemId !== null && (!is_int($itemId) || $itemId < 1))
			|| ($categoryId !== null && (!is_int($categoryId) || $categoryId < 0 || $itemId !== null)))
		{
			return null;
		}
		if (!in_array($entityTypeId, [
			\CCrmOwnerType::Lead,
			\CCrmOwnerType::Deal,
			\CCrmOwnerType::Contact,
			\CCrmOwnerType::Company,
			\CCrmOwnerType::Quote,
		], true) && !\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId))
		{
			return null;
		}

		try
		{
			$factory = Container::getInstance()->getFactory($entityTypeId);
			if ($factory === null)
			{
				return null;
			}

			$field = null;
			foreach ($factory->getUserFields() as $userField)
			{
				if ((int)($userField['ID'] ?? 0) === $ufId)
				{
					$field = $userField;
					break;
				}
			}
			if ($field === null || ($field['USER_TYPE_ID'] ?? null) !== 'rich_text'
				|| VisibilityManager::getVisibleUserFields([$field], $userId) === [])
			{
				return null;
			}

			$permissions = Container::getInstance()->getUserPermissions($userId)->item();
			if ($itemId === null)
			{
				$item = $factory->createItem();
				if ($categoryId !== null)
				{
					$item->setCategoryId($categoryId);
				}

				return $permissions->canAddItem($item) ? $field : null;
			}

			$item = $factory->getItem($itemId);
			if ($item === null)
			{
				return null;
			}

			$identifier = new ItemIdentifier($entityTypeId, $itemId, $item->getCategoryIdForPermissions());

			return $permissions->canUpdateItemIdentifier($identifier) ? $field : null;
		}
		catch (Throwable)
		{
			return null;
		}
	}

	public function getUploadTarget(array $identity, int $userId): ?array
	{
		if ($this->getWritableField($identity, $userId) === null)
		{
			return null;
		}

		try
		{
			$privateStorage = new PrivateStorage();
			$storage = $privateStorage->getStorage();
			$folder = $privateStorage->getOrCreateMonthFolder();
			if ($storage === null || $folder === null || (int)$folder->getStorageId() !== (int)$storage->getId())
			{
				return null;
			}

			return ['folder' => $folder, 'storage' => $storage];
		}
		catch (Throwable)
		{
			return null;
		}
	}

	public function withUploadAccess(Folder $folder, Storage $storage, callable $operation): mixed
	{
		$context = $storage->getCurrentUserSecurityContext();
		if (!$context instanceof SecurityContext)
		{
			return false;
		}

		return $context->withUploadFolder((int)$folder->getId(), $operation(...));
	}

	public function confirmUpload(File $file, int $userId): bool
	{
		return DiskAbandonedUploadCleanupAgent::schedule(
			(int)$file->getId(), (int)$file->getFileId(), $userId,
		);
	}

	public function onUploadedFileRemoved(int $objectId, int $fileId): void
	{
		if (\CFile::GetFileArray($fileId))
		{
			DiskSnapshotCleanupAgent::schedulePhysicalFileCleanup($objectId, $fileId);
		}
	}
}
