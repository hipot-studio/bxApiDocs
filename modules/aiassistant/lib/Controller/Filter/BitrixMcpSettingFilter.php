<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller\Filter;

use Bitrix\AiAssistant\Config\Restriction;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

class BitrixMcpSettingFilter extends Base
{
	private const MODULE_NAME = 'aiassistant';
	private const OPTION_NAME = 'enable_bitrix_internal_mcp_server';
	private const DEFAULT_VALUE = 'N';
	private const ENABLED_VALUE = 'Y';

	public function onBeforeAction(Event $event): ?EventResult
	{
		if (!Restriction::getInstance()->isAvailable() || $this->isBitrixMCPEnabledByAdmin() === false)
		{
			$this->addError(new Error(
				Loc::getMessage('AIASSISTANT_BITRIX_MCP_DISABLED_BY_ADMIN_ERROR'),
				404,
			));

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		return null;
	}

	private function isBitrixMCPEnabledByAdmin(): bool
	{
		return Option::get(self::MODULE_NAME, self::OPTION_NAME, self::DEFAULT_VALUE) === self::ENABLED_VALUE;
	}
}
