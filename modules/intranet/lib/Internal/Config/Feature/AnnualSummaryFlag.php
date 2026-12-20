<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Config\Feature;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\ModuleManager;

final class AnnualSummaryFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return ModuleManager::isModuleInstalled('bitrix24')
			&& in_array(Application::getInstance()->getLicense()->getRegion(), ['ru', 'by'], true)
		;
	}
}
