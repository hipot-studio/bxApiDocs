<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\Prepare\Save;

use Bitrix\Main\Validation\ValidationError;
use Bitrix\Main\Validation\ValidationException;
use Bitrix\Tasks\V2\Internal\Entity\CheckList\Type;
use Bitrix\Tasks\V2\Internal\Repository\CheckListRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListIdService;
use Bitrix\Tasks\V2\Internal\Service\TariffService;

class CheckListEntityFieldService
{
	public function __construct(
		private readonly TariffService $tariffService,
		private readonly CheckListRepositoryInterface $checkListRepository,
		private readonly CheckListIdService $checkListIdService,
	)
	{

	}

	public function prepare(array $items, int $entityId, Type $type, bool $strictV2 = false): array
	{
		if (empty($items))
		{
			return $items;
		}

		$identities = $strictV2 ? $this->getNodeIdentities($items) : null;

		if (!$this->tariffService->isStakeholderAvailable())
		{
			$items = $this->removeStakeholders($items);
		}

		if ($type === Type::Template)
		{
			return $items;
		}

		if ($strictV2)
		{
			if ($identities !== $this->getNodeIdentities($items))
			{
				$this->reject('Checklist items changed during preparation.');
			}

			$this->validateBelongsToEntity($items, $entityId, $type);

			return $items;
		}

		return $this->filterBelongsToEntity($items, $entityId, $type);
	}

	private function validateBelongsToEntity(array $items, int $entityId, Type $type): void
	{
		$ownedIds = $this->getEntityChecklistIdsMap($entityId, $type);
		$submittedIds = [];
		$temporaryIds = [];
		$nodeIds = [];

		foreach ($items as $item)
		{
			$id = $item['id'] ?? null;
			$nodeId = $item['nodeId'] ?? null;

			if (!is_string($nodeId) && !is_int($nodeId) && !is_float($nodeId))
			{
				$this->reject('Checklist item nodeId is required.');
			}

			$nodeKey = is_float($nodeId) ? (int)$nodeId : $nodeId;
			if (trim((string)$nodeId) === '' || isset($nodeIds[$nodeKey]))
			{
				$this->reject('Checklist item nodeId is empty or duplicated.');
			}

			$nodeIds[$nodeKey] = true;

			if ($this->checkListIdService->isNew($id))
			{
				if (is_string($id) && $id !== '')
				{
					$temporaryIds[$id] = true;
				}

				continue;
			}

			if (!is_int($id))
			{
				$this->reject('Saved checklist item ID must be an integer.');
			}

			if (!isset($ownedIds[$id]) || isset($submittedIds[$id]))
			{
				$this->reject('Checklist item does not belong to the task or is duplicated.');
			}

			$submittedIds[$id] = true;
		}

		foreach ($items as $item)
		{
			$rawParentId = $item['parentId'] ?? null;
			if ($rawParentId !== null && !is_string($rawParentId) && !is_int($rawParentId) && !is_float($rawParentId))
			{
				$this->reject('Checklist item parentId is invalid.');
			}

			$parentId = $this->checkListIdService->resolveId($rawParentId);
			if ($parentId !== null && (!isset($ownedIds[$parentId]) || !isset($submittedIds[$parentId])))
			{
				$this->reject('Checklist item parent does not belong to the submitted task checklist.');
			}

			if (
				is_string($rawParentId)
				&& $rawParentId !== ''
				&& $rawParentId !== '0'
				&& !isset($temporaryIds[$rawParentId])
				&& !isset($nodeIds[$rawParentId])
			)
			{
				$this->reject('Checklist item has an unresolved temporary parent.');
			}

			$parentNodeId = $item['parentNodeId'] ?? null;
			if ($parentNodeId !== null && !is_string($parentNodeId) && !is_int($parentNodeId) && !is_float($parentNodeId))
			{
				$this->reject('Checklist item parentNodeId is invalid.');
			}

			$parentNodeKey = is_float($parentNodeId) ? (int)$parentNodeId : $parentNodeId;
			if ($parentNodeId !== null && $parentNodeId !== '' && (string)$parentNodeId !== '0' && !isset($nodeIds[$parentNodeKey]))
			{
				$this->reject('Checklist item has an unresolved parentNodeId.');
			}
		}
	}

	private function getNodeIdentities(array $items): array
	{
		$identities = [];
		foreach ($items as $item)
		{
			if (!is_array($item))
			{
				$this->reject('Checklist item must be an object.');
			}

			$identities[] = [
				$item['nodeId'] ?? null,
				$item['id'] ?? null,
				$item['parentId'] ?? null,
				$item['parentNodeId'] ?? null,
			];
		}

		return $identities;
	}

	private function reject(string $message): never
	{
		throw new ValidationException([new ValidationError($message)]);
	}

	private function removeStakeholders(array $items): array
	{
		foreach ($items as &$item)
		{
			$accompliceNames = array_column($item['accomplices'] ?? [], 'name');
			$auditorNames = array_column($item['auditors'] ?? [], 'name');

			$names = array_merge($accompliceNames, $auditorNames);

			$title = trim(str_replace($names, '', $item['title']));

			if (!empty($title))
			{
				$item['title'] = $title;
			}

			unset($item['accomplices'], $item['auditors']);
		}

		return $items;
	}

	private function filterBelongsToEntity(array $items, int $entityId, Type $type): array
	{
		$entityChecklistIdsMap = $this->getEntityChecklistIdsMap($entityId, $type);
		$foreignIdsMap = $this->getForeignIdsMap($items, $entityChecklistIdsMap, $type);

		$detachedIdToNodeId = [];
		foreach ($items as $key => $item)
		{
			$id = $item['id'] ?? null;

			if (
				!$this->checkListIdService->isNew($id)
				&& !isset($entityChecklistIdsMap[(int)$id])
				&& !isset($foreignIdsMap[(int)$id])
			)
			{
				$detachedIdToNodeId[(int)$id] = $item['nodeId'] ?? null;
				$items[$key]['id'] = null;
			}
		}

		foreach ($items as $key => $item)
		{
			$parentId = $item['parentId'] ?? null;

			if (
				!$this->checkListIdService->isNew($parentId)
				&& array_key_exists((int)$parentId, $detachedIdToNodeId)
			)
			{
				$items[$key]['parentId'] = $detachedIdToNodeId[(int)$parentId];
			}
		}

		foreach ($items as $key => $item)
		{
			if (!$this->belongsToEntity($items[$key], $entityChecklistIdsMap))
			{
				unset($items[$key]);
			}
		}

		return $items;
	}

	private function getForeignIdsMap(array $items, array $entityChecklistIdsMap, Type $type): array
	{
		$detachedIds = [];
		foreach ($items as $item)
		{
			$id = $item['id'] ?? null;

			if (
				!$this->checkListIdService->isNew($id)
				&& !isset($entityChecklistIdsMap[(int)$id])
			)
			{
				$detachedIds[] = (int)$id;
			}
		}

		if (empty($detachedIds))
		{
			return [];
		}

		return array_flip($this->checkListRepository->filterExistingIds($detachedIds, $type));
	}

	private function belongsToEntity(array $item, array $entityChecklistIdsMap): bool
	{
		$id = $item['id'] ?? null;

		if (
			!$this->checkListIdService->isNew($id)
			&& !isset($entityChecklistIdsMap[(int)$id])
		)
		{
			return false;
		}

		return $this->isParentBelongsToEntity($item, $entityChecklistIdsMap);
	}

	private function isParentBelongsToEntity(array $item, array $entityChecklistIdsMap): bool
	{
		$parentId = $this->checkListIdService->resolveId($item['parentId'] ?? null);

		if ($parentId === null)
		{
			return true;
		}

		return isset($entityChecklistIdsMap[$parentId]);
	}

	private function getEntityChecklistIdsMap(int $entityId, Type $type): array
	{
		return array_flip($this->checkListRepository->getIdsByEntity($entityId, $type));
	}
}
