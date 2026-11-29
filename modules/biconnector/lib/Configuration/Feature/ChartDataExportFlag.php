<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Configuration\Feature;

use Bitrix\BIConnector\Access\Update\ChartDataExportTablePermissionGrantAgent;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Error;
use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The rollout switch of the initial export right of the table groups. Off by default.
 *
 * Superset of an earlier version already asks the export right of the table groups, but it does not
 * apply the export policy of the chart files. The right is therefore handed out only after every
 * Superset instance runs the version with that policy, and this flag marks that moment.
 *
 * Enabling the flag with Feature::enable() grants the right at once. An enable that does not reach
 * onEnable(), for example an allow rule, is picked up by ChartDataExportTablePermissionGrantAgent.
 * Disabling the flag does not revoke a granted right: the grant runs once per portal.
 */
final class ChartDataExportFlag extends AbstractFlag
{
	protected function onEnable(): void
	{
		// The flag is already stored when the hook runs, so a failure must not reach the caller of enable():
		// it is logged and left to the agent, which retries the grant until it succeeds.
		try
		{
			ChartDataExportTablePermissionGrantAgent::grant();
		}
		catch (\Throwable $exception)
		{
			Logger::logErrors(
				[new Error($exception->getMessage(), 'TABLE_EXPORT_GRANT_FAILED')],
				['source' => 'chart_data_export_table_grant'],
			);
		}
	}
}
