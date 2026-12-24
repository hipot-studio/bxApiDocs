<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant;

use Bitrix\AiAssistant\Service\GuardService;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Im\V2\Integration\AiAssistant\AiAssistantService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

/**
 * Single source of truth for whether the BitrixGPT chat widget should be wired into the
 * BI dashboard detail page. Used by the dashboard_detail header/footer templates and the
 * detail component template instead of duplicating the gate inline.
 */
final class BitrixGptChat
{
	private const DETAIL_PAGE_DIR = '/bi/dashboard/detail/';

	public static function isAvailableOnCurrentPage(): bool
	{
		return \CSite::InDir(self::DETAIL_PAGE_DIR) && self::isChatAvailable();
	}

	public static function isAvailable(): bool
	{
		return Feature::isBitrixGptBiConstructorEnabled() && self::isAgentAvailable();
	}

	public static function isChatAvailable(): bool
	{
		if (!self::isAvailable() || !CopilotChat::isActive())
		{
			return false;
		}

		if (!method_exists(GuardService::class, 'canUseMarta'))
		{
			return true;
		}

		$guard = ServiceLocator::getInstance()->get(GuardService::class);

		return $guard->canUseMarta((int)CurrentUser::get()->getId());
	}

	public static function isAgentAvailable(): bool
	{
		if (!Feature::isAiAvailable())
		{
			return false;
		}

		if (!Loader::includeModule('aiassistant') || !Loader::includeModule('im'))
		{
			return false;
		}

		$service = ServiceLocator::getInstance()->get(AiAssistantService::class);
		if (!$service instanceof AiAssistantService)
		{
			return false;
		}

		return $service->isBitrixGptV2Available('bitrixgpt_v2_available')
			&& $service->getBotId() > 0;
	}

	/**
	 * Display name of the personal agent, owned by the ui module (region-aware: "BitrixGPT Agent" in CIS
	 * zones, "CoPilot Agent" in the west). Empty without ui: the module keeps no name of its own.
	 */
	public static function getName(): string
	{
		if (!Loader::includeModule('ui'))
		{
			return '';
		}

		$service = new CopilotNameService();

		// ui before 26.900.0 has no getAgentName; getCopilotName exists in every ui version
		return method_exists($service, 'getAgentName')
			? $service->getAgentName()
			: $service->getCopilotName();
	}

	/**
	 * The renamed agent name is not declined by a placeholder: phrases with it in an oblique case
	 * have their own whole-phrase variants.
	 */
	public static function isAgentRenamed(): bool
	{
		if (!Loader::includeModule('ui'))
		{
			return false;
		}

		$service = new CopilotNameService();

		return method_exists($service, 'isAgentRenamed') && $service->isAgentRenamed();
	}
}
