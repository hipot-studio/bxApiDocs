<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Context\Contract;


use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Context\Dto\ContextDataDto;
use Bitrix\AiAssistant\Context\Enum\UserRights;
use Bitrix\AiAssistant\Context\Model\AiAssistantProfile;
use Bitrix\AiAssistant\Model\AiAssistantProfileTable;
use Bitrix\Main\DI\ServiceLocator;

abstract class AbstractDataProvider implements DataProviderInterface
{
	protected string $moduleId;
	protected array $supportedKeys = [];
	private TracedLogger $tracedLogger;
	private readonly AiAssistantProfileTable $dataProvider;

	public function __construct()
	{
		$this->dataProvider = ServiceLocator::getInstance()->get(AiAssistantProfileTable::class);
		$this->tracedLogger = ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	abstract public function getEntityType(): string;

	public function supportsKey(string $key): bool
	{
		return in_array($key, $this->getSupportedKeys(), true);
	}

	public function getSupportedKeys(): array
	{
		return $this->supportedKeys;
	}

	public function saveData(int $userId, ContextDataDto $data): bool
	{
		$this->log('Saving data for user {userId}', ['userId' => $userId]);

		if (!$this->supportsKey($data->key))
		{
			return false;
		}

		$entityId = $this->resolveEntityId($userId, $data->entityId);
		if ($entityId === null)
		{
			return false;
		}

		$parameters = $this->prepareParameters($data, $entityId);
		$existingRecord = $this->findItem($entityId, $data->key);

		$result = $existingRecord
			? $this->dataProvider->update($existingRecord->primary, $parameters)
			: $this->dataProvider->add($parameters);

		return $result->isSuccess();
	}

	public function getDataFromStorage(int $userId, string $entityId, array $keys): array
	{
		$this->log('Retrieving data for user {userId}', ['userId' => $userId]);

		$entityId = $this->resolveEntityId($userId, $entityId);
		if ($entityId === null)
		{
			return [];
		}

		$allowedKeys = $this->getAllowedKeys(
			$userId,
			$entityId,
			$this->sanitizeKeys($keys),
		);

		if (empty($allowedKeys))
		{
			return [];
		}

		$result = $this->dataProvider->getList([
			'filter' => [
				'=ENTITY_TYPE' => $this->getEntityType(),
				'=ENTITY_ID' => $entityId,
				'@DATA_KEY' => $allowedKeys,
			],
		]);

		return array_column($result->fetchAll(), 'DATA_VALUE', 'DATA_KEY');
	}

	private function prepareParameters(ContextDataDto $data, string $entityId): array
	{
		return [
			'MODULE_ID' => $this->moduleId,
			'ENTITY_TYPE' => $this->getEntityType(),
			'ENTITY_ID' => $entityId,
			'BLOCK_TYPE' => $data->blockType->value,
			'DATA_KEY' => $data->key,
			'DATA_VALUE' => $data->value,
			'EXPIRES_AT' => $data->expiresAt,
			'RIGHTS_MODE' => $this->getRightsMode($data)->value,
		];
	}

	private function findItem(string $entityId, string $dataKey): ?AiAssistantProfile
	{
		return $this->dataProvider
			->query()
			->where('ENTITY_TYPE', $this->getEntityType())
			->where('ENTITY_ID', $entityId)
			->where('DATA_KEY', $dataKey)
			->fetchObject()
		;
	}

	protected function sanitizeKeys(array $keys): array
	{
		return array_intersect($keys, $this->getSupportedKeys());
	}

	private function getAllowedKeys(int $userId, string $entityId, array $keys): array
	{
		if (empty($keys))
		{
			return [];
		}

		$result = $this->dataProvider
			->query()
			->where('ENTITY_TYPE', $this->getEntityType())
			->where('ENTITY_ID', $entityId)
			->whereIn('DATA_KEY', $keys)
			->setSelect(['DATA_KEY', 'RIGHTS_MODE'])
			->fetchAll()
		;

		return $this->filterAllowedKeys($result, $userId, $entityId);
	}

	private function filterAllowedKeys(array $rows, int $userId, string $entityId): array
	{
		return array_filter(
			array_map(
				fn(array $row) => $this->processRow($row, $userId, $entityId),
				$rows,
			),
		);
	}

	private function processRow(array $row, int $userId, string $entityId): ?string
	{
		$dataKey = $row['DATA_KEY'] ?? null;
		$rightsMode = $row['RIGHTS_MODE'] ?? null;

		if (!$dataKey || !$rightsMode)
		{
			return null;
		}

		return match ($rightsMode)
		{
			UserRights::NoCheck->value => $dataKey,
			UserRights::Check->value => $this->checkUserRights($userId, $entityId, $dataKey) ? $dataKey : null,
			default => null,
		};
	}

	private function log(string $message, array $context = []): void
	{
		$this->tracedLogger->debug($message, $context + [
			'entityType' => $this->getEntityType(),
		]);
	}

	public function resolveEntityId(int $userId, string $entityId): ?string
	{
		return $entityId;
	}

	protected function getRightsMode(ContextDataDto $data): UserRights
	{
		return UserRights::Check;
	}

	public function checkUserRights(int $userId, string $entityId, string $dataKey): bool
	{
		return false;
	}
}
