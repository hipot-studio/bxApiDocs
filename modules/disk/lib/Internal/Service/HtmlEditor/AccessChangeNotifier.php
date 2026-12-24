<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\HtmlEditor;

use Bitrix\Disk\Driver;
use Bitrix\Disk\Realtime\HtmlEditorAccessChangeListener;
use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Throwable;

final class AccessChangeNotifier
{
	public const EVENT_NAME = 'onHtmlEditorAccessChanged';

	/** @var array<int, int> */
	private static array $pendingObjectIds = [];
	private static bool $listenerRegistered = false;

	public static function schedule(int $objectId): void
	{
		if ($objectId <= 0)
		{
			return;
		}

		$needsJob = self::$pendingObjectIds === [];
		self::$pendingObjectIds[$objectId] = $objectId;
		if ($needsJob)
		{
			Application::getInstance()->addBackgroundJob(static function (): void {
				$objectIds = self::$pendingObjectIds;
				self::$pendingObjectIds = [];
				self::notify($objectIds);
			});
		}
	}

	/** @param int[] $objectIds */
	public static function notify(array $objectIds): void
	{
		$objectIds = array_values(array_unique(array_filter(
			$objectIds,
			static fn(int $id): bool => $id > 0,
		)));
		if ($objectIds === [])
		{
			return;
		}

		try
		{
			if (!self::$listenerRegistered)
			{
				EventManager::getInstance()->addEventHandler(
					Driver::INTERNAL_MODULE_ID,
					self::EVENT_NAME,
					[HtmlEditorAccessChangeListener::class, 'onAccessChanged'],
				);
				self::$listenerRegistered = true;
			}

			(new Event(Driver::INTERNAL_MODULE_ID, self::EVENT_NAME, ['objectIds' => $objectIds]))->send();
		}
		catch (Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}
}
