<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class LaunchBannerTasksAction extends LaunchBannerBaseAction
{
	public static function getCode(): string
	{
		return 'aiassistant.launch-banner-tasks';
	}

	protected function getMessageKey(): string
	{
		return 'AIASSISTANT_LAUNCH_BANNER_TASKS_MESSAGE';
	}

	protected function getSuggestMessageKeys(): array
	{
		return [
			'AIASSISTANT_LAUNCH_BANNER_TASKS_SUGGEST_CREATE',
			'AIASSISTANT_LAUNCH_BANNER_TASKS_SUGGEST_PRIORITIZE',
			'AIASSISTANT_LAUNCH_BANNER_TASKS_SUGGEST_URGENT',
		];
	}
}
