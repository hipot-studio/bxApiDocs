<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

use Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetTable;
use Bitrix\BIConnector\ExternalSource\Type;

/**
 * Source type of an external table by its code.
 */
class ExternalTableTypeReader
{
	/**
	 * @param string $tableCode
	 *
	 * @return Type|null Null for a table that is not an external dataset.
	 */
	public function getType(string $tableCode): ?Type
	{
		$dataset = ExternalDatasetTable::getList([
			'select' => ['TYPE'],
			'filter' => ['=NAME' => $tableCode],
			'limit' => 1,
		])->fetch();

		return is_array($dataset) ? Type::tryFrom((string)$dataset['TYPE']) : null;
	}

	/**
	 * @param string[] $tableCodes
	 *
	 * @return array<string, Type> Source type of the external tables among them, by table code.
	 */
	public function getTypes(array $tableCodes): array
	{
		if ($tableCodes === [])
		{
			return [];
		}

		$datasets = ExternalDatasetTable::getList([
			'select' => ['NAME', 'TYPE'],
			'filter' => ['@NAME' => $tableCodes],
		]);

		$types = [];
		while ($dataset = $datasets->fetch())
		{
			$type = Type::tryFrom((string)$dataset['TYPE']);
			if ($type !== null)
			{
				$types[(string)$dataset['NAME']] = $type;
			}
		}

		return $types;
	}

	/**
	 * @param string[] $tableCodes
	 *
	 * @return array<string, string> Raw source type of the external datasets among them, by table code,
	 *     including the types that Type does not know.
	 */
	public function getRawTypes(array $tableCodes): array
	{
		if ($tableCodes === [])
		{
			return [];
		}

		$datasets = ExternalDatasetTable::getList([
			'select' => ['NAME', 'TYPE'],
			'filter' => ['@NAME' => $tableCodes],
		]);

		$types = [];
		while ($dataset = $datasets->fetch())
		{
			$types[(string)$dataset['NAME']] = (string)$dataset['TYPE'];
		}

		return $types;
	}
}
