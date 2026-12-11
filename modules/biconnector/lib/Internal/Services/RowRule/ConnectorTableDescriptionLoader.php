<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

use Bitrix\BIConnector\Manager;
use Bitrix\Main\SystemException;

/**
 * Description of one table where a description that failed to load must not pass for a table without fields.
 *
 * Builds the one table by its name, not the whole catalog: the sources answer the named event with that table
 * only. The name of the table is not read here, so it is not loaded. A table no source answers for is absent:
 * its cells narrow to nothing, which is closed as well.
 */
final class ConnectorTableDescriptionLoader implements TableDescriptionLoaderInterface
{
	private const SERVICE_ID = 'superset';

	/**
	 * @throws SystemException When the service that describes the tables is not built.
	 */
	public function load(string $tableCode): ?array
	{
		$service = Manager::getInstance()->createService(self::SERVICE_ID);
		if ($service === null)
		{
			throw new SystemException('The description of the table is not loaded');
		}

		$connector = $service->getDataSourceConnector($tableCode);
		if ($connector === null)
		{
			return null;
		}

		// GROUP decides which fields a condition applies to, as it does for the catalog loader.
		return [
			'FIELDS' => $connector->rawInfo['FIELDS'] ?? [],
			'GROUP' => $connector->rawInfo['GROUP'] ?? [],
		];
	}
}
