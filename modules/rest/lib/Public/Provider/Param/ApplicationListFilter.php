<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Provider\Param;

use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Provider\Params\FilterInterface;
use Bitrix\Rest\AppTable;

final readonly class ApplicationListFilter implements FilterInterface
{
	public function __construct(
		public ?bool $active = null,
		public ?bool $installed = null,
		public ?array $codes = null,
		public array $excludedCodes = [],
	)
	{
		foreach ([$codes ?? [], $excludedCodes] as $list)
		{
			if (!array_is_list($list))
			{
				throw new \InvalidArgumentException('Application codes must be a list.');
			}
			foreach ($list as $code)
			{
				if (!is_string($code))
				{
					throw new \InvalidArgumentException('Application codes must be strings.');
				}
			}
		}
	}

	public function prepareFilter(): ConditionTree
	{
		$filter = Query::filter()->whereNot('STATUS', AppTable::STATUS_LOCAL);
		if ($this->active !== null)
		{
			$filter->where('ACTIVE', $this->active ? 'Y' : 'N');
		}
		if ($this->installed !== null)
		{
			$filter->where('INSTALLED', $this->installed ? 'Y' : 'N');
		}
		if ($this->codes === [])
		{
			$filter->where('ID', 0);
		}
		elseif ($this->codes !== null)
		{
			$filter->whereIn('CODE', $this->codes);
		}
		if ($this->excludedCodes !== [])
		{
			$filter->whereNotIn('CODE', $this->excludedCodes);
		}

		return $filter;
	}
}
