<?php

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die;
}

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\AiAssistant\Service\GuardService;
use Bitrix\Main\Loader;

class AiAssistantWidget extends CBitrixComponent
{
	public function executeComponent()
	{
		if (
			!Loader::includeModule('aiassistant')
			|| !ServiceLocator::getInstance()->get(GuardService::class)->shouldShowMartaWidget()
		) {
			return false;
		}

		$this->includeComponentTemplate();
	}
}
