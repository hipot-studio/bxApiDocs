<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Grid\AiAgents\Visibility;

use Bitrix\Bizproc\Public\Feature\AiAgent\BiDashboardAgentFlag;
use Bitrix\Main\Application;

class HiddenAiAgentsRegistry
{
	/**
	 * @return array<string, AiAgentVisibility>
	 */
	private function getMap(): array
	{
		$map = [
			'bitrix_ai_day_planner'  => AiAgentVisibility::hiddenEverywhere(),
			'bitrix_booking_ai_call' => AiAgentVisibility::hiddenEverywhere(),
			'bitrix_crm_call_assessment' => AiAgentVisibility::hiddenEverywhere(),
		];
		if (!BiDashboardAgentFlag::isEnabledForPortal())
		{
			$map['bitrix_ai_bi_dashboard'] = AiAgentVisibility::hiddenEverywhere();
		}

		return $map;
	}

	/**
	 * @return list<string>
	 */
	public function getHiddenSystemCodes(?string $region = null): array
	{
		$region ??= (string)Application::getInstance()->getLicense()->getRegion();

		$hidden = [];
		foreach ($this->getMap() as $systemCode => $visibility)
		{
			if ($visibility->isHiddenFor($region))
			{
				$hidden[] = $systemCode;
			}
		}

		return $hidden;
	}
}
