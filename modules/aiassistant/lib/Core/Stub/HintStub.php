<?php

namespace Bitrix\AiAssistant\Core\Stub;

use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Pull\Event;

class HintStub
{
	public function __construct()
	{
	}

	public function init(): array
	{
		// check current state, if state has active hint, restore and return

		return [
			'botId' => $this->getAiBotService()->getBotId(),
			'hint' => null,
		];
	}

	public function showHint(HintDto $dto): void
	{
		Event::add($dto->userId, [
			'module_id' => 'aiassistant',
			'command' => 'updateContext',
			'params' => json_decode(json_encode($dto),true),
		]);
	}


	public function onHintHandler(HintDto $dto): void
	{
		//
	}

	protected function getAiBotService(): AiBot
	{
		return ServiceLocator::getInstance()->get(AiBot::class);
	}
}
