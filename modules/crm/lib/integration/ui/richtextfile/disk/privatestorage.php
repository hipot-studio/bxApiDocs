<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Disk\Driver;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\FolderTable;
use Bitrix\Disk\Storage;
use Bitrix\Disk\SystemUser;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;

final class PrivateStorage
{
	private const STORAGE_NAME = 'CRM_RICH_TEXT_FILES';
	private const LOCK_TIMEOUT = 10;

	private ?Storage $storage = null;

	public static function isOwnStorage(Storage $storage): bool
	{
		return $storage->getModuleId() === 'crm'
			&& $storage->getEntityType() === ProxyType::class
			&& $storage->getEntityId() === 'rich_text'
			&& $storage->getName() === self::STORAGE_NAME
		;
	}

	public function getStorage(): ?Storage
	{
		if ($this->storage instanceof Storage)
		{
			return $this->storage;
		}

		if (!Loader::includeModule('disk'))
		{
			return null;
		}

		$this->storage = Driver::getInstance()->addStorageIfNotExist([
			'NAME' => self::STORAGE_NAME,
			'MODULE_ID' => 'crm',
			'ENTITY_TYPE' => ProxyType::class,
			'ENTITY_ID' => 'rich_text',
		]);

		return $this->storage;
	}

	public function getOrCreateMonthFolder(?\DateTimeImmutable $now = null): ?Folder
	{
		$storage = $this->getStorage();
		if ($storage === null)
		{
			return null;
		}

		$month = ($now ?? new \DateTimeImmutable())->format('Y-m');
		$folder = $this->findMonthFolder($storage, $month);
		if ($folder !== null)
		{
			return $folder;
		}

		$connection = Application::getConnection();
		$lockName = 'crm_rtf_disk_month_' . $storage->getId() . '_' . $month;
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			return null;
		}

		try
		{
			$folder = $this->findMonthFolder($storage, $month);
			if ($folder !== null)
			{
				return $folder;
			}

			return $storage->addFolder([
				'NAME' => $month,
				'CREATED_BY' => SystemUser::SYSTEM_USER_ID,
			]);
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private function findMonthFolder(Storage $storage, string $month): ?Folder
	{
		$folder = $storage->getChild([
			'=NAME' => $month,
			'=TYPE' => FolderTable::TYPE_FOLDER,
		]);

		return $folder instanceof Folder ? $folder : null;
	}
}
