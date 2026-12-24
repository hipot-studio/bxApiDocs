<?php

declare(strict_types=1);

namespace Bitrix\Disk\Realtime;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\HtmlViewerPolicy;
use Bitrix\Disk\Realtime\Tags\ObjectTag;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\Pull;
use CPullChannel;

final class HtmlEditorAccessChangeListener
{
	private const TAG_BATCH_SIZE = 100;

	public static function onAccessChanged(Event $event): void
	{
		if (!Loader::includeModule('pull'))
		{
			return;
		}

		$files = array_filter(self::loadRealFiles($event->getParameter('objectIds')), HtmlViewerPolicy::isViewable(...));
		if ($files === [])
		{
			return;
		}

		$fileIdsByTag = [];
		foreach ($files as $file)
		{
			$fileId = (int)$file->getId();
			$fileIdsByTag[(new ObjectTag($fileId))->getName()] = $fileId;
		}

		$fileIdsByUser = [];
		foreach (array_chunk($fileIdsByTag, self::TAG_BATCH_SIZE, true) as $batch)
		{
			$watches = Pull\Model\WatchTable::query()
				->setSelect(['USER_ID', 'TAG'])
				->whereIn('TAG', array_keys($batch))
				->where('USER_ID', '>', 0)
				->exec()
			;
			while ($watch = $watches->fetch())
			{
				$fileId = $batch[$watch['TAG']] ?? null;
				if ($fileId !== null)
				{
					$fileIdsByUser[(int)$watch['USER_ID']][$fileId] = $fileId;
				}
			}
		}

		$channels = CPullChannel::getMany(array_keys($fileIdsByUser));
		foreach (array_keys($channels) as $userId)
		{
			$fileIds = $fileIdsByUser[$userId];
			sort($fileIds, SORT_NUMERIC);
			Pull\Event::add($userId, [
				'module_id' => Driver::INTERNAL_MODULE_ID,
				'command' => 'htmlEditorAccessChanged',
				'params' => ['fileIds' => $fileIds],
			]);
		}
	}

	/**
	 * @param int[] $objectIds
	 * @return File[]
	 */
	private static function loadRealFiles(array $objectIds): array
	{
		$files = [];
		$originalIds = [];
		foreach (File::loadBatchById($objectIds) as $file)
		{
			if ($file->isLink())
			{
				$originalId = (int)$file->getRealObjectId();
				$originalIds[$originalId] = $originalId;
			}
			else
			{
				$files[(int)$file->getId()] = $file;
			}
		}

		foreach (File::loadBatchById(array_values(array_diff_key($originalIds, $files))) as $file)
		{
			if (!$file->isLink())
			{
				$files[(int)$file->getId()] = $file;
			}
		}

		return $files;
	}
}
