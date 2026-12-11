<?php

namespace Bitrix\BIConnector\Public\Command\TableLink;

use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkError;
use Bitrix\BIConnector\Internal\Services\TableLink\DefaultTableLinksInstaller;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Installs the batches of the default table links that are not installed yet. One path for the installer and the agent
 * of the
 * update. A preset skipped for an unusual reason goes to the log with its table and reason; a table that already has
 * a link is the expected case of a repeated installation and stays in the result only.
 */
class InstallDefaultTableLinksCommand extends AbstractCommand
{
	public const LOG_SOURCE = 'install_default_table_links';

	public function __construct(
		private readonly ?DefaultTableLinksInstaller $installer = null,
	)
	{
	}

	/**
	 * @return Result Data: ['installed' => string[], 'skipped' => array<string, string>].
	 */
	protected function execute(): Result
	{
		$result = ($this->installer ?? new DefaultTableLinksInstaller())->install();
		foreach ($result->getData()['skipped'] ?? [] as $tableCode => $reason)
		{
			if ($reason === TableLinkError::ALREADY_EXISTS)
			{
				continue;
			}

			Logger::logErrors([new Error($reason, $reason)], [
				'source' => self::LOG_SOURCE,
				'tableCode' => $tableCode,
			]);
		}

		return $result;
	}
}
