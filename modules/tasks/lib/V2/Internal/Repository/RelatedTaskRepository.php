<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Main\DB\SqlException;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\Internals\Task\RelatedTable;

/**
 * A related task link is undirected: the single stored row is read, matched and removed from
 * either side. Storage is left as it is, and the direction of an existing row is never
 * rewritten, because REST V1 and the mobile app read it as is. Next to the undirected operations
 * stand the owned ones, for a caller that knows only the side the task stores itself.
 */
class RelatedTaskRepository implements RelatedTaskRepositoryInterface
{
	public function getRelatedTaskIds(int $taskId): array
	{
		$rows = RelatedTable::query()
			->setSelect(['TASK_ID', 'DEPENDS_ON_ID'])
			->where($this->getEitherSideFilter($taskId))
			->fetchAll()
		;

		$ids = [];
		foreach ($rows as $row)
		{
			$id = (int)$row['TASK_ID'] === $taskId ? (int)$row['DEPENDS_ON_ID'] : (int)$row['TASK_ID'];
			if ($id !== $taskId)
			{
				$ids[] = $id;
			}
		}

		Collection::normalizeArrayValuesByInt($ids, false);

		return $ids;
	}

	/**
	 * The links the task stores itself. A client that reads one side of the row - REST V1, the
	 * mobile app - sends back a set built from exactly this side.
	 */
	public function getOwnedRelatedTaskIds(int $taskId): array
	{
		$rows = RelatedTable::query()
			->setSelect(['DEPENDS_ON_ID'])
			->where('TASK_ID', $taskId)
			->fetchAll()
		;

		$ids = [];
		foreach ($rows as $row)
		{
			$id = (int)$row['DEPENDS_ON_ID'];
			if ($id !== $taskId)
			{
				$ids[] = $id;
			}
		}

		Collection::normalizeArrayValuesByInt($ids, false);

		return $ids;
	}

	/**
	 * Each side is probed on its own index: under a LIMIT over an OR of the two columns MySQL drops
	 * the index merge and scans the whole table once a task holds many links.
	 */
	public function containsRelatedTasks(int $taskId): bool
	{
		return $this->hasLinkOnSide('TASK_ID', $taskId) || $this->hasLinkOnSide('DEPENDS_ON_ID', $taskId);
	}

	private function hasLinkOnSide(string $field, int $taskId): bool
	{
		$row = RelatedTable::query()
			->setSelect([new ExpressionField('EXISTS', 1)])
			->where($field, $taskId)
			->setLimit(1)
			->fetch()
		;

		return $row !== false;
	}

	/**
	 * @param array|null $currentRelatedTaskIds the links of the task, when the caller already holds them
	 */
	public function save(int $taskId, array $relatedTaskIds, ?array $currentRelatedTaskIds = null): void
	{
		$relatedTaskIds = $this->getUnstoredLinks($taskId, $relatedTaskIds, $currentRelatedTaskIds);
		if (empty($relatedTaskIds))
		{
			return;
		}

		$rows = [];
		foreach ($relatedTaskIds as $relatedTaskId)
		{
			$rows[] = [
				'TASK_ID' => $taskId,
				'DEPENDS_ON_ID' => $relatedTaskId,
			];
		}

		$result = RelatedTable::addInsertIgnoreMulti($rows);
		if (!$result->isSuccess())
		{
			throw new SqlException($result->getError()?->getMessage());
		}
	}

	public function deleteByTaskId(int $taskId): void
	{
		RelatedTable::deleteByFilter($this->getEitherSideFilter($taskId));
	}

	public function deleteByRelatedTaskIds(int $taskId, array $relatedTaskIds): void
	{
		Collection::normalizeArrayValuesByInt($relatedTaskIds, false);
		if (empty($relatedTaskIds))
		{
			return;
		}

		RelatedTable::deleteByFilter(
			Query::filter()
				->logic(ConditionTree::LOGIC_OR)
				->where(
					Query::filter()
						->where('TASK_ID', $taskId)
						->whereIn('DEPENDS_ON_ID', $relatedTaskIds)
				)
				->where(
					Query::filter()
						->where('DEPENDS_ON_ID', $taskId)
						->whereIn('TASK_ID', $relatedTaskIds)
				)
		);
	}

	public function deleteOwnedRelatedTaskIds(int $taskId, array $relatedTaskIds): void
	{
		Collection::normalizeArrayValuesByInt($relatedTaskIds, false);
		if (empty($relatedTaskIds))
		{
			return;
		}

		RelatedTable::deleteByFilter(
			Query::filter()
				->where('TASK_ID', $taskId)
				->whereIn('DEPENDS_ON_ID', $relatedTaskIds)
		);
	}

	/**
	 * Links that are stored in neither direction: an existing reverse row already describes the
	 * same link, so a direct one would only duplicate it.
	 */
	private function getUnstoredLinks(int $taskId, array $relatedTaskIds, ?array $currentRelatedTaskIds): array
	{
		Collection::normalizeArrayValuesByInt($relatedTaskIds, false);

		$relatedTaskIds = array_diff($relatedTaskIds, [$taskId]);
		if (empty($relatedTaskIds))
		{
			return [];
		}

		$currentRelatedTaskIds ??= $this->getRelatedTaskIds($taskId);

		return array_values(array_diff($relatedTaskIds, $currentRelatedTaskIds));
	}

	private function getEitherSideFilter(int $taskId): ConditionTree
	{
		return Query::filter()
			->logic(ConditionTree::LOGIC_OR)
			->where('TASK_ID', $taskId)
			->where('DEPENDS_ON_ID', $taskId)
		;
	}
}
