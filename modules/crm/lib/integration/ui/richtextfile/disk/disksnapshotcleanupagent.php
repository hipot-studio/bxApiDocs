<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Disk\File;
use Bitrix\Main\Loader;
use Bitrix\Recyclebin\Recyclebin;
use Throwable;

final class DiskSnapshotCleanupAgent
{
	public static function schedulePhysicalFileCleanup(int $objectId, int $fileId): bool
	{
		if ($objectId < 1 || $fileId < 1)
		{
			return false;
		}

		try
		{
			return (int)\CAgent::AddAgent(
				self::physicalFileExpression($objectId, $fileId),
				'crm', 'N', 300, existError: false,
			) > 0;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	public static function runPhysicalFileCleanup(int $objectId, int $fileId): string
	{
		if ($objectId < 1 || $fileId < 1)
		{
			return '';
		}

		$expression = self::physicalFileExpression($objectId, $fileId);
		try
		{
			if (!Loader::includeModule('disk') || File::loadById($objectId) !== null)
			{
				return $expression;
			}

			if (!\CFile::GetByID($fileId)->Fetch())
			{
				return '';
			}

			\CFile::Delete($fileId);

			return \CFile::GetByID($fileId)->Fetch() ? $expression : '';
		}
		catch (Throwable)
		{
			return $expression;
		}
	}

	public static function schedule(array $objectIds, int $userId): bool
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $objectIds), static fn(int $id): bool => $id > 0)));
		if ($ids === [] || $userId < 0)
		{
			return false;
		}

		return (int)\CAgent::AddAgent(self::expression($ids, $userId), 'crm', 'N', 300, existError: false) > 0;
	}

	public static function scheduleAfterRecyclebinRemoval(array $objectIds, int $userId, int $recyclebinId): bool
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $objectIds), static fn(int $id): bool => $id > 0)));
		if ($ids === [] || $userId < 0 || $recyclebinId < 1)
		{
			return false;
		}

		try
		{
			return (int)\CAgent::AddAgent(
				self::afterRemovalExpression($ids, $userId, $recyclebinId),
				'crm', 'N', 300, existError: false,
			) > 0;
		}
		catch (Throwable)
		{
			return false;
		}
	}

	public static function cancelAfterRecyclebinRemoval(array $objectIds, int $userId, int $recyclebinId): void
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $objectIds), static fn(int $id): bool => $id > 0)));
		if ($ids !== [] && $userId >= 0 && $recyclebinId > 0)
		{
			try
			{
				\CAgent::RemoveAgent(self::afterRemovalExpression($ids, $userId, $recyclebinId), 'crm');
			}
			catch (Throwable)
			{
			}
		}
	}

	public static function run(string $ids, int $userId): string
	{
		$objectIds = array_values(array_unique(array_filter(
			array_map('intval', explode(',', $ids)),
			static fn(int $id): bool => $id > 0,
		)));
		if ($objectIds === [] || $userId < 0)
		{
			return '';
		}

		$result = (new DiskSnapshotService())->deleteObjects($objectIds, $userId);

		return $result->isSuccess() ? '' : self::expression($objectIds, $userId);
	}

	public static function runAfterRecyclebinRemoval(string $ids, int $userId, int $recyclebinId): string
	{
		$objectIds = array_values(array_unique(array_filter(
			array_map('intval', explode(',', $ids)),
			static fn(int $id): bool => $id > 0,
		)));
		if ($objectIds === [] || $userId < 0 || $recyclebinId < 1)
		{
			return '';
		}

		$expression = self::afterRemovalExpression($objectIds, $userId, $recyclebinId);
		try
		{
			if (!Loader::includeModule('recyclebin') || Recyclebin::isRecordPresent($recyclebinId))
			{
				return $expression;
			}

			return (new DiskSnapshotService())->deleteObjects($objectIds, $userId)->isSuccess()
				? ''
				: $expression;
		}
		catch (Throwable)
		{
			return $expression;
		}
	}

	private static function expression(array $objectIds, int $userId): string
	{
		return '\\' . self::class . '::run("' . implode(',', $objectIds) . '", ' . $userId . ');';
	}

	private static function physicalFileExpression(int $objectId, int $fileId): string
	{
		return '\\' . self::class . '::runPhysicalFileCleanup(' . $objectId . ', ' . $fileId . ');';
	}

	private static function afterRemovalExpression(array $objectIds, int $userId, int $recyclebinId): string
	{
		return '\\' . self::class . '::runAfterRecyclebinRemoval("' . implode(',', $objectIds) . '", '
			. $userId . ', ' . $recyclebinId . ');';
	}
}
