<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\HumanResources\EventHandler;

use Bitrix\Main\Application;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Event;
use Bitrix\Vibecodeconnector\Internal\Integration\HumanResources\DepartmentNodeMapCache;

/**
 * Resets the department code map on humanresources structure changes.
 */
final class StructureEventHandler
{
	public static function onNodeAdded(Event $event): void
	{
		self::forgetNodeMap();
	}

	public static function onNodeUpdated(Event $event): void
	{
		self::forgetNodeMap();
	}

	public static function onNodeDeleted(Event $event): void
	{
		self::forgetNodeMap();
	}

	public static function onRelationAdded(Event $event): void
	{
		self::forgetNodeMap();
	}

	public static function onRelationDeleted(Event $event): void
	{
		self::forgetNodeMap();
	}

	public static function onRelationPartDeleted(Event $event): void
	{
		self::forgetNodeMap();
	}

	private static function forgetNodeMap(): void
	{
		try
		{
			(new DepartmentNodeMapCache())->forget();
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog(
				$exception,
				ExceptionHandlerLog::CAUGHT_EXCEPTION,
			);
		}
	}
}
