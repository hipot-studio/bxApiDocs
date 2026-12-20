<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Ui\EventHandler;

use Bitrix\Main\Application;

final class CopilotAgentNameChangedHandler
{
	public static function handle(): void
	{
		$application = Application::getInstance();
		$application->getTaggedCache()->clearByTag('bitrix24_left_menu');
		$application->getManagedCache()->cleanDir('menu');
		\CBitrixComponent::clearComponentCache('bitrix:menu');
	}
}
