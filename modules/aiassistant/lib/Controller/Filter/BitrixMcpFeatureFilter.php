<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller\Filter;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;

class BitrixMcpFeatureFilter extends Base
{
	public function onBeforeAction(Event $event): ?EventResult
	{
		if (Feature::getInstance()->isBitrixMCPDisabled())
		{
			$this->addError(new Error(
				'Not found',
				404,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		return null;
	}
}
