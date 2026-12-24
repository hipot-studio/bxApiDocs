<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Audit;

use Bitrix\Disk\Internal\Enum\DockedUpload\ItemStatus;
use Bitrix\Disk\Internal\Enum\DockedUpload\ItemType;
use Bitrix\Disk\Internal\Model\DockedUploadItemTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Internals\VersionTable;
use Bitrix\Main\Application;

final class AuditUploadQueueSummaryReader
{
	private const BATCH_SIZE = 500;

	/** @return array{committedFileCount: int, totalSizeBytes: int, sizeIncomplete: bool} */
	public function read(int $queueId): array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			return $this->readSummary($queueId);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function readSummary(int $queueId): array
	{
		$count = 0;
		$total = 0;
		$sizeIncomplete = false;
		$lastId = 0;

		do
		{
			$items = DockedUploadItemTable::getList([
				'select' => ['ID', 'DISK_OBJECT_ID', 'TARGET_FILE_ID', 'INTENT_TOKEN'],
				'filter' => [
					'=QUEUE_ID' => $queueId,
					'=ITEM_TYPE' => ItemType::File->value,
					'=STATUS' => ItemStatus::Committed->value,
					'>ID' => $lastId,
				],
				'order' => ['ID' => 'ASC'],
				'limit' => self::BATCH_SIZE,
			])->fetchAll();

			$objectIds = [];
			$versionTokens = [];
			foreach ($items as $item)
			{
				if ((int)$item['TARGET_FILE_ID'] > 0)
				{
					if ($item['INTENT_TOKEN'] !== null && $item['INTENT_TOKEN'] !== '')
					{
						$versionTokens[] = $item['INTENT_TOKEN'];
					}
				}
				elseif ((int)$item['DISK_OBJECT_ID'] > 0)
				{
					$objectIds[] = (int)$item['DISK_OBJECT_ID'];
				}
			}

			$objectSizes = $this->getObjectSizes($objectIds);
			$versionSizes = $this->getVersionSizes($versionTokens);
			foreach ($items as $item)
			{
				$size = (int)$item['TARGET_FILE_ID'] > 0
					? ($versionSizes[$item['INTENT_TOKEN']] ?? null)
					: ($objectSizes[$item['DISK_OBJECT_ID']] ?? null)
				;
				if ($size === null)
				{
					$sizeIncomplete = true;
				}
				else
				{
					$total += (int)$size;
				}

				$lastId = (int)$item['ID'];
			}
			$count += count($items);
		}
		while (count($items) === self::BATCH_SIZE);

		return [
			'committedFileCount' => $count,
			'totalSizeBytes' => $total,
			'sizeIncomplete' => $sizeIncomplete,
		];
	}

	private function getObjectSizes(array $objectIds): array
	{
		if ($objectIds === [])
		{
			return [];
		}

		$objects = ObjectTable::getList([
			'select' => ['ID', 'SIZE'],
			'filter' => ['@ID' => array_unique($objectIds)],
		])->fetchAll();

		return array_column($objects, 'SIZE', 'ID');
	}

	private function getVersionSizes(array $versionTokens): array
	{
		if ($versionTokens === [])
		{
			return [];
		}

		$versions = VersionTable::getList([
			'select' => ['UPLOAD_INTENT_TOKEN', 'SIZE'],
			'filter' => ['@UPLOAD_INTENT_TOKEN' => array_unique($versionTokens)],
		])->fetchAll();

		return array_column($versions, 'SIZE', 'UPLOAD_INTENT_TOKEN');
	}
}
