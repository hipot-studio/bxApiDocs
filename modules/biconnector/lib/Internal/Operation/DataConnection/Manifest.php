<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

final readonly class Manifest
{
	public function __construct(public array $tables, public bool $acceptedTruncation = false)
	{
	}

	public static function bodyHash(array $body): string
	{
		return hash('sha256', Json::encode(DataConnectionArgumentContract::canonicalize($body)));
	}

	public function normalize(array $schema, \Closure $isNameTaken, bool $isCsv = false): Result
	{
		$valid = DataConnectionArgumentContract::validate('biconnector.connection.prepare', [
			'resourceRef' => ['kind' => 'external', 'sourceId' => 1],
			'manifest' => ['tables' => $this->tables, 'acceptedTruncation' => $this->acceptedTruncation],
			'tableGroupIds' => [1],
		]);
		if (!$valid->isSuccess())
		{
			return $valid;
		}
		if ($isCsv && (count($this->tables) !== 1 || count($schema) !== 1))
		{
			return $this->invalid();
		}
		$liveTables = array_column($schema, null, 'externalTableId');
		$tables = [];
		$selectedTables = [];
		$names = [];
		foreach ($this->tables as $table)
		{
			$code = $table['externalTableId'];
			if (!isset($liveTables[$code]) || isset($selectedTables[$code]) || $table['fields'] === [])
			{
				return $this->invalid();
			}
			$selectedTables[$code] = true;
			if ($isCsv && !self::matchesCsvFields($table['fields'], $liveTables[$code]['fields']))
			{
				return $this->invalid();
			}
			$liveFields = $isCsv ? [] : array_column($liveTables[$code]['fields'], null, 'externalCode');
			$fieldNames = [];
			$fieldCodes = [];
			foreach ($table['fields'] as $field)
			{
				if (
					isset($fieldNames[$field['name']])
					|| (!$isCsv && (!isset($liveFields[$field['externalCode']]) || isset($fieldCodes[$field['externalCode']])))
				)
				{
					return $this->invalid();
				}
				$fieldNames[$field['name']] = true;
				if (!$isCsv)
				{
					$fieldCodes[$field['externalCode']] = true;
				}
			}
			$base = str_starts_with($table['name'], 'biconnector_')
				? substr($table['name'], 12) : $table['name'];
			$name = 'biconnector_' . substr($base, 0, 18);
			$suffix = 0;
			while (isset($names[$name]) || $isNameTaken($name))
			{
				$ending = '_' . ++$suffix;
				$name = 'biconnector_' . substr($base, 0, 18 - strlen($ending)) . $ending;
			}
			$names[$name] = true;
			$table['name'] = $name;
			$tables[] = $table;
		}

		return $tables === [] ? $this->invalid() : (new Result())->setData(['tables' => $tables]);
	}

	public static function matchesCsvFields(array $fields, array $schema): bool
	{
		if (count($fields) !== count($schema))
		{
			return false;
		}
		foreach ($fields as $index => $field)
		{
			if ((string)$field['externalCode'] !== (string)$schema[$index]['externalCode'])
			{
				return false;
			}
		}

		return true;
	}

	private function invalid(): Result
	{
		return (new Result())->addError(new Error('Manifest is invalid.', DataConnectionError::ERROR_INVALID_ARGUMENT));
	}

	public function hash(array $tableGroupIds, array $limitations, string $schemaFingerprint): string
	{
		sort($tableGroupIds, SORT_NUMERIC);

		return hash('sha256', Json::encode(DataConnectionArgumentContract::canonicalize([
			'tables' => $this->tables,
			'acceptedTruncation' => $this->acceptedTruncation,
			'tableGroupIds' => $tableGroupIds,
			'limitations' => $limitations,
			'schemaFingerprint' => $schemaFingerprint,
		])));
	}
}
