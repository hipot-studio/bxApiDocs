<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Disk\File;
use Bitrix\Disk\Storage;
use Bitrix\Disk\SystemUser;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Throwable;

final class DiskAbandonedUploadCleanupAgent
{
	private const GRACE_SECONDS = 4 * 3600;
	private const LOCK_TIMEOUT = 10;

	public static function schedule(int $objectId, int $fileId, int $userId): bool
	{
		if ($objectId < 1 || $fileId < 1 || $userId < 0)
		{
			return false;
		}

		$next = DateTime::createFromTimestamp(time() + self::GRACE_SECONDS)->toString();

		return (int)\CAgent::AddAgent(
			self::expression($objectId, $fileId, $userId),
			'crm', 'N', 300, next_exec: $next, existError: false,
		) > 0;
	}

	public static function run(int $objectId, int $fileId, int $userId): string
	{
		if ($objectId < 1 || $fileId < 1 || $userId < 0 || !Loader::includeModule('disk'))
		{
			return '';
		}

		$expression = self::expression($objectId, $fileId, $userId);
		$connection = Application::getConnection();
		$lockName = self::lockName($objectId);
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			return $expression;
		}

		try
		{
			$file = File::loadById($objectId);
			if (!$file instanceof File)
			{
				return '';
			}
			$storage = $file->getStorage();
			if (!$storage instanceof Storage || !PrivateStorage::isOwnStorage($storage)
				|| (int)$file->getCreatedBy() !== $userId || (int)$file->getFileId() !== $fileId)
			{
				return '';
			}
			if ($file->countAttachedObjects() > 0 || $file->isDeleted())
			{
				return '';
			}
			if (time() - $file->getCreateTime()->getTimestamp() < self::GRACE_SECONDS)
			{
				return $expression;
			}
			if (!DiskSnapshotCleanupAgent::schedulePhysicalFileCleanup($objectId, $fileId))
			{
				return $expression;
			}

			return $file->delete(SystemUser::SYSTEM_USER_ID) ? '' : $expression;
		}
		catch (Throwable)
		{
			return $expression;
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	public static function lockName(int $objectId): string
	{
		return 'crm_rtf_upload_' . $objectId;
	}

	private static function expression(int $objectId, int $fileId, int $userId): string
	{
		return '\\' . self::class . '::run(' . $objectId . ', ' . $fileId . ', ' . $userId . ');';
	}
}
