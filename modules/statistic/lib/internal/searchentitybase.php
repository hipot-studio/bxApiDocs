<?php

namespace Bitrix\Statistic\Internal;

use Bitrix\Main\ORM\Data\DataManager;

/**
 * Base entity for the b_stat_searcher* table family.
 *
 * The statistic module is old-kernel and may live on a dedicated DB connection.
 * The connection is resolved from CDatabase::GetModuleConnection('statistic') so
 * ORM writes land in the same connection legacy code uses.
 */
abstract class SearchEntityBase extends DataManager
{
	public static function getConnectionName()
	{
		$db = \CDatabase::GetModuleConnection('statistic');
		$conn = $db->getConnection();
		$conf = $conn->getConfiguration();

		return $conf['name'] ?? '';
	}

	public static function isCacheable(): bool
	{
		return false;
	}
}
