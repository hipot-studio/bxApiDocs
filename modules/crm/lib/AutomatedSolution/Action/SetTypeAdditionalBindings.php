<?php

namespace Bitrix\Crm\AutomatedSolution\Action;

use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionAdditionalTypeTable;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Replaces the whole set of additional automated solutions of a type.
 * The order of the list becomes SORT. Neither the type nor its permissions are touched.
 */
final class SetTypeAdditionalBindings implements Action
{
	/**
	 * @param int[] $automatedSolutionIds
	 */
	public function __construct(
		private readonly int $typeId,
		private readonly array $automatedSolutionIds,
	)
	{
	}

	public function execute(): Result
	{
		$result = new Result();
		if ($this->typeId <= 0)
		{
			return $result->addError(new Error('Type id must be positive', 'INVALID_ARG_VALUE'));
		}

		$sortByAutomatedSolutionId = array_flip($this->getUniquePositiveIds());

		$existingRows = AutomatedSolutionAdditionalTypeTable::getList([
			'select' => ['ID', 'AUTOMATED_SOLUTION_ID', 'SORT'],
			'filter' => ['=TYPE_ID' => $this->typeId],
		]);
		$existingAutomatedSolutionIds = [];
		while ($row = $existingRows->fetch())
		{
			$rowId = (int)$row['ID'];
			$automatedSolutionId = (int)$row['AUTOMATED_SOLUTION_ID'];
			$existingAutomatedSolutionIds[$automatedSolutionId] = true;

			if (!isset($sortByAutomatedSolutionId[$automatedSolutionId]))
			{
				$operationResult = AutomatedSolutionAdditionalTypeTable::delete($rowId);
			}
			elseif ((int)$row['SORT'] !== $sortByAutomatedSolutionId[$automatedSolutionId])
			{
				$operationResult = AutomatedSolutionAdditionalTypeTable::update(
					$rowId,
					['SORT' => $sortByAutomatedSolutionId[$automatedSolutionId]],
				);
			}
			else
			{
				continue;
			}

			if (!$operationResult->isSuccess())
			{
				$result->addErrors($operationResult->getErrors());
			}
		}

		foreach ($sortByAutomatedSolutionId as $automatedSolutionId => $sort)
		{
			if (isset($existingAutomatedSolutionIds[$automatedSolutionId]))
			{
				continue;
			}

			$addResult = AutomatedSolutionAdditionalTypeTable::add([
				'TYPE_ID' => $this->typeId,
				'AUTOMATED_SOLUTION_ID' => $automatedSolutionId,
				'SORT' => $sort,
			]);
			if (!$addResult->isSuccess())
			{
				$result->addErrors($addResult->getErrors());
			}
		}

		return $result;
	}

	/**
	 * @return int[]
	 */
	private function getUniquePositiveIds(): array
	{
		$ids = [];
		foreach ($this->automatedSolutionIds as $id)
		{
			$id = (int)$id;
			if ($id > 0 && !in_array($id, $ids, true))
			{
				$ids[] = $id;
			}
		}

		return $ids;
	}
}
