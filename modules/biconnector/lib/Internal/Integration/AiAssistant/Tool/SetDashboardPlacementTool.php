<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\Tool;

use Bitrix\BIConnector\Internal\Integration\AiAssistant\Operation\OperationImpact;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\Argument\BuilderArgumentContract;
use Bitrix\BIConnector\Internal\Operation\Builder\Channel;
use Bitrix\BIConnector\Internal\Operation\Builder\Placement\SetPlacementOperation;
use Bitrix\BIConnector\Internal\Operation\Builder\Placement\PlacementCommand;
use Bitrix\Main\DI\ServiceLocator;

final class SetDashboardPlacementTool extends BaseDashboardPlacementTool
{
	public function getName(): string
	{
		return 'set_dashboard_placement';
	}

	public function getImpact(): OperationImpact
	{
		return OperationImpact::Modify;
	}

	public function getDescription(): string
	{
		return 'Changes BI dashboard groups and scopes after an explicit preview and confirmation.';
	}

	public function getInputSchema(): array
	{
		$schema = BuilderArgumentContract::schema(BuilderArgumentContract::methodForTool($this->getName()), 'mcp');
		$confirm = ['type' => 'boolean', 'description' => 'Apply only after explicit user approval of the preview.'];
		$schema['properties']['confirm'] = $confirm;
		foreach ($schema['anyOf'] as &$branch)
		{
			$branch['properties']['confirm'] = $confirm;
		}
		unset($branch);

		return $schema;
	}

	protected function executeStructured(int $userId, ...$args): array
	{
		$available = $this->availability($userId);
		if (!$available->isSuccess())
		{
			throw $this->toMcpException(OperationRefusal::forTool($available));
		}
		$confirm = ($args['confirm'] ?? false) === true;
		unset($args['confirm']);
		$command = PlacementCommand::fromArray($args);
		if (!$command->isSuccess())
		{
			throw $this->toMcpException(OperationRefusal::forTool($command));
		}
		$actor = new Actor($userId, Channel::Mcp);
		$operation = ServiceLocator::getInstance()->get(SetPlacementOperation::class);
		$result = $confirm
			? $operation->execute($command->getData()['command'], $actor)
			: $operation->preview($command->getData()['command'], $actor);
		if (!$result->isSuccess())
		{
			throw $this->toMcpException(OperationRefusal::forTool($result));
		}

		if (!$confirm)
		{
			return [
				'requiresConfirmation' => true,
				'action' => $this->getName(),
				'id' => $args['dashboardId'],
				'diff' => $result->getData(),
				'confirmHint' => 'Show this preview to the user. After explicit approval, call '
					. 'set_dashboard_placement with the same arguments and confirm=true.',
			];
		}

		return $result->getData();
	}
}
