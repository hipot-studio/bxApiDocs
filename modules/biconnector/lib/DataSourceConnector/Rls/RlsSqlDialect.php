<?php

namespace Bitrix\BIConnector\DataSourceConnector\Rls;

use Bitrix\Main\DB;

/**
 * SQL dialects the condition on the rows can be compiled to.
 */
enum RlsSqlDialect: string
{
	case Mysql = 'mysql';
	case Pgsql = 'pgsql';
	case Clickhouse = 'clickhouse';

	/**
	 * @return self|null Null for a connection whose dialect is not known: the condition cannot be applied to it.
	 */
	public static function fromConnection(DB\Connection $connection): ?self
	{
		$type = $connection->getType();

		return is_string($type) ? self::tryFrom($type) : null;
	}
}
