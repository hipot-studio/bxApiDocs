<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders;

use Bitrix\AiAssistant\Context\Contract\AbstractDataProvider;
use Bitrix\AiAssistant\Context\Contract\StorageProviderInterface;
use Bitrix\AiAssistant\Context\Dto\ContextDataDto;
use Bitrix\AiAssistant\Context\Enum\UserRights;

class AgentMemoryProvider extends AbstractDataProvider implements StorageProviderInterface
{
	protected array $supportedKeys = [
		'MEMORY_ITEMS',
	];

	protected string $moduleId = 'aiassistant';

	public function getData(int $userId, string $entityId, array $keys): array
	{
		return $this->getDataFromStorage($userId, $entityId, $keys);
	}

	public function getEntityType(): string
	{
		return 'AGENT_MEMORY';
	}

	protected function getRightsMode(ContextDataDto $data): UserRights
	{
		return UserRights::NoCheck;
	}
}
