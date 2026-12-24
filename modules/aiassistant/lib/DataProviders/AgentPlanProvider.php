<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders;

use Bitrix\AiAssistant\Context\Contract\AbstractDataProvider;
use Bitrix\AiAssistant\Context\Contract\StorageProviderInterface;
use Bitrix\AiAssistant\Context\Dto\ContextDataDto;
use Bitrix\AiAssistant\Context\Enum\UserRights;

class AgentPlanProvider extends AbstractDataProvider implements StorageProviderInterface
{
	protected array $supportedKeys = [
		'PLANNED_ITEMS',
		'PLAN_FINISHED',
		'BUSINESS_TYPE',
	];

	protected string $moduleId = 'aiassistant';

	public function getData(int $userId, string $entityId, array $keys): array
	{
		return $this->getDataFromStorage($userId, $entityId, $keys);
	}

	public function getEntityType(): string
	{
		return 'AGENT_PLAN';
	}

	protected function getRightsMode(ContextDataDto $data): UserRights
	{
		return UserRights::NoCheck;
	}
}
