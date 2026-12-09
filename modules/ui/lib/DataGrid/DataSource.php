<?php

namespace Bitrix\UI\DataGrid;

interface DataSource
{
	public function getSchema(): Schema;

	public function fetch(Query $query): Page;
}
