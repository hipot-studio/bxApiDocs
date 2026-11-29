<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool;

use Bitrix\BIConnector\Internal\Feature\FlagGate;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\Channel;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\BIConnector\Internal\Operation\Builder\RestAvailability;
use Bitrix\Main\Result;

abstract class BaseDashboardPlacementTool extends BaseBiTool
{
	public function canList(int $userId): bool
	{
		return $this->availability($userId)->isSuccess();
	}

	public function canRun(int $userId): bool
	{
		return $this->canList($userId);
	}

	protected function availability(int $userId): Result
	{
		$gate = new FlagGate();
		if ($userId <= 0
			|| !$gate->isEnabled(FlagGate::BUILDER_MCP_OPERATIONS, $userId))
		{
			return Refusal::error(FailureCode::FeatureDisabled, 'Dashboard placement is not enabled.');
		}
		if (!parent::canList($userId))
		{
			return Refusal::error(FailureCode::FeatureDisabled, 'BI tools are not available on this portal.');
		}

		return (new RestAvailability())->check(new Actor($userId, Channel::Mcp));
	}
}
