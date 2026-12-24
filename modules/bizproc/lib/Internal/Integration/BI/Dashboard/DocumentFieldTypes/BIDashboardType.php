<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\BI\Dashboard\DocumentFieldTypes;

use Bitrix\Bizproc\BaseType\IntType;
use Bitrix\Bizproc\Public\Feature\AiAgent\BiDashboardAgentFlag;
use Bitrix\Main\Localization\Loc;

class BIDashboardType extends IntType
{
	public static function getName(): string
	{
		return (string)Loc::getMessage('BIZPROC_INTERNAL_INTEGRATION_BI_DASHBOARD_NAME');
	}

	public static function getType(): string
	{
		return 'bi_dashboard';
	}

	public static function isTypeAvailable(): bool
	{
		return BiDashboardAgentFlag::isEnabledForPortal()
			&& isModuleInstalled('biconnector')
		;
	}
}
