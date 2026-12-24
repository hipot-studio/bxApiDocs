<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\EventHandlers\SyncConflict;

use Bitrix\Disk\Internal\Repository\SyncConflictCopyRepository;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Main\Event;

/**
 * Takes the links of sync conflict copies away with the copy or the original deleted for good.
 * Runs whatever the state of the feature flag: links must not outlive the files.
 */
final class ConflictCopyCleanupHandler
{
	/**
	 * Handler of disk:onAfterDeleteFile, the first parameter is the id of the file.
	 */
	public static function onAfterDeleteFile(Event $event): void
	{
		$fileId = (int)($event->getParameters()[0] ?? 0);
		if ($fileId <= 0)
		{
			return;
		}

		try
		{
			(new SyncConflictCopyRepository())->deleteByObjectId($fileId);
		}
		catch (\Throwable $exception)
		{
			LoggerFactory::create('sync_conflict')->error(
				'Sync conflict copy links of the file {fileId} were not dropped: {message}',
				['fileId' => $fileId, 'message' => $exception->getMessage()],
			);
		}
	}
}
