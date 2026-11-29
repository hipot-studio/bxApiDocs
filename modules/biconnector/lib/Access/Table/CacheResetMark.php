<?php

namespace Bitrix\BIConnector\Access\Table;

use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Event;

final class CacheResetMark
{
	private const MODULE_ID = 'biconnector';
	private const TABLE_NAME = 'b_option';

	public static function raise(string $name, float $time): void
	{
		$value = self::format($time);
		$name = mb_strtolower($name);
		$connection = Application::getConnection();
		[$sql] = $connection->getSqlHelper()->prepareMerge(
			self::TABLE_NAME,
			['MODULE_ID', 'NAME'],
			[
				'MODULE_ID' => self::MODULE_ID,
				'NAME' => $name,
				'VALUE' => $value,
			],
			[
				'VALUE' => new SqlExpression("GREATEST(COALESCE(?#.?#, ''), ?s)", self::TABLE_NAME, 'VALUE', $value),
			],
		);
		$connection->queryExecute($sql);

		ModuleOptionCache::reset(self::MODULE_ID);

		ModuleOptionCache::loadModuleTriggers(self::MODULE_ID);
		(new Event('main', 'OnAfterSetOption_' . $name, ['value' => $value]))->send();
		(new Event('main', 'OnAfterSetOption', [
			'moduleId' => self::MODULE_ID,
			'name' => $name,
			'value' => $value,
			'siteId' => '',
		]))->send();
	}

	public static function readStored(array $names): array
	{
		if ($names === [])
		{
			return [];
		}

		$marks = array_fill_keys($names, 0.0);
		$namesByStoredName = [];
		foreach ($names as $name)
		{
			$namesByStoredName[mb_strtolower($name)] = $name;
		}

		$connectionPool = Application::getInstance()->getConnectionPool();
		$connectionPool->useMasterOnly(true);
		try
		{
			$connection = Application::getConnection();
			$helper = $connection->getSqlHelper();
			$storedNames = implode(', ', array_map(
				static fn(string $name): string => "'" . $helper->forSql($name) . "'",
				array_keys($namesByStoredName),
			));
			$rows = $connection->query(
				'SELECT NAME, VALUE FROM ' . self::TABLE_NAME
				. " WHERE MODULE_ID = '" . self::MODULE_ID . "' AND NAME IN ({$storedNames})"
			);
			while ($row = $rows->fetch())
			{
				$name = $namesByStoredName[mb_strtolower((string)$row['NAME'])] ?? null;
				if ($name !== null)
				{
					$marks[$name] = max(0.0, (float)$row['VALUE']);
				}
			}
		}
		finally
		{
			$connectionPool->useMasterOnly(false);
		}

		return $marks;
	}

	public static function format(float $time): string
	{
		return number_format($time, 4, '.', '');
	}
}
