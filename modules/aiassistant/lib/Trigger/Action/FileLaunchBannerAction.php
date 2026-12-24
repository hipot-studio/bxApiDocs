<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

Loc::loadMessages(__FILE__);

final class FileLaunchBannerAction extends BaseAction
{
	private const MESSAGE = 'AIASSISTANT_FILE_LAUNCH_BANNER_MESSAGE';

	public static function getCode(): string
	{
		return 'aiassistant.file-launch-banner';
	}

	public function getMessage(?string $entityId = null): string
	{
		$copilotName = Loader::includeModule('ui')
			? (new CopilotNameService())->getCopilotName()
			: '';

		return Loc::getMessage(self::MESSAGE, ['#COPILOT_NAME#' => $copilotName]) ?? '';
	}

	public function isDirectExecutionAllowed(): bool
	{
		return false;
	}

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
}
