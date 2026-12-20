<?php

namespace Bitrix\Statistic\Helper;

use Bitrix\Main\DB\Connection;

/**
 * Cross-database date SQL primitives that core SqlHelper does not expose directly.
 *
 * Each method returns an SQL fragment materialized for the current statistic-connection
 * dialect (MySQL or PostgreSQL). Arguments are trusted SQL expressions or field names,
 * not user input, matching the contract of SqlHelper fragment generators.
 */
class DateHelper
{
	/**
	 * Integer day difference $a - $b.
	 */
	public static function dayDiff(string $a, string $b): string
	{
		if (self::isPgSql())
		{
			return '(cast(' . $a . ' as date) - cast(' . $b . ' as date))';
		}

		return '(to_days(' . $a . ') - to_days(' . $b . '))';
	}

	public static function sameDay(string $a, string $b): string
	{
		$sqlHelper = self::getConnection()->getSqlHelper();

		return '(' . $sqlHelper->getDatetimeToDateFunction($a) . ' = ' . $sqlHelper->getDatetimeToDateFunction($b) . ')';
	}

	/**
	 * Weekday with MySQL WEEKDAY semantics: Monday = 0 ... Sunday = 6.
	 */
	public static function weekday(string $d): string
	{
		if (self::isPgSql())
		{
			return '(cast(extract(isodow from ' . $d . ') as int) - 1)';
		}

		return 'weekday(' . $d . ')';
	}

	private static function isPgSql(): bool
	{
		return self::getConnection()->getType() === 'pgsql';
	}

	private static function getConnection(): Connection
	{
		return \CDatabase::GetModuleConnection('statistic')->getConnection();
	}
}
