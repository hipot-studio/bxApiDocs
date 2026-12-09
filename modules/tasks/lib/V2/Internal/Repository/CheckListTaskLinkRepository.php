<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\TaskLinkException;
use Bitrix\Tasks\V2\Internal\Model\CheckListTaskLinkTable;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\CheckListTaskLinkMapper;

class CheckListTaskLinkRepository implements CheckListTaskLinkRepositoryInterface
{
	private const SELECT = ['ID', 'ITEM_ID', 'TASK_ID', 'SOURCE_TASK_ID', 'CREATED_BY', 'CREATED_AT'];

	public function __construct(
		private readonly CheckListTaskLinkMapper $taskLinkMapper,
	)
	{}

	public function getByItemIds(array $itemIds): Entity\CheckList\TaskLinkCollection
	{
		Collection::normalizeArrayValuesByInt($itemIds, false);

		if (empty($itemIds))
		{
			return new Entity\CheckList\TaskLinkCollection();
		}

		$rows = CheckListTaskLinkTable::query()
			->setSelect(self::SELECT)
			->whereIn('ITEM_ID', $itemIds)
			->fetchAll()
		;

		return $this->taskLinkMapper->mapToCollection($rows);
	}

	public function getBySourceTaskId(int $sourceTaskId): Entity\CheckList\TaskLinkCollection
	{
		$rows = CheckListTaskLinkTable::query()
			->setSelect(self::SELECT)
			->where('SOURCE_TASK_ID', $sourceTaskId)
			->fetchAll()
		;

		return $this->taskLinkMapper->mapToCollection($rows);
	}

	public function getByTaskId(int $taskId): ?Entity\CheckList\TaskLink
	{
		$row = CheckListTaskLinkTable::query()
			->setSelect(self::SELECT)
			->where('TASK_ID', $taskId)
			->fetch()
		;

		if (!is_array($row))
		{
			return null;
		}

		return $this->taskLinkMapper->mapToEntity($row);
	}

	public function add(Entity\CheckList\TaskLink $link): int
	{
		$data = $this->taskLinkMapper->mapFromEntity($link);

		try
		{
			$result = CheckListTaskLinkTable::add($data);
		}
		catch (DuplicateEntryException $e)
		{
			throw new TaskLinkException($e->getMessage(), TaskLinkException::CODE_ITEM_ALREADY_LINKED, previous: $e);
		}
		catch (SqlQueryException $e)
		{
			throw new TaskLinkException($e->getMessage(), previous: $e);
		}

		if (!$result->isSuccess())
		{
			throw new TaskLinkException(implode('; ', $result->getErrorMessages()));
		}

		return (int)$result->getId();
	}

	public function deleteByItemIds(array $itemIds): void
	{
		Collection::normalizeArrayValuesByInt($itemIds, false);

		if (empty($itemIds))
		{
			return;
		}

		$this->deleteByFilter(['@ITEM_ID' => $itemIds]);
	}

	public function deleteByTaskIds(array $taskIds): void
	{
		Collection::normalizeArrayValuesByInt($taskIds, false);

		if (empty($taskIds))
		{
			return;
		}

		$this->deleteByFilter(['@TASK_ID' => $taskIds]);
	}

	public function deleteBySourceTaskId(int $sourceTaskId): void
	{
		$this->deleteByFilter(['=SOURCE_TASK_ID' => $sourceTaskId]);
	}

	private function deleteByFilter(array $filter): void
	{
		try
		{
			CheckListTaskLinkTable::deleteByFilter($filter);
		}
		catch (SqlQueryException $e)
		{
			throw new TaskLinkException($e->getMessage(), previous: $e);
		}
	}
}
