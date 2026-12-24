<?php

namespace Bitrix\AiAssistant\Widget\BackgroundAgent;

use Bitrix\AiAssistant\Widget\Repository\HintWidgetRepository;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;

final class ClearExpiredHintsBackgroundAgent
{
	public static function run(): string
	{
		$hintRepository = ServiceLocator::getInstance()->get(HintWidgetRepository::class);
		$hintRepository->clearExpiredBefore(new DateTime());

		return self::getAgentName();
	}

	private static function getAgentName(): string
	{
		return '\\Bitrix\\AiAssistant\\Widget\\BackgroundAgent\\ClearExpiredHintsBackgroundAgent::run();';
	}
}
