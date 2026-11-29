<?php

namespace Bitrix\Superset\Internal\Services;

use Bitrix\Main\Result;
use Bitrix\Superset\Internal\Connector\SupersetInstance;
use Bitrix\Superset\Internal\Entities\Server;
use Bitrix\Superset\Internal\Support\InstanceUnavailableStatus;

class CreateFilterDataset
{
	private Server $server;
	private SupersetInstance $connector;

	public function __construct(Server $server, ?SupersetInstance $connector = null)
	{
		$this->server = $server;
		$this->connector = $connector ?? new SupersetInstance($server);
	}

	public function run(array $tables = []): Result
	{
		$result = new Result();
		$availableTablesMap = self::prepareAvailableTablesMap($tables);

		$databaseIdResult = $this->getDatabaseId();
		if (!$databaseIdResult->isSuccess())
		{
			$result->addErrors($databaseIdResult->getErrors());

			return $result;
		}

		$buildData = [];
		$databaseId = (int)$databaseIdResult->getData()['id'];

		foreach (FilterDatasetCatalog::getAll() as $dataset)
		{
			if (!self::isDatasetAvailableByTableList($dataset, $availableTablesMap))
			{
				continue;
			}

			$builder = new DatasetBuilder($this->connector);
			$buildResult = $builder
				->setDatabaseId($databaseId)
				->setSchema($dataset['schema'])
				->setTableName($dataset['table_name'])
				->setSql($dataset['sql'])
				->setOwners($dataset['owners'])
				->build()
			;

			if ($buildResult->isSuccess())
			{
				$buildData[$dataset['table_name']] = $buildResult->getData();
			}
			elseif (InstanceUnavailableStatus::isReportedBy($buildResult))
			{
				$unavailableResult = new Result();
				$unavailableResult->addErrors($buildResult->getErrors());
				$unavailableResult->addErrors($result->getErrors());
				$unavailableResult->setData($buildData);

				return $unavailableResult;
			}
			else
			{
				$result->addErrors($buildResult->getErrors());
			}
		}

		$result->setData($buildData);

		return $result;
	}

	private static function isDatasetAvailableByTableList(array $dataset, array $availableTablesMap): bool
	{
		if (empty($availableTablesMap))
		{
			return true;
		}

		$requiredTables = $dataset['source_tables'] ?? [];
		foreach ($requiredTables as $requiredTable)
		{
			if (!isset($availableTablesMap[$requiredTable]))
			{
				return false;
			}
		}

		return true;
	}

	private static function prepareAvailableTablesMap(array $tables): array
	{
		$normalizedTables = array_values(
			array_filter(
				array_unique(array_map('strval', $tables)),
				static fn(string $tableName): bool => $tableName !== ''
			)
		);

		return array_fill_keys($normalizedTables, true);
	}

	private function getDatabaseId(): Result
	{
		return (new DatabaseService($this->server, $this->connector))->getTrinoDatabaseId();
	}
}
