<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders;

use Bitrix\AiAssistant\Context\Contract\AbstractDataProvider;
use Bitrix\AiAssistant\Context\Contract\StorageProviderInterface;
use Bitrix\AiAssistant\Context\Dto\ContextDataDto;
use Bitrix\AiAssistant\Context\Enum\UserRights;

class UserMemoryProvider extends AbstractDataProvider implements StorageProviderInterface
{
	protected array $supportedKeys = [
		'USER_PREFERENCES',
	];

	protected string $moduleId = 'aiassistant';

	public function getData(int $userId, string $entityId, array $keys): array
	{
		return $this->getDataFromStorage($userId, $entityId, $keys);
	}

	public function getEntityType(): string
	{
		return 'USER_MEMORY';
	}

	public function resolveEntityId(int $userId, string $entityId): ?string
	{
		return (string)$userId;
	}

	protected function getRightsMode(ContextDataDto $data): UserRights
	{
		return UserRights::Check;
	}

	public function checkUserRights(int $userId, string $entityId, string $dataKey): bool
	{
		return (string)$userId === $entityId;
	}
}
