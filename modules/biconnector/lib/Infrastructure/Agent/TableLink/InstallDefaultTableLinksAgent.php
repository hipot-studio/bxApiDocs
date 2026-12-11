<?php

namespace Bitrix\BIConnector\Infrastructure\Agent\TableLink;

use Bitrix\BIConnector\Public\Command\TableLink\InstallDefaultTableLinksCommand;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;

/**
 * One-shot agent of an update: installs the batches of the default table links that are not installed yet.
 *
 * Registered with addIfModuleExists(), so a module removed with its data kept gets the links on its next installation.
 * The agent stays in the schedule until the links are installed. The class stays after that: the next update
 * adds a batch and registers the same agent again.
 */
final class InstallDefaultTableLinksAgent
{
	public const AGENT_NAME =
		'Bitrix\\BIConnector\\Infrastructure\\Agent\\TableLink\\InstallDefaultTableLinksAgent::run();';

	/**
	 * @param InstallDefaultTableLinksCommand|null $command The installation to run, the default one for the schedule.
	 *
	 * @return string Own name to stay in the schedule, an empty string to be removed from it.
	 */
	public static function run(?InstallDefaultTableLinksCommand $command = null): string
	{
		if (!Loader::includeModule('biconnector'))
		{
			return self::AGENT_NAME;
		}

		try
		{
			$errors = ($command ?? new InstallDefaultTableLinksCommand())->run()->getErrors();
		}
		catch (\Throwable $exception)
		{
			$errors = [new Error($exception->getMessage())];
		}

		if ($errors === [])
		{
			return '';
		}

		Logger::logErrors($errors, ['source' => InstallDefaultTableLinksCommand::LOG_SOURCE]);

		return self::AGENT_NAME;
	}
}
