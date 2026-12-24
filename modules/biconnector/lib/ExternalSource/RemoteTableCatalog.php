<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\ExternalSource;

use Bitrix\BIConnector\ExternalSource\Access\SourceAccessGuard;
use Bitrix\Main\Application;
use Bitrix\Main\Result;

class RemoteTableCatalog
{
	/**
	 * @param bool $fresh Reads the source past a cache that lacks the table named by $searchString, for a table
	 *     that may have been created after the cache was filled.
	 */
	public function search(int $actorId, Type $type, int $sourceId, ?string $searchString, bool $fresh = false): Result
	{
		// Cached tables were read with stored credentials, so access must precede the cache.
		$accessError = SourceAccessGuard::checkUse($sourceId, $actorId);
		if ($accessError)
		{
			return (new Result())->addError($accessError);
		}

		$cacheKey = "biconnector_external_tables_query_{$sourceId}_{$searchString}";
		$cacheManager = Application::getInstance()->getManagedCache();
		if ($cacheManager->read(3600, $cacheKey))
		{
			$cached = $cacheManager->get($cacheKey);
			if (!$fresh || $this->hasTable($cached, $searchString))
			{
				return (new Result())->setData($cached);
			}
		}

		$result = $this->createSource($type, $sourceId)->getEntityList($searchString);
		if ($result->isSuccess())
		{
			$cacheManager->set($cacheKey, $result->getData());
		}

		return $result;
	}

	protected function createSource(Type $type, int $sourceId): Source\Base
	{
		return Source\Factory::getSource($type, $sourceId);
	}

	private function hasTable(mixed $tables, ?string $tableId): bool
	{
		foreach (is_array($tables) ? $tables : [] as $table)
		{
			if (is_array($table) && (string)($table['ID'] ?? '') === $tableId)
			{
				return true;
			}
		}

		return false;
	}
}
