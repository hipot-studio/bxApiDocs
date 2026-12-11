<?php

namespace Bitrix\Crm\AutomatedSolution\Action\Read;

use Bitrix\Crm\AutomatedSolution\Action\Action;
use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionTable;
use Bitrix\Crm\Feature\AutomatedSolutionVibe;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;

final class Fetch implements Action
{
	public function __construct(
		private readonly ?array $filter = null,
		private readonly ?array $order = null,
		private readonly ?int $offset = null,
		private readonly ?int $limit = null,
	)
	{
	}

	public function execute(): Result
	{
		$automatedSolutions = [];

		$dbResult = $this->prepareQuery()->exec();
		while ($row = $dbResult->fetchObject())
		{
			$automatedSolution = $row->collectValues();
			$automatedSolution['IS_VIBE_ENABLED'] = AutomatedSolutionVibe::normalizeValue(
				$automatedSolution['IS_VIBE_ENABLED'] ?? false,
			);
			$automatedSolutions[] = $automatedSolution;
		}

		$enrichedAutomatedSolutions = $this->enrichWithTypeIds($automatedSolutions);

		return (new Result())->setData(['automatedSolutions' => $enrichedAutomatedSolutions]);
	}

	/**
	 * @return \Bitrix\Crm\AutomatedSolution\Entity\EO_AutomatedSolution_Query
	 */
	private function prepareQuery(): Query
	{
		$query = AutomatedSolutionTable::query();

		$query
			->setSelect([
				'ID',
				'INTRANET_CUSTOM_SECTION_ID',
				'TITLE',
				'CODE',
				'SOURCE_ID',
				'VIBE_ID',
				'IS_VIBE_ENABLED',
				'DESCRIPTION',
			])
		;

		if ($this->filter !== null)
		{
			$query->setFilter($this->filter);
		}

		if ($this->order !== null)
		{
			$query->setOrder($this->order);
		}

		if ($this->offset !== null)
		{
			$query->setOffset($this->offset);
		}

		if ($this->limit !== null)
		{
			$query->setLimit($this->limit);
		}

		return $query;
	}

	private function enrichWithTypeIds(array $automatedSolutions): array
	{
		if (empty($automatedSolutions))
		{
			return $automatedSolutions;
		}

		$automatedSolutionIds = array_column($automatedSolutions, 'ID');
		$map = $this->getAutomatedSolutionIdToTypeIdsMap($automatedSolutionIds);
		$additionalTypeIdsMap = $this->getAutomatedSolutionIdToAdditionalTypeIdsMap($automatedSolutionIds);
		foreach ($automatedSolutions as &$solution)
		{
			$typeIds = $map['typeIdsMap'][$solution['ID']] ?? [];
			$solution['TYPE_IDS'] = $typeIds;

			$entityTypeIds = $map['entityTypeIdsMap'][$solution['ID']] ?? [];
			$solution['ENTITY_TYPE_IDS'] = $entityTypeIds;

			$solution['ADDITIONAL_TYPE_IDS'] = $additionalTypeIdsMap[(int)$solution['ID']] ?? [];
		}

		return $automatedSolutions;
	}

	private function getAutomatedSolutionIdToTypeIdsMap(array $automatedSolutionIds): array
	{
		return (new FetchBoundTypeIds($automatedSolutionIds))->execute()->getData();
	}

	/**
	 * @return array<int, int[]>
	 */
	private function getAutomatedSolutionIdToAdditionalTypeIdsMap(array $automatedSolutionIds): array
	{
		$filter = ['@AUTOMATED_SOLUTION_ID' => array_map('intval', $automatedSolutionIds)];
		$result = (new FetchAdditionalBindings($filter))->execute();

		$map = [];
		foreach ($result->getData()['bindings'] ?? [] as $binding)
		{
			$map[$binding['AUTOMATED_SOLUTION_ID']][] = $binding['TYPE_ID'];
		}

		return $map;
	}
}
