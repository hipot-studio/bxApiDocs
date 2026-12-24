<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\Timeman;

use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\Main\DI\ServiceLocator;

class WorkTime
{
	public static function onAfterTmDayStart($params): void
	{
		ServiceLocator::getInstance()->get(AiBot::class)->notifyAboutPlans($params['USER_ID']);
	}
}