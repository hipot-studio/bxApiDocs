<?php

namespace Bitrix\Crm\Service;

use Bitrix\Main\DB\Connection;

final class PersonPhotoTransactionLevel
{
	/**
	 * Reads the transaction depth without treating an unknown state as an idle connection.
	 *
	 * @param Connection $connection
	 * @return int|null
	 */
	public static function read(Connection $connection): ?int
	{
		try
		{
			if (method_exists($connection, 'getTransactionLevel'))
			{
				$level = $connection->getTransactionLevel();
			}
			elseif (in_array($connection->getType(), ['mysql', 'pgsql'], true))
			{
				// Older supported Main releases do not expose the transaction depth publicly.
				$level = (new \ReflectionProperty($connection, 'transactionLevel'))->getValue($connection);
			}
			else
			{
				return null;
			}

			return is_int($level) && $level >= 0 ? $level : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}
}
