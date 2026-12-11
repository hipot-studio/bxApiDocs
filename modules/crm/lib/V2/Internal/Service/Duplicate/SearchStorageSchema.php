<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchTableFactory;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;

final class SearchStorageSchema implements SearchStorageSchemaInterface
{
	private const MAX_TYPE_ID = 2147483647;
	private const FAMILIES = ['key', 'bucket', 'group', 'group_member'];
	private const UNSUPPORTED_TYPE_IDS = [EntityType::LEAD, EntityType::CONTACT, EntityType::COMPANY];

	public function isTypeAvailable(int $typeId): bool
	{
		if (!$this->isValidTypeId($typeId) || in_array($typeId, self::UNSUPPORTED_TYPE_IDS, true))
		{
			return false;
		}

		if (EntityType::isPossibleSmartProcessTypeId($typeId))
		{
			return TypeTable::getByEntityTypeId($typeId)->fetch() !== false;
		}

		return EntityType::isValid($typeId) && Container::getInstance()->getFactory($typeId) !== null;
	}

	public function exists(int $typeId): bool
	{
		if (!$this->isValidTypeId($typeId))
		{
			return false;
		}

		$connection = $this->getConnection();
		foreach (self::FAMILIES as $family)
		{
			$tableName = SearchTableFactory::tableNameForType($typeId, $family);
			if (!$connection->isTableExists($tableName))
			{
				return false;
			}
		}

		return true;
	}

	public function prepare(int $typeId): void
	{
		if (!$this->isValidTypeId($typeId))
		{
			throw new \Bitrix\Main\ArgumentException('Duplicate search type ID must fit a positive signed INT');
		}
		if (!$this->isTypeAvailable($typeId))
		{
			throw new \Bitrix\Main\ArgumentException('Duplicate search type is unavailable');
		}

		$connection = $this->getConnection();
		foreach (self::FAMILIES as $family)
		{
			$dataClass = SearchTableFactory::forType($typeId, $family);
			$tableName = $dataClass::getTableName();
			if (!$connection->isTableExists($tableName))
			{
				$dataClass::getEntity()->createDbTable();
			}

			foreach (SearchTableFactory::indexDefinitions($typeId, $family, $connection) as [$indexName, $columns, $unique])
			{
				if (!$connection->isIndexExists($tableName, $columns))
				{
					$connection->createIndex(
						$tableName,
						$indexName,
						$columns,
						null,
						$unique ? Connection::INDEX_UNIQUE : null,
					);
				}
			}
		}
	}

	public function drop(int $typeId): void
	{
		if (!$this->isValidTypeId($typeId))
		{
			throw new \Bitrix\Main\ArgumentException('Duplicate search type ID must fit a positive signed INT');
		}

		$connection = $this->getConnection();
		foreach (self::FAMILIES as $family)
		{
			$tableName = SearchTableFactory::tableNameForType($typeId, $family);
			if ($connection->isTableExists($tableName))
			{
				$connection->dropTable($tableName);
			}
		}
	}

	private function getConnection(): Connection
	{
		return Application::getConnection();
	}

	private function isValidTypeId(int $typeId): bool
	{
		return $typeId > 0 && $typeId <= self::MAX_TYPE_ID;
	}
}
