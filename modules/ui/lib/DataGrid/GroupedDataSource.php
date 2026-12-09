<?php

namespace Bitrix\UI\DataGrid;

/**
 * A source that groups its rows by the values of its groupable fields ({@see Field::$groupable}): the groups of
 * a query by {@see Query::$grouping}, and the rows of a group by the query narrowed to {@see Query::$group}.
 */
interface GroupedDataSource extends DataSource
{
	/**
	 * A page of the groups of the rows of the query in the order of their values, the rows without a value
	 * last. The page and its size are those of the groups.
	 */
	public function fetchGroups(Query $query): GroupPage;
}
