<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders;

use Bitrix\AiAssistant\Context\Contract\AbstractDataProvider;
use Bitrix\AiAssistant\Facade\User;

class UserProfileProvider extends AbstractDataProvider
{
	protected string $moduleId = 'main';

	protected array $supportedKeys = [
		'USER_CAN_USE_SUPPORT',
	];

	public function getData(int $userId, string $entityId, array $keys): array
	{
		$keys = $this->sanitizeKeys($keys);
		$return = [];

		foreach ($keys as $key)
		{
			$return[$key] = match ($key)
			{
				'USER_CAN_USE_SUPPORT' => $this->userCanUseSupport((int)$entityId),
				default => null,
			};
		}

		return $return;
	}

	public function getEntityType(): string
	{
		return 'USER_PROFILE';
	}

	protected function userCanUseSupport(int $entityId): bool
	{
		return User::supportIsAvailable($entityId);
	}
}
