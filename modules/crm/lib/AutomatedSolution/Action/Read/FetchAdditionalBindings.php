<?php

namespace Bitrix\Crm\AutomatedSolution\Action\Read;

use Bitrix\Crm\AutomatedSolution\Action\Action;
use Bitrix\Crm\AutomatedSolution\Entity\AutomatedSolutionAdditionalTypeTable;
use Bitrix\Main\Result;

final class FetchAdditionalBindings implements Action
{
	private const CACHE_TTL = 86400;

	public function __construct(private readonly ?array $filter = null)
	{
	}

	public function execute(): Result
	{
		$query = AutomatedSolutionAdditionalTypeTable::query()
			->setSelect([
				'ID',
				'TYPE_ID',
				'AUTOMATED_SOLUTION_ID',
				'SORT',
				'ENTITY_TYPE_ID' => 'TYPE.ENTITY_TYPE_ID',
				'INTRANET_CUSTOM_SECTION_ID' => 'AUTOMATED_SOLUTION.INTRANET_CUSTOM_SECTION_ID',
			])
			->setOrder([
				'TYPE_ID' => 'ASC',
				'SORT' => 'ASC',
				'ID' => 'ASC',
			])
			// joined values never change: ENTITY_TYPE_ID of a type and INTRANET_CUSTOM_SECTION_ID of a solution
			->setCacheTtl(self::CACHE_TTL)
			->cacheJoins(true)
		;

		if ($this->filter !== null)
		{
			$query->setFilter($this->filter);
		}

		$bindings = [];
		foreach ($query->fetchAll() as $row)
		{
			$bindings[] = [
				'TYPE_ID' => (int)$row['TYPE_ID'],
				'ENTITY_TYPE_ID' => (int)$row['ENTITY_TYPE_ID'],
				'AUTOMATED_SOLUTION_ID' => (int)$row['AUTOMATED_SOLUTION_ID'],
				'INTRANET_CUSTOM_SECTION_ID' => (int)$row['INTRANET_CUSTOM_SECTION_ID'],
				'SORT' => (int)$row['SORT'],
			];
		}

		return (new Result())->setData(['bindings' => $bindings]);
	}
}
