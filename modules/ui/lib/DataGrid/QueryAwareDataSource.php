<?php

namespace Bitrix\UI\DataGrid;

/**
 * A data source that takes the columns the client shows and the parameters of its page for a row,
 * a change or a cell action as well, the way a list gets them with its query, and answers with
 * a row of the same columns.
 */
interface QueryAwareDataSource extends DataSource
{
	public function useQuery(Query $query): void;
}
