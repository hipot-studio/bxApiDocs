<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository\Template\List\QueryBuilder;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Tasks\Internals\Task\Template\TemplateTagTable;

class TagListFilterModifier extends BaseFilterModifier
{
	public function modify(Query $query): Query
	{
		$tagOperator = match ($this->operator)
		{
			'=', '!=' => '=',
			'like' => 'like',
			'in' => 'in',
			default => throw new ArgumentException(sprintf(
				'Operator "%s" is not supported for template tags',
				$this->operator,
			)),
		};

		$subQuery = TemplateTagTable::query()
			->setSelect(['TEMPLATE_ID'])
			->where('NAME', $tagOperator, $this->value)
		;

		return $this->operator === '!='
			? $query->whereNotIn('ID', $subQuery)
			: $query->whereIn('ID', $subQuery);
	}
}
