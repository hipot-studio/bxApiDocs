<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool;

use Bitrix\BIConnector\Internal\Integration\AiAssistant\Operation\OperationImpact;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\Argument\BuilderArgumentContract;
use Bitrix\BIConnector\Internal\Operation\Builder\Channel;
use Bitrix\BIConnector\Internal\Operation\Builder\Placement\GetPlacementOperation;
use Bitrix\Main\DI\ServiceLocator;

final class GetDashboardPlacementTool extends BaseDashboardPlacementTool
{
	public function getName(): string
	{
		return 'get_dashboard_placement';
	}

	public function getImpact(): OperationImpact
	{
		return OperationImpact::Read;
	}

	public function getDescription(): string
	{
		return 'Reads the saved groups and scopes of an accessible BI dashboard. Only visible names are returned.';
	}

	public function getInputSchema(): array
	{
		return BuilderArgumentContract::schema(BuilderArgumentContract::methodForTool($this->getName()), 'mcp');
	}

	protected function executeStructured(int $userId, ...$args): array
	{
		$available = $this->availability($userId);
		if (!$available->isSuccess())
		{
			throw $this->toMcpException(OperationRefusal::forTool($available));
		}
		$result = ServiceLocator::getInstance()->get(GetPlacementOperation::class)->execute(
			$args['dashboardId'], new Actor($userId, Channel::Mcp),
		);
		if (!$result->isSuccess())
		{
			throw $this->toMcpException(OperationRefusal::forTool($result));
		}

		return $result->getData();
	}
}
