<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\HintButton;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\Main\Localization\Loc;

abstract class CopilotBaseAction extends BaseAction
{
	protected function createButtons(
		array $buttonConfigs,
		?string $command = null,
		?array $commandData = null,
		ButtonStyle $style = ButtonStyle::Base,
	): array
	{
		if (!Feature::getInstance()->isSuggestsEnabled())
		{
			return [];
		}

		$buttons = [];
		foreach ($buttonConfigs as $type => $messageKey)
		{
			$title = Loc::getMessage($messageKey) ?? '';

			$buttonData = [
				'title' => $title,
				'text' => $title,
				'style' => $style,
				'keepActive' => false,
			];

			if ($command !== null)
			{
				$buttonData['command'] = $command;
				$buttonData['keepActive'] = true;
			}

			if ($commandData !== null)
			{
				$buttonData['commandData'] = array_merge(
					$commandData,
					['type' => $type],
				);
			}

			$buttons[] = new HintButton(...$buttonData);
		}

		return $buttons;
	}
}
