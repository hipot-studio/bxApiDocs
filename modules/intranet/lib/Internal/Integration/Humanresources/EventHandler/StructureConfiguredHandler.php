<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Humanresources\EventHandler;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\ConfigureStructureStep;
use Bitrix\Intranet\Internal\Service\ImplementationSection\StepCompletionService;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;

class StructureConfiguredHandler
{
	public static function handle(Event $event): void
	{
		(new self())->process();
	}

	public function process(): void
	{
		(new StepCompletionService())->complete(new ConfigureStructureStep());

		EventManager::getInstance()->unRegisterEventHandler(
			'humanresources',
			'OnNodeAdded',
			'intranet',
			self::class,
			'handle',
		);
	}
}
