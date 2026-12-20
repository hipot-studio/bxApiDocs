<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Ui;

use Bitrix\Main\Loader;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

final class CopilotService
{
	public static function getCopilotName(): string
	{
		return self::getName('getCopilotName');
	}

	public static function getAgentName(): string
	{
		return self::getName('getAgentName');
	}

	private static function getName(string $method): string
	{
		if (!Loader::includeModule('ui') || !class_exists(CopilotNameService::class))
		{
			return '';
		}

		$getName = [new CopilotNameService(), $method];

		return is_callable($getName) ? $getName() : '';
	}
}
