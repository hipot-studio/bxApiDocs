<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Access;

use Bitrix\AiAssistant\RequestTemplate\Enum\TemplateType;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

/**
 * The one place that answers which catalog records a user is allowed to see: a published system
 * record or an own personal record.
 *
 * Every read path goes through it - the catalog, the search, get, the favorites and the run
 * counters - so that a record hidden in one of them is hidden in all of them.
 */
final class VisibilityScope
{
	/**
	 * @param string $fieldPrefix the path to the record for a query that starts elsewhere,
	 *                            e.g. 'TEMPLATE.' for the usage table joined to the record
	 */
	public function buildCondition(int $userId, string $fieldPrefix = ''): ConditionTree
	{
		$visible = Query::filter()->logic(ConditionTree::LOGIC_OR);
		$visible->where($this->systemCondition($fieldPrefix));

		// A guest owns nothing: without the guard OWNER_ID = 0 would hand them every system record
		// a second time, now as a personal one that update and delete treat as their own.
		if ($userId > 0)
		{
			$visible->where($this->personalCondition($userId, $fieldPrefix));
		}

		return $visible;
	}

	private function systemCondition(string $fieldPrefix): ConditionTree
	{
		return Query::filter()
			->where($fieldPrefix . 'TYPE', TemplateType::System->value)
			->where($fieldPrefix . 'IS_ACTIVE', true)
		;
	}

	private function personalCondition(int $userId, string $fieldPrefix): ConditionTree
	{
		return Query::filter()
			->where($fieldPrefix . 'TYPE', TemplateType::Personal->value)
			->where($fieldPrefix . 'OWNER_ID', $userId)
		;
	}
}
