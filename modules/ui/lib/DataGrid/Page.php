<?php

namespace Bitrix\UI\DataGrid;

final class Page
{
	/**
	 * @param Row[] $rows
	 * @param int|null $totalCount the rows of the list; required when the query asks for it ({@see Query::$withTotal})
	 * @param bool|null $hasMore there are rows after the page; the client counts it from the total without it
	 */
	public function __construct(
		public readonly array $rows,
		public readonly ?int $totalCount = null,
		public readonly ?bool $hasMore = null,
	)
	{
	}

	/**
	 * The page of the items a source fetched with {@see Query::getFetchLimit()}: an item past the page tells
	 * that there is more and is left out.
	 *
	 * @param array $items the rows, or the items $buildRows makes them of: the one past the page is not built
	 * @param int|null $totalCount the count of the list, when the query asks for it
	 * @param (\Closure(array): Row[])|null $buildRows
	 */
	public static function fromRows(
		array $items,
		Query $query,
		?int $totalCount = null,
		?\Closure $buildRows = null,
	): self
	{
		$items = array_values($items);
		$hasMore = count($items) > $query->pageSize;
		$items = array_slice($items, 0, $query->pageSize);

		return new self($buildRows === null ? $items : $buildRows($items), $totalCount, $hasMore);
	}

	public function toArray(): array
	{
		$result = [
			'rows' => array_map(static fn(Row $row) => $row->toArray(), $this->rows),
		];

		if ($this->totalCount !== null)
		{
			$result['totalCount'] = $this->totalCount;
		}

		if ($this->hasMore !== null)
		{
			$result['hasMore'] = $this->hasMore;
		}

		return $result;
	}
}
