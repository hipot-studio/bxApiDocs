<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Configuration\Feature;

use Bitrix\BIConnector\Access\Update\SourcePermissionsMigration;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The rollout switch of the external source permission axis.
 *
 * Off by default for the same reason as TablePermissionsFlag: the tariff half alone would switch the
 * axis on the day the code arrives. The flag is asked through Configuration\Feature only.
 */
final class SourcePermissionsFlag extends AbstractFlag
{
	/**
	 * The sources created while the axis was off are carried over when it is switched on again.
	 */
	protected function onEnable(): void
	{
		$result = SourcePermissionsMigration::grantPendingSources();
		if (!$result->isSuccess())
		{
			Logger::logErrors($result->getErrors(), ['source' => 'source_permissions_migration']);
		}
	}
}
