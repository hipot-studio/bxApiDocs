<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Dto;

use Bitrix\AiAssistant\Trigger\Enum\ModulesEnum;


class ModuleTriggerDto
{
	public function __construct(
		public readonly ModulesEnum $module = ModulesEnum::ALL,
		public readonly string $url = '',
	)
	{
	}
}
