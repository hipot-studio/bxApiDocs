<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template;

use Bitrix\Main\Application;
use Bitrix\Tasks\Internals\Task\TemplateTable;

class TemplateRowLock
{
	public function lock(int $templateId): void
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableName = $sqlHelper->quote(TemplateTable::getTableName());
		$idField = $sqlHelper->quote('ID');

		$connection->queryExecute(sprintf(
			'UPDATE %s SET %s = %s WHERE %s = %d',
			$tableName,
			$idField,
			$idField,
			$idField,
			$templateId,
		));
	}
}
