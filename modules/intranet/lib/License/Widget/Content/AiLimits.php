<?php

declare(strict_types=1);

namespace Bitrix\Intranet\License\Widget\Content;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsWidgetProvider;

final class AiLimits extends BaseContent
{
	public function getName(): string
	{
		return 'aiLimits';
	}

	public function getConfiguration(): array
	{
		if (!Loader::includeModule('vibecodeconnector'))
		{
			return [];
		}

		return ServiceLocator::getInstance()->get(AiLimitsWidgetProvider::class)->company()?->toArray() ?? [];
	}
}
