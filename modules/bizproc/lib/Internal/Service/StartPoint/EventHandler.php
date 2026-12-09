<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\StartPoint;

use Bitrix\Main\Diag\LoggerFactory;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Drops the directory of the trigger codes when a module is installed, removed or updated: a module that became
 * (un)available, or an update that brought new triggers, has to be classified anew. The record is dropped whole,
 * whatever the event hands over - the id of a module, the list of the updated ones or nothing at all.
 *
 * Never throws: the directory is derived data, and its reset must not break the installation of a module or
 * the update of the portal that the event is only a part of.
 */
final class EventHandler
{
	private const LOGGER_ID = 'bizproc.start_point.trigger_code_directory';

	/**
	 * main:OnAfterRegisterModule, main:OnAfterUnRegisterModule, main:OnModuleUpdate.
	 */
	public static function onModuleChanged(mixed ...$args): void
	{
		try
		{
			TriggerCodeDirectory::invalidate();
		}
		catch (Throwable $error)
		{
			self::warn('Bizproc: the directory of the trigger codes of the start points was not reset', [
				'error' => $error->getMessage(),
				'errorClass' => get_class($error),
			]);
		}
	}

	private static function warn(string $message, array $context): void
	{
		try
		{
			((new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger())->warning($message, $context);
		}
		catch (Throwable)
		{
			// a broken log must not turn a stale directory into a failed installation of a module
		}
	}
}
