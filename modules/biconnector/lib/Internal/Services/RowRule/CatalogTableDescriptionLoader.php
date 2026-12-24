<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

use Bitrix\BIConnector\Access\Service\TableCatalogService;
use Bitrix\BIConnector\Manager;
use Bitrix\BIConnector\Services\ApacheSuperset;

/**
 * Description of a table of the catalog of BI Builder with its name; a table outside the catalog is absent.
 */
final class CatalogTableDescriptionLoader implements TableDescriptionLoaderInterface
{
	public function load(string $tableCode): ?array
	{
		$titles = TableCatalogService::getTableTitles();
		if (!isset($titles[$tableCode]))
		{
			return null;
		}

		// Built directly: Manager::createService() would switch the service the current request is logged under.
		$connector = (new ApacheSuperset(Manager::getInstance()))->getDataSourceConnector($tableCode);

		return [
			'NAME' => $titles[$tableCode],
			'FIELDS' => $connector?->rawInfo['FIELDS'] ?? [],
			'GROUP' => $connector?->rawInfo['GROUP'] ?? [],
			'FILTER_FIELDS' => $connector?->rawInfo['FILTER_FIELDS'] ?? [],
		];
	}
}
