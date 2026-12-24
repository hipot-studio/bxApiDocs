<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

use Bitrix\Crm\Integration\StorageType;
use Bitrix\Crm\Service\Container;
use Bitrix\Disk\File;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Uri;

/**
 * Disk attachments of an activity. The download URL is built by crm and checks access to the activity,
 * legacy File and WebDav storages are not shown.
 *
 * An activity is visible to its responsible even without access to its owner, while its files are not:
 * they are shown only when the user can read the main owner of the activity.
 */
final class ActivityFiles
{
	/** @var \Closure(int $ownerTypeId, int $ownerId): bool */
	private \Closure $canReadOwner;
	/**
	 * @var \Closure(int[] $fileIds, int $activityId): array<array{ID: int, NAME: string, BYTES: int, VIEW_URL: string}>
	 */
	private \Closure $filesLoader;

	public function __construct(int $userId, ?\Closure $canReadOwner = null, ?\Closure $filesLoader = null)
	{
		$this->canReadOwner = $canReadOwner
			?? static fn(int $typeId, int $id): bool => self::canReadOwnerByCrm($userId, $typeId, $id);
		$this->filesLoader = $filesLoader ?? self::loadFiles(...);
	}

	/**
	 * @param array $activity row of CCrmActivity
	 * @return array<array{id: int, name: string, size: int, url: string}>
	 */
	public function get(array $activity): array
	{
		if ((int)($activity['STORAGE_TYPE_ID'] ?? 0) !== StorageType::Disk)
		{
			return [];
		}

		$fileIds = array_values(array_unique(array_filter(
			$this->getStorageElementIds($activity),
			static fn(int $id): bool => $id > 0,
		)));
		if (empty($fileIds))
		{
			return [];
		}

		$ownerTypeId = (int)($activity['OWNER_TYPE_ID'] ?? 0);
		$ownerId = (int)($activity['OWNER_ID'] ?? 0);
		if ($ownerTypeId <= 0 || $ownerId <= 0 || !($this->canReadOwner)($ownerTypeId, $ownerId))
		{
			return [];
		}

		$infos = [];
		foreach (($this->filesLoader)($fileIds, (int)($activity['ID'] ?? 0)) as $info)
		{
			$infos[(int)($info['ID'] ?? 0)] = $info;
		}

		$files = [];
		foreach ($fileIds as $fileId)
		{
			$info = $infos[$fileId] ?? null;
			$url = (string)($info['VIEW_URL'] ?? '');
			if ($info === null || $url === '')
			{
				continue;
			}

			$files[] = [
				'id' => $fileId,
				'name' => (string)$info['NAME'],
				'size' => (int)$info['BYTES'],
				'url' => $url,
			];
		}

		return $files;
	}

	/**
	 * @return int[]
	 */
	private function getStorageElementIds(array $activity): array
	{
		if (!is_array($activity['STORAGE_ELEMENT_IDS'] ?? null))
		{
			\CCrmActivity::PrepareStorageElementIDs($activity);
		}

		$ids = $activity['STORAGE_ELEMENT_IDS'] ?? [];

		return is_array($ids) ? array_map('intval', array_values($ids)) : [];
	}

	private static function canReadOwnerByCrm(int $userId, int $ownerTypeId, int $ownerId): bool
	{
		return Container::getInstance()->getUserPermissions($userId)->item()->canRead($ownerTypeId, $ownerId);
	}

	/**
	 * One query for all files instead of DiskManager::getFileInfo() per file. The URL points to crm_show_file.php
	 * with the activity as the owner, which checks access itself. Quick access params (_efd) are not added:
	 * they cost a b_file query per image or video and bypass the access check.
	 *
	 * @param int[] $fileIds
	 */
	private static function loadFiles(array $fileIds, int $activityId): array
	{
		if (!Loader::includeModule('disk'))
		{
			return [];
		}

		$result = [];
		$models = File::getModelList([
			'filter' => ['@ID' => $fileIds, '=TYPE' => ObjectTable::TYPE_FILE],
		]);
		foreach ($models as $file)
		{
			$uri = new Uri('/bitrix/tools/crm_show_file.php');
			$uri->addParams([
				'fileId' => (int)$file->getId(),
				'ownerTypeId' => \CCrmOwnerType::Activity,
				'ownerId' => $activityId,
			]);

			$result[] = [
				'ID' => (int)$file->getId(),
				'NAME' => (string)$file->getName(),
				'BYTES' => (int)$file->getSize(),
				'VIEW_URL' => $uri->getUri(),
			];
		}

		return $result;
	}
}
