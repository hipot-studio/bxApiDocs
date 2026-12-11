<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Access\Service\TableCatalogService;

/**
 * The names of the tables of the catalog the links are read and explained with.
 */
class TableTitleReader
{
	/**
	 * @return array<string, string> Code of every table of the catalog to its name, read once per request.
	 */
	public function getTitles(): array
	{
		return TableCatalogService::getTableTitles();
	}
}
