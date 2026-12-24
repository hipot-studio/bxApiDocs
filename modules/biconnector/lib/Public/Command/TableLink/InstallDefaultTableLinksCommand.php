<?php

namespace Bitrix\BIConnector\Public\Command\TableLink;

use Bitrix\BIConnector\Access\Table\PermissionCacheResetNotifier;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkError;
use Bitrix\BIConnector\Internal\Services\TableLink\DefaultTableLinksInstaller;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Installs the batches of the default table links that are not installed yet. One path for the installer, the start of
 * Superset and the agent of the update.
 *
 * The links are written whatever the flag of the links, so they stand before it is turned on. The links that already
 * stand are never checked or removed. A preset skipped for an unusual reason goes to the log with the table and the
 * reason; a table that already has a link is the expected case of a repeated installation and stays in the result only.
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
	 * @return Result Data: ['installed' => string[], 'skipped' => array<string, string>] - the skipped presets with the
	 *     code of the reason.
	 */
	protected function execute(): Result
	{
		$isChanged = true;
		try
		{
			$result = ($this->installer ?? new DefaultTableLinksInstaller())->install();
			$isChanged = ($result->getData()['installed'] ?? []) !== [];
		}
		finally
		{
			if ($isChanged)
			{
				self::requestCacheReset();
			}
		}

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

	/**
	 * The installer asks for the reset of the rights cache itself, but the notifier answers once a hit, and the first
	 * request of the hit may come before the links of this run are written. Asked once more after the last write, the
	 * reset cannot reach the consumers before the links do.
	 */
	private static function requestCacheReset(): void
	{
		if (Feature::isTablePermissionsEnabled())
		{
			PermissionCacheResetNotifier::notifyChanged(force: true);
		}
	}
}
