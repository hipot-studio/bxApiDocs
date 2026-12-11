<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\V2\Internal\Entity;

class InMemoryCheckListRepository implements CheckListRepositoryInterface
{
	private CheckListRepositoryInterface $checkListRepository;

	private array $cache = [];
	private array $idsCache = [];
	private array $attachmentCache = [];
	private array $tasksCompletedItemsExistenceCache = [];

	public function __construct(CheckListRepository $checkListRepository)
	{
		$this->checkListRepository = $checkListRepository;
	}

	public function getByEntities(array $entityIds, Entity\CheckList\Type $type): Entity\CheckList
	{
		$resultCollection = new Entity\CheckList();
		$nonCachedEntityIds = [];

		foreach ($entityIds as $entityId)
		{
			$key = "{$entityId}_{$type->value}";

			if (isset($this->cache[$key]))
			{
				$resultCollection->merge($this->cache[$key]);
			}
			else
			{
				$nonCachedEntityIds[] = $entityId;
			}
		}

		if (!empty($nonCachedEntityIds))
		{
			$nonCachedCheckLists = $this->checkListRepository->getByEntities($nonCachedEntityIds, $type);

			if (!$nonCachedCheckLists->isEmpty())
			{
				$resultCollection->merge($nonCachedCheckLists);

				$itemsByEntityId = [];

				/** @var Entity\CheckList\CheckListItem $item */
				foreach ($nonCachedCheckLists as $item)
				{
					if ($item->entityId === null)
					{
						continue;
					}

					$itemsByEntityId[$item->entityId][] = $item;
				}

				foreach ($itemsByEntityId as $entityId => $items)
				{
					$key = "{$entityId}_{$type->value}";

					$this->cache[$key] = new Entity\CheckList(...$items);
				}
			}

			foreach ($nonCachedEntityIds as $entityId)
			{
				$key = "{$entityId}_{$type->value}";

				if (!isset($this->cache[$key]))
				{
					$this->cache[$key] = new Entity\CheckList();
				}
			}
		}

		return $resultCollection;
	}

	public function getByEntity(int $entityId, Entity\CheckList\Type $type): Entity\CheckList
	{
		$key = "{$entityId}_{$type->value}";
		if (!isset($this->cache[$key]))
		{
			$this->cache[$key] = $this->checkListRepository->getByEntity($entityId, $type);
		}

		return $this->cache[$key];
	}

	public function getIdsByEntity(int $entityId, Entity\CheckList\Type $type): array
	{
		$key = "{$entityId}_{$type->value}";
		if (!isset($this->idsCache[$key]))
		{
			$this->idsCache[$key] = $this->checkListRepository->getIdsByEntity($entityId, $type);
		}

		return $this->idsCache[$key];
	}

	public function filterExistingIds(array $ids, Entity\CheckList\Type $type): array
	{
		return $this->checkListRepository->filterExistingIds($ids, $type);
	}

	public function getAttachmentIdsByEntity(int $entityId, Entity\CheckList\Type $type): array
	{
		return array_keys($this->getAttachmentEntityMapByEntity($entityId, $type));
	}

	public function getAttachmentEntityMapByEntity(int $entityId, Entity\CheckList\Type $type): array
	{
		$key = "{$entityId}_{$type->value}";
		if (!isset($this->attachmentCache[$key]))
		{
			$this->attachmentCache[$key] = $this->checkListRepository->getAttachmentEntityMapByEntity($entityId, $type);
		}

		return $this->attachmentCache[$key];
	}

	public function getTasksCompletedItemsExistenceMap(array $taskIds): array
	{
		$result = [];

		if (empty($taskIds))
		{
			return $result;
		}

		Collection::normalizeArrayValuesByInt($taskIds, false);

		if (empty($taskIds))
		{
			return $result;
		}

		$missingTaskIdMap = array_flip($taskIds);

		foreach ($missingTaskIdMap as $taskId => $_)
		{
			if (isset($this->tasksCompletedItemsExistenceCache[$taskId]))
			{
				$result[$taskId] = $this->tasksCompletedItemsExistenceCache[$taskId];

				unset($missingTaskIdMap[$taskId]);
			}
		}

		if (empty($missingTaskIdMap))
		{
			return $result;
		}

		$tasksMap = $this->checkListRepository->getTasksCompletedItemsExistenceMap(array_keys($missingTaskIdMap));
		foreach ($tasksMap as $id => $value)
		{
			$this->tasksCompletedItemsExistenceCache[$id] = $value;

			$result[$id] = $value;
		}

		return $result;
	}
}
