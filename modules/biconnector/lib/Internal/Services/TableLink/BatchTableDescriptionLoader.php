<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Access\Service\TableCatalogService;
use Bitrix\BIConnector\Internal\Services\RowRule\TableDescriptionLoaderInterface;

/**
 * The descriptions of CatalogTableDescriptionLoader for many tables at once, each loaded once for the life of the
 * instance, an absent table included.
 *
 * The catalog loader creates a service and asks it for a connector on every table, and for a dataset of an external
 * source every such question reads the whole list of the external datasets again. Here every table is described by
 * the connectors of the service of the catalog: the titles of the tables are read from the same connectors, so the
 * descriptions add no reads of their own.
 */
final class BatchTableDescriptionLoader implements TableDescriptionLoaderInterface
{
	/** @var array<string, array|null> */
	private array $descriptions = [];

	/**
	 * Loads the descriptions of the tables not loaded yet.
	 *
	 * @param string[] $tableCodes
	 */
	public function preload(array $tableCodes): void
	{
		$notLoaded = [];
		foreach ($tableCodes as $tableCode)
		{
			$tableCode = (string)$tableCode;
			if (!array_key_exists($tableCode, $this->descriptions))
			{
				$notLoaded[$tableCode] = true;
			}
		}

		// Nothing to describe: the catalog is not built for it.
		if (empty($notLoaded))
		{
			return;
		}

		$titles = TableCatalogService::getTableTitles();

		$missing = [];
		foreach (array_keys($notLoaded) as $tableCode)
		{
			$tableCode = (string)$tableCode;
			if (!isset($titles[$tableCode]))
			{
				$this->descriptions[$tableCode] = null;

				continue;
			}

			$missing[] = $tableCode;
		}

		if (empty($missing))
		{
			return;
		}

		// The connectors the titles were read from: the service keeps them for the request.
		$connectors = TableCatalogService::getService()?->getDataSourceConnectors() ?? [];

		foreach ($missing as $tableCode)
		{
			$connector = $connectors[$tableCode] ?? null;

			$this->descriptions[$tableCode] = [
				'NAME' => $titles[$tableCode],
				'FIELDS' => $connector?->rawInfo['FIELDS'] ?? [],
				'GROUP' => $connector?->rawInfo['GROUP'] ?? [],
				'FILTER_FIELDS' => $connector?->rawInfo['FILTER_FIELDS'] ?? [],
			];
		}
	}

	public function load(string $tableCode): ?array
	{
		if (!array_key_exists($tableCode, $this->descriptions))
		{
			$this->preload([$tableCode]);
		}

		return $this->descriptions[$tableCode];
	}
}
