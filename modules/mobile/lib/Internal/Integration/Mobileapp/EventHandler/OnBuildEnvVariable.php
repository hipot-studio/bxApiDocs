<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Integration\Mobileapp\EventHandler;

use Bitrix\Intranet\Enum\UserRole;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

final class OnBuildEnvVariable
{
	public static function handle(): EventResult
	{
		$values = [
			'isGuest' => self::isGuest(),
		];

		if (Loader::includeModule('ui') && class_exists(CopilotNameService::class))
		{
			$copilotNameService = new CopilotNameService();
			$values['aiName'] = $copilotNameService->getCopilotName();
			$values['aiAgentName'] = $copilotNameService->getAgentName();
			$values['isAiAgentRenamed'] = self::isAgentRenamed($copilotNameService);
			$values['aiAgentShortName'] = self::getAgentShortName($copilotNameService);
		}

		return new EventResult(
			EventResult::SUCCESS,
			$values,
			'mobile',
		);
	}

	/** An older ui has no agent renaming: the agent then keeps the brand name. */
	private static function isAgentRenamed(CopilotNameService $copilotNameService): bool
	{
		// @phpstan-ignore function.alreadyNarrowedType (an older ui has no renaming method)
		return method_exists($copilotNameService, 'isAgentRenamed') && $copilotNameService->isAgentRenamed();
	}

	private static function getAgentShortName(CopilotNameService $copilotNameService): string
	{
		// @phpstan-ignore function.alreadyNarrowedType (an older ui has no short agent name)
		return method_exists($copilotNameService, 'getAgentShortName')
			? $copilotNameService->getAgentShortName()
			: $copilotNameService->getCopilotName()
		;
	}

	private static function isGuest(): bool
	{
		global $USER;

		return (isset($USER) && $USER->GetParam('EXTERNAL_AUTH_ID') === UserRole::IM_GUEST->value);
	}
}
