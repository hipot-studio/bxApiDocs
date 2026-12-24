<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Provider\Params\Record;

use Bitrix\Main\ORM\Query\Filter\ConditionTree;

final class FilterGroup
{
	/**
	 * @param list<self|array{FieldsEnum::UserId|FieldsEnum::RecordedStartTimestamp, ?int, ?int}> $conditions
	 */
	public function __construct(
		private readonly array $conditions,
		private readonly bool $matchAny,
		private readonly bool $negative,
	)
	{
	}

	public function prepareFilter(): ConditionTree
	{
		$tree = new ConditionTree();
		$tree->logic($this->matchAny ? ConditionTree::LOGIC_OR : ConditionTree::LOGIC_AND);
		$tree->negative($this->negative);

		foreach ($this->conditions as $condition)
		{
			if ($condition instanceof self)
			{
				$tree->where($condition->prepareFilter());

				continue;
			}

			[$field, $from, $to] = $condition;
			$column = $field->toOrmField();
			if ($from !== null && $from === $to)
			{
				$tree->where($column, $from);

				continue;
			}

			$range = new ConditionTree();
			if ($from !== null)
			{
				$range->where($column, '>=', $from);
			}
			if ($to !== null)
			{
				$range->where($column, '<=', $to);
			}

			$tree->where($range);
		}

		return $tree;
	}

	public function matches(int $userId, ?int $startTime): bool
	{
		foreach ($this->conditions as $condition)
		{
			if ($condition instanceof self)
			{
				$matches = $condition->matches($userId, $startTime);
			}
			else
			{
				[$field, $from, $to] = $condition;
				$value = $field === FieldsEnum::UserId ? $userId : $startTime;
				$matches = $value !== null
					&& ($from === null || $value >= $from)
					&& ($to === null || $value <= $to);
			}

			if ($matches === $this->matchAny)
			{
				return $matches !== $this->negative;
			}
		}

		return $this->matchAny === $this->negative;
	}
}
