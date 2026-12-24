<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Context;

use Bitrix\AiAssistant\Context\Dto\ContextDataDto;
use Bitrix\AiAssistant\Context\Contract\AbstractDataProvider;
use Bitrix\AiAssistant\Context\Dto\ContextEntityDescriptorDto;
use Bitrix\AiAssistant\Context\Contract\StorageProviderInterface;
use LogicException;

class ProfileManager
{

	public function __construct(private readonly ProfileRegistry $profileRegistry)
	{
	}

	public function getData(int $userId, ContextEntityDescriptorDto $entity): array
	{
		$result = [];

		foreach ($this->getValidProviders($entity->type) as $provider)
		{
			$result = array_merge($result, $provider->getData($userId, $entity->id, $entity->keys));
		}

		return $result;
	}

	public function storeData(int $userId, string $entityType, ContextDataDto $data): bool
	{
		foreach ($this->getValidProviders($entityType) as $provider)
		{
			if ($provider->supportsKey($data->key))
			{
				return $provider->saveData($userId, $data);
			}
		}

		return false;
	}

	public function getStorageData(int $userId, string $entityType, string $entityId, array $keys = []): array
	{
		$providers = $this->getStorageProviders($entityType);
		$this->assertNoKeyConflicts($providers, $entityType);

		$result = [];

		foreach ($providers as $provider)
		{
			$effectiveKeys = empty($keys)
				? $provider->getSupportedKeys()
				: array_values(array_intersect($keys, $provider->getSupportedKeys()));

			if (empty($effectiveKeys))
			{
				continue;
			}

			$result = array_merge($result, $provider->getData($userId, $entityId, $effectiveKeys));
		}

		return $result;
	}

	public function storeStorageData(int $userId, string $entityType, ContextDataDto $data): bool
	{
		$provider = $this->getStorageProviderByKey($entityType, $data->key);

		return $provider?->saveData($userId, $data) ?? false;
	}

	public function hasStorageProviders(string $entityType): bool
	{
		return !empty($this->getStorageProviders($entityType));
	}

	/**
	 * @return AbstractDataProvider[]
	 */
	public function getStorageProviders(string $entityType): array
	{
		return array_values(array_filter(
			$this->getValidProviders($entityType),
			static fn(AbstractDataProvider $provider) => $provider instanceof StorageProviderInterface,
		));
	}

	public function getStorageProviderByKey(string $entityType, string $key): ?AbstractDataProvider
	{
		$providers = $this->getStorageProviders($entityType);
		$this->assertNoKeyConflicts($providers, $entityType);

		$matching = array_values(array_filter(
			$providers,
			static fn(AbstractDataProvider $provider) => $provider->supportsKey($key),
		));

		return $matching[0] ?? null;
	}

	/**
	 * @param AbstractDataProvider[] $providers
	 */
	private function assertNoKeyConflicts(array $providers, string $entityType): void
	{
		$seen = [];

		foreach ($providers as $provider)
		{
			foreach ($provider->getSupportedKeys() as $key)
			{
				if (isset($seen[$key]))
				{
					throw new LogicException(sprintf(
						'More than one storage provider supports key "%s" for entity type "%s"',
						$key,
						$entityType,
					));
				}

				$seen[$key] = true;
			}
		}
	}

	/**
	 * @return AbstractDataProvider[]
	 */
	public function getValidProviders(string $entityType): array
	{
		$providers = [];

		foreach ($this->profileRegistry->getProvidersInfoForEntityType($entityType) as $providerClassName)
		{
			if ($this->isValidProviderClass($providerClassName))
			{
				$providers[] = new $providerClassName();
			}
		}

		return $providers;
	}

	private function isValidProviderClass(string $className): bool
	{
		return class_exists($className)
			&& is_subclass_of($className, AbstractDataProvider::class);
	}
}
