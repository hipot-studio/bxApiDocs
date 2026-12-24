<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Core\Dto\HintButton;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

abstract class LaunchBannerBaseAction extends CopilotBaseAction
{
	abstract protected function getMessageKey(): string;

	/**
	 * @return string[]
	 */
	abstract protected function getSuggestMessageKeys(): array;

	protected function shouldRunAction(TriggerInitDto $triggerInitDto): bool
	{
		return false;
	}

	protected function runAction(int $userId, int $progressId): bool
	{
		return false;
	}

	protected function needCompleteAfterRun(): bool
	{
		return false;
	}

	public function getMessage(?string $entityId = null): string
	{
		return (string)Loc::getMessage(
			$this->getMessageKey(),
			['#COPILOT_NAME#' => $this->getCopilotName()],
		);
	}

	/**
	 * @return HintButton[]
	 */
	public function getInitialButtons(int $userId, ?string $entityId, int $chatId = 0): array
	{
		return $this->createButtons(
			$this->getSuggestMessageKeys(),
			style: ButtonStyle::AiAssistant,
		);
	}

	private function getCopilotName(): string
	{
		if (!Loader::includeModule('ui'))
		{
			return '';
		}

		return (new CopilotNameService())->getCopilotName();
	}
}
