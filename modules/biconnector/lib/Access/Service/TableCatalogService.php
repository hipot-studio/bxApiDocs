<?php

namespace Bitrix\BIConnector\Access\Service;

use Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetTable;
use Bitrix\BIConnector\ExternalSource\SupersetServiceIntegration;
use Bitrix\BIConnector\Manager;
use Bitrix\BIConnector\Service;

/**
 * The only read point of the table catalog for the rights subsystem.
 *
 * The catalog is built by an event over every module that declares datasets, so the snapshot is
 * taken once per request. Two readers live in different classes — the data of the group popup in
 * the rights component and the refusal text of group deletion in its ajax action — hence a service
 * rather than the same reading written twice.
 */
final class TableCatalogService
{
	private const CACHE_TTL = 3600;

	/** @var array<string, string>|null */
	private static ?array $tableTitles = null;

	/** @var array<string, true>|null */
	private static ?array $userTableCodes = null;

	/**
	 * Returns the name of every table of the catalog.
	 *
	 * A row of the catalog carries the technical code first and the human-readable name next. When
	 * the row carries no name of its own — the description of the table lands there instead — the
	 * code itself becomes the name: a row of the popup always has something to show.
	 *
	 * @return array<string, string> Technical code of the table to its name.
	 */
	public static function getTableTitles(): array
	{
		if (self::$tableTitles === null)
		{
			self::$tableTitles = self::loadTableTitles();
		}

		return self::$tableTitles;
	}

	/**
	 * Tells a table made by a person from a table of the product.
	 *
	 * A dataset of an external source is named by the one who created it and lands in the catalog
	 * under that very name, so the list of those names is the whole difference between the two kinds.
	 *
	 * @param string $tableCode
	 *
	 * @return bool
	 */
	public static function isUserTable(string $tableCode): bool
	{
		if (self::$userTableCodes === null)
		{
			self::$userTableCodes = self::loadUserTableCodes();
		}

		return isset(self::$userTableCodes[$tableCode]);
	}

	/**
	 * Which of these codes exist behind the bindings, as the grid of the table groups knows them.
	 *
	 * A binding outlives the table it names: some are written for a code the catalog of this portal never
	 * publishes, and some stay behind a dataset that has been deleted. Whoever counts the tables of a group
	 * counts these codes, so the count matches the tables the opened group shows.
	 *
	 * Callers pass the codes of all their groups at once and not of one group at a time: the catalog is
	 * memoized for the hit by SupersetServiceIntegration, and the datasets are one query of a single
	 * column. The datasets are read directly and not through the catalog because the grid reads them
	 * that way: a dataset the catalog refused to publish still keeps its row. Only the codes the catalog
	 * does not publish are looked up among the datasets, row by row.
	 *
	 * @param string[] $tableCodes Composition of the groups.
	 *
	 * @return array<string, true>
	 */
	public static function getExistingTableCodes(array $tableCodes): array
	{
		if ($tableCodes === [])
		{
			return [];
		}

		$catalogCodes = [];
		foreach (SupersetServiceIntegration::getTableList() as $tableCode)
		{
			$catalogCodes[(string)$tableCode] = true;
		}

		$existingCodes = [];
		$datasetCodes = [];
		foreach ($tableCodes as $tableCode)
		{
			if (isset($catalogCodes[$tableCode]))
			{
				$existingCodes[$tableCode] = true;
			}
			else
			{
				$datasetCodes[] = $tableCode;
			}
		}

		if ($datasetCodes === [])
		{
			return $existingCodes;
		}

		$datasetResult = ExternalDatasetTable::query()
			->setSelect(['NAME'])
			->whereIn('NAME', $datasetCodes)
			->exec()
		;
		while ($datasetRow = $datasetResult->fetch())
		{
			$existingCodes[(string)$datasetRow['NAME']] = true;
		}

		return $existingCodes;
	}

	/**
	 * The service the catalog is read from. Its connectors are built by one round of the events of the data
	 * sources, so whoever reads the descriptions of the tables of the catalog in the same request takes this
	 * service and not a new one: the round is not made twice.
	 *
	 * @return Service|null
	 */
	public static function getService(): ?Service
	{
		return Manager::getInstance()->getSupersetService();
	}

	/**
	 * @return void
	 */
	public static function clearCache(): void
	{
		self::$tableTitles = null;
		self::$userTableCodes = null;
		SupersetServiceIntegration::clearCache();

		ExternalDatasetTable::cleanCache();
	}

	/**
	 * @return array<string, string>
	 */
	private static function loadTableTitles(): array
	{
		$titles = [];
		foreach (SupersetServiceIntegration::getTableRows() as [$tableCode, $verboseName])
		{
			$tableCode = (string)$tableCode;
			if ($tableCode === '')
			{
				continue;
			}

			$titles[$tableCode] = is_string($verboseName) && $verboseName !== '' ? $verboseName : $tableCode;
		}

		return $titles;
	}

	/**
	 * @return array<string, true>
	 */
	private static function loadUserTableCodes(): array
	{
		$codes = [];

		$datasets = ExternalDatasetTable::getList([
			'select' => ['NAME'],
			'cache' => ['ttl' => self::CACHE_TTL],
		]);
		while ($dataset = $datasets->fetch())
		{
			$name = (string)$dataset['NAME'];
			if ($name !== '')
			{
				$codes[$name] = true;
			}
		}

		return $codes;
	}
}
