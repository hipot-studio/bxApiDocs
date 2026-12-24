<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger;

use Bitrix\AiAssistant\Trigger\Dto\TriggerRegistration;
use Bitrix\AiAssistant\Trigger\Service\TriggerManagerService;
use Bitrix\Main\DI\ServiceLocator;

final class TriggerRegistry
{
	public static function register(TriggerRegistration $registration): void
	{
		ServiceLocator::getInstance()
			->get(TriggerManagerService::class)
			->register($registration->toRegisterDto());
	}
}
