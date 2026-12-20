<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message;

use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

final class MessageSearchConditions
{
	private array $conditions = [];

	public function add(ConditionTree $condition): void
	{
		$this->conditions[] = $condition;
	}

	public function getFilter(): ConditionTree
	{
		$filter = Query::filter();
		foreach ($this->conditions as $condition)
		{
			$filter->where($condition);
		}

		return $filter;
	}
}
