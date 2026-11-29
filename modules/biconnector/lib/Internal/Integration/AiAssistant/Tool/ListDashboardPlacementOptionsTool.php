<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool;

use Bitrix\BIConnector\Internal\Integration\AiAssistant\Operation\OperationImpact;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\Argument\BuilderArgumentContract;
use Bitrix\BIConnector\Internal\Operation\Builder\Channel;
use Bitrix\BIConnector\Internal\Operation\Builder\Placement\GetPlacementOptionsOperation;
use Bitrix\Main\DI\ServiceLocator;

final class ListDashboardPlacementOptionsTool extends BaseDashboardPlacementTool
{
	public function getName(): string
	{
		return 'list_dashboard_placement_options';
	}

	public function getImpact(): OperationImpact
	{
		return OperationImpact::Read;
	}

	public function getDescription(): string
	{
		return 'Lists allowed dashboard placement choices for the report form or a specific group context.';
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
		$result = ServiceLocator::getInstance()->get(GetPlacementOptionsOperation::class)->execute(
			$args['dashboardId'], new Actor($userId, Channel::Mcp), $args['contextGroupId'] ?? null,
		);
		if (!$result->isSuccess())
		{
			throw $this->toMcpException(OperationRefusal::forTool($result));
		}

		return $result->getData();
	}
}
