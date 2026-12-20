<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\EventHandler\ImplementationSection;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\BuyPlanStep;
use Bitrix\Intranet\Internal\Service\ImplementationSection\StepCompletionService;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;

class PaidPlanSelectedHandler
{
	public static function handle(Event $event): void
	{
		(new self())->process((string)$event->getParameter('licenseType'));
	}

	public function process(string $licenseType): void
	{
		if ($licenseType === '' || !Loader::includeModule('bitrix24') || !\CBitrix24::isLicensePaid($licenseType))
		{
			return;
		}

		(new StepCompletionService())->complete(new BuyPlanStep());

		EventManager::getInstance()->unRegisterEventHandler(
			'intranet',
			'onLicenseHasChanged',
			'intranet',
			self::class,
			'handle',
		);
	}
}
