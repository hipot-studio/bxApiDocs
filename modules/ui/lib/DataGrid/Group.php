<?php

namespace Bitrix\UI\DataGrid;

/**
 * A group of the rows sharing a value of the field they are grouped by. The rows of a group come apart, page by
 * page, by the query narrowed to it ({@see Query::$group}).
 */
final class Group
{
	/**
	 * @param string $key the value as the source tells the groups apart, '' for the rows without a value
	 * @param mixed $value the value as a cell of the field shows it (see {@see Value}), null for no value
	 * @param int $count the rows of the group
	 * @param array<string, mixed> $aggregates the totals of the group by the ids of their fields, as cells show them
	 */
	public function __construct(
		public readonly string $key,
		public readonly mixed $value,
		public readonly int $count,
		public readonly array $aggregates = [],
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'key' => $this->key,
			'value' => $this->value,
			'count' => $this->count,
		];

		if (!empty($this->aggregates))
		{
			$result['aggregates'] = $this->aggregates;
		}

		return $result;
	}
}
