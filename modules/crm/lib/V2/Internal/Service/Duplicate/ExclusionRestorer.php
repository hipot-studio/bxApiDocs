<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\V2\Internal\Access\Duplicate\DuplicateSearchAvailability;
use Bitrix\Crm\V2\Internal\Access\Duplicate\SearchAccess;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\ExclusionRepository;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class ExclusionRestorer
{
	public function __construct(
		private readonly ExclusionRepository $repository = new ExclusionRepository(),
		private readonly SearchAccess $access = new SearchAccess(),
		private readonly DuplicateSearchAvailability $availability = new DuplicateSearchAvailability(),
		private readonly ExclusionSelection $selection = new ExclusionSelection(),
	)
	{
	}

	public function restore(int $userId, int $entityTypeId, int $entityId, ?int $maxExclusionId = null): Result
	{
		if ($userId <= 0 || $entityTypeId <= 0 || $entityId <= 0 || ($maxExclusionId !== null && $maxExclusionId < 0))
		{
			return $this->failure('INVALID_ARGUMENT');
		}

		try
		{
			if (!(new SearchStorageSchema())->isTypeAvailable($entityTypeId))
			{
				return $this->failure('DUPLICATE_SEARCH_TYPE_UNKNOWN');
			}
			if (!$this->availability->isEnabled() || !$this->access->canRead($userId, $entityTypeId))
			{
				return $this->failure('DUPLICATE_SEARCH_ACCESS_DENIED');
			}
			$factory = Container::getInstance()->getFactory($entityTypeId);
			$items = $factory->getItemsFilteredByPermissions(
				[
					'select' => [Item::FIELD_NAME_ID],
					'filter' => ['=ID' => $entityId],
					'limit' => 1,
				],
				$userId,
				UserPermissions::OPERATION_READ,
			);
			if ($items === [] || !$this->access->canWrite($userId, $entityTypeId, $entityId))
			{
				return $this->failure('DUPLICATE_SEARCH_ACCESS_DENIED');
			}

			$this->repository->remove($entityTypeId, $entityId, $maxExclusionId);
			if ($maxExclusionId !== null && $this->repository->contains($entityTypeId, $entityId))
			{
				return $this->failure('EXCLUSION_CHANGED');
			}

			return (new Result())->setData(['success' => true]);
		}
		catch (\Throwable)
		{
			return $this->failure('EXCLUSION_STORAGE_ERROR');
		}
	}

	/** @param int[] $entityIds
	 * @return array<int, Result>
	 */
	public function restoreMany(int $userId, int $entityTypeId, array $entityIds, int $maxExclusionId): array
	{
		$entityIds = array_values(array_unique(array_filter(
			$entityIds,
			static fn(mixed $id): bool => is_int($id) && $id > 0,
		)));
		if ($entityIds === [])
		{
			return [];
		}

		$writableIds = [];
		$writableMap = [];
		$results = [];
		$permissionsResolved = false;
		try
		{
			if (
				$userId <= 0 || $entityTypeId <= 0 || $maxExclusionId < 0
				|| !(new SearchStorageSchema())->isTypeAvailable($entityTypeId)
			)
			{
				return $this->resultsForIds($entityIds, 'DUPLICATE_SEARCH_ACCESS_DENIED');
			}
			if (!$this->availability->isEnabled() || !$this->access->canRead($userId, $entityTypeId))
			{
				return $this->resultsForIds($entityIds, 'DUPLICATE_SEARCH_ACCESS_DENIED');
			}

			$factory = Container::getInstance()->getFactory($entityTypeId);
			if (!$factory instanceof Factory)
			{
				return $this->resultsForIds($entityIds, 'DUPLICATE_SEARCH_ACCESS_DENIED');
			}
			$readableItems = $factory->getItemsFilteredByPermissions([
				'select' => [Item::FIELD_NAME_ID],
				'filter' => ['@ID' => $entityIds],
			], $userId, UserPermissions::OPERATION_READ);
			$readableIds = array_map(static fn(Item $item): int => $item->getId(), $readableItems);
			$writableIds = $this->selection->eligibleIds($userId, $entityTypeId, $readableIds);
			$writableMap = array_fill_keys($writableIds, true);
			$permissionsResolved = true;
			foreach ($entityIds as $entityId)
			{
				if (!isset($writableMap[$entityId]))
				{
					$results[$entityId] = $this->failure('DUPLICATE_SEARCH_ACCESS_DENIED');
				}
			}

			if ($writableIds === [])
			{
				return $results;
			}

			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				$this->repository->removeMany($entityTypeId, $writableIds, $maxExclusionId);
				$remainingIds = $this->repository->findExcluded($entityTypeId, $writableIds);
				$connection->commitTransaction();
			}
			catch (\Throwable $exception)
			{
				$connection->rollbackTransaction();
				throw $exception;
			}
			foreach ($writableIds as $entityId)
			{
				$results[$entityId] = isset($remainingIds[$entityId])
					? $this->failure('EXCLUSION_CHANGED')
					: (new Result())->setData(['success' => true]);
			}

			return $results;
		}
		catch (\Throwable)
		{
			if (!$permissionsResolved)
			{
				return $this->resultsForIds($entityIds, 'EXCLUSION_STORAGE_ERROR');
			}
			foreach ($entityIds as $entityId)
			{
				$results[$entityId] ??= isset($writableMap[$entityId])
					? $this->failure('EXCLUSION_STORAGE_ERROR')
					: $this->failure('DUPLICATE_SEARCH_ACCESS_DENIED');
			}

			return $results;
		}
	}

	/** @param int[] $entityIds
	 * @return array<int, Result>
	 */
	private function resultsForIds(array $entityIds, string $code): array
	{
		$results = [];
		foreach ($entityIds as $entityId)
		{
			$results[$entityId] = $this->failure($code);
		}

		return $results;
	}

	private function failure(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}
}
