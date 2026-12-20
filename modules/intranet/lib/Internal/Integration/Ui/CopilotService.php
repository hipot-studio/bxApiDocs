<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Ui;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Ui\Public\Services\Copilot\CopilotAgentNameFallback;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

class CopilotService
{
	public static function getName(): string
	{
		if (
			Loader::includeModule('ui')
			&& class_exists(CopilotNameService::class)
		)
		{
			return (new CopilotNameService())->getCopilotName();
		}

		return Application::getInstance()->getLicense()->isCis() ? 'BitrixGPT' : 'CoPilot';
	}

	public static function getAgentName(): string
	{
		if (Loader::includeModule('ui'))
		{
			if (method_exists(CopilotNameService::class, 'getAgentShortName'))
			{
				return (new CopilotNameService())->getAgentShortName();
			}

			if (class_exists(CopilotAgentNameFallback::class))
			{
				$region = Application::getInstance()->getLicense()->getRegion() ?? 'en';

				return CopilotAgentNameFallback::getAgentShortName($region);
			}
		}

		return self::getName();
	}

	public static function shouldShowInLeftMenu(): bool
	{
		return Application::getInstance()->getLicense()->getRegion() !== 'cn';
	}
}
