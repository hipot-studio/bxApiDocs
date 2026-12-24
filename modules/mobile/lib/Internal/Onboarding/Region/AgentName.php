<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Onboarding\Region;

use Bitrix\Main\Loader;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

/**
 * The name of the agent in the onboarding pushes: its new name when the portal renamed it, the brand otherwise.
 */
final class AgentName
{
	private const DEFAULT_NAME = 'CoPilot';

	public static function get(): string
	{
		if (!Loader::includeModule('ui') || !class_exists(CopilotNameService::class))
		{
			return self::DEFAULT_NAME;
		}

		$copilotNameService = new CopilotNameService();

		// @phpstan-ignore function.alreadyNarrowedType (an older ui has no short agent name)
		return method_exists($copilotNameService, 'getAgentShortName')
			? $copilotNameService->getAgentShortName()
			: $copilotNameService->getCopilotName()
		;
	}
}
