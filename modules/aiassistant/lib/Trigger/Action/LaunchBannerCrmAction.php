<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class LaunchBannerCrmAction extends LaunchBannerBaseAction
{
	public static function getCode(): string
	{
		return 'aiassistant.launch-banner-crm';
	}

	protected function getMessageKey(): string
	{
		return 'AIASSISTANT_LAUNCH_BANNER_CRM_MESSAGE';
	}

	protected function getSuggestMessageKeys(): array
	{
		return [
			'AIASSISTANT_LAUNCH_BANNER_CRM_SUGGEST_SETUP',
			'AIASSISTANT_LAUNCH_BANNER_CRM_SUGGEST_FUNNEL',
			'AIASSISTANT_LAUNCH_BANNER_CRM_SUGGEST_FIELDS',
		];
	}
}
