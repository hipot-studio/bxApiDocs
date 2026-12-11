<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\CheckListMapper;
use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListFacadeResolver;
use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListTreeService;

class CheckListRepository implements CheckListRepositoryInterface
{
	public function __construct(
		private readonly CheckListMapper $checkListMapper,
		private readonly CheckListTreeService $treeService,
		private readonly CheckListFacadeResolver $facadeResolver,
	)
	{
	}

	/**
	 * @param int[] $entityIds
	 * @param Entity\CheckList\Type $type
	 *
	 * @return Entity\CheckList
	 */
	public function getByEntities(array $entityIds, Entity\CheckList\Type $type): Entity\CheckList
	{
		$facade = $this->facadeResolver->resolveByType($type);

		$items = $facade::getList(filter: [$facade::$entityIdName => $entityIds]);

		$items = $this->treeService->buildTree($items);

		return $this->checkListMapper->mapToEntity($items);
	}

	public function getByEntity(int $entityId, Entity\CheckList\Type $type): Entity\CheckList
	{
		$facade = $this->facadeResolver->resolveByType($type);

		$items = $facade::getByEntityId($entityId);

		$items = $this->treeService->buildTree($items);

		return $this->checkListMapper->mapToEntity($items);
	}

	public function getIdsByEntity(int $entityId, Entity\CheckList\Type $type): array
	{
		$facade = $this->facadeResolver->resolveByType($type);

		/** @var DataManager $dataTable */
		$dataTable = $facade::getCheckListDataController();

		$checkLists
			= $dataTable::query()
				->setSelect(['ID'])
				->where($facade::$entityIdName, $entityId)
				->fetchAll()
		;

		$ids = [];
		foreach ($checkLists as $checkList)
		{
			$ids[] = (int)$checkList['ID'];
		}

		return $ids;
	}

	public function filterExistingIds(array $ids, Entity\CheckList\Type $type): array
	{
		Collection::normalizeArrayValuesByInt($ids, false);
		if (empty($ids))
		{
			return [];
		}

		$facade = $this->facadeResolver->resolveByType($type);

		/** @var DataManager $dataTable */
		$dataTable = $facade::getCheckListDataController();

		$existingIds = [];
		foreach (array_chunk($ids, 300) as $chunk)
		{
			$result
				= $dataTable::query()
					->setSelect(['ID'])
					->whereIn('ID', $chunk)
					->exec()
			;

			while ($row = $result->fetch())
			{
				$existingIds[] = (int)$row['ID'];
			}
		}

		return $existingIds;
	}

	public function getAttachmentIdsByEntity(int $entityId, Entity\CheckList\Type $type): array
	{
		return array_keys($this->getAttachmentEntityMapByEntity($entityId, $type));
	}

	public function getAttachmentEntityMapByEntity(int $entityId, Entity\CheckList\Type $type): array
	{
		$ids = $this->getIdsByEntity($entityId, $type);
		if (empty($ids))
		{
			return [];
		}

		$facade = $this->facadeResolver->resolveByType($type);

		/** @var DataManager $dataTable */
		$dataTable = $facade::getCheckListDataController();

		$checkLists
			= $dataTable::query()
				->setSelect(['ID', Entity\UF\UserField::CHECKLIST_ATTACHMENTS])
				->whereIn('ID', $ids)
				->fetchAll()
		;

		$attachmentEntityMap = [];
		foreach ($checkLists as $checkList)
		{
			$attachments = $checkList[Entity\UF\UserField::CHECKLIST_ATTACHMENTS] ?? null;
			if (!is_array($attachments))
			{
				continue;
			}

			Collection::normalizeArrayValuesByInt($attachments, false);
			foreach ($attachments as $attachmentId)
			{
				$attachmentEntityMap[$attachmentId] = (int)$checkList['ID'];
			}
		}

		return $attachmentEntityMap;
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

		$facade = $this->facadeResolver->resolveByType(Entity\CheckList\Type::Task);

		/** @var DataManager $dataTable */
		$dataTable = $facade::getCheckListDataController();

		$hasCompletedExpression = new ExpressionField(
			'HAS_COMPLETED',
			'MAX(CASE WHEN %s = \'Y\' THEN 1 ELSE 0 END)',
			'IS_COMPLETE',
		);

		$queryResult = $dataTable::query()
			->setSelect(['TASK_ID', $hasCompletedExpression])
			->whereIn('TASK_ID', $taskIds)
			->setGroup(['TASK_ID'])
			->exec()
		;

		while ($row = $queryResult->fetch())
		{
			$taskId = (int)($row['TASK_ID'] ?? 0);
			$hasCompleted = isset($row['HAS_COMPLETED']) ? (int)$row['HAS_COMPLETED'] === 1 : null;

			if ($taskId > 0 && $hasCompleted !== null)
			{
				$result[$taskId] = $hasCompleted;
			}
		}

		return $result;
	}
}
