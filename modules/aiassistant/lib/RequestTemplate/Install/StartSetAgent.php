<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Install;

use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateTable;
use Bitrix\Main\Application;

/**
 * Inserts the start set on a portal that got the catalog by an update. The updater only registers
 * this agent: it runs before the files of the update are copied, so the set is not on disk yet.
 *
 * Removes itself after a successful insert only; otherwise the reason goes to the log and the agent
 * runs again. A retry is safe, the installer skips what is already there.
 */
final class StartSetAgent
{
	/** No leading backslash: the agent renews itself by this very string. */
	public const AGENT_CALL = self::class . '::run();';

	/**
	 * @param StartSetInstaller|null $installer only for the tests; the agent is called without arguments
	 * @return string An empty string once the set is in, the own call to run again otherwise.
	 */
	public static function run(?StartSetInstaller $installer = null): string
	{
		try
		{
			if (!Application::getConnection()->isTableExists(RequestTemplateTable::getTableName()))
			{
				self::log('the table ' . RequestTemplateTable::getTableName() . ' is missing');

				return self::AGENT_CALL;
			}

			$result = ($installer ?? new StartSetInstaller())->install();
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return self::AGENT_CALL;
		}

		if (!$result->isSuccess())
		{
			self::log(implode('; ', $result->getErrorMessages()));

			return self::AGENT_CALL;
		}

		return '';
	}

	private static function log(string $reason): void
	{
		AddMessage2Log('aiassistant: the start set of request templates was not installed: ' . $reason, 'aiassistant');
	}
}
