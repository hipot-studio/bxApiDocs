<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\SystemException;
use Closure;
use Throwable;

class TemplateRelationLock
{
	private const TEMPLATE_LOCK_PREFIX = 'tasks.template.relation.template.';
	private const TASK_LOCK_PREFIX = 'tasks.template.relation.task.';
	private const LOCK_TIMEOUT = 10;

	private readonly Connection $connection;

	public function __construct(?Connection $connection = null)
	{
		$this->connection = $connection ?? Application::getConnection();
	}

	public function wrap(array $templateIds, array $taskIds, Closure $operation): mixed
	{
		$lockNames = $this->getLockNames($templateIds, $taskIds);
		if ($lockNames === [])
		{
			throw new SystemException('Template relation lock requires affected entity identifiers.');
		}

		$acquiredLockNames = [];
		try
		{
			foreach ($lockNames as $lockName)
			{
				if (!$this->connection->lock($lockName, self::LOCK_TIMEOUT))
				{
					throw new SystemException('Unable to acquire the template relation lock.');
				}

				$acquiredLockNames[] = $lockName;
			}

			return $operation();
		}
		finally
		{
			foreach (array_reverse($acquiredLockNames) as $lockName)
			{
				try
				{
					$this->connection->unlock($lockName);
				}
				catch (Throwable)
				{
				}
			}
		}
	}

	private function getLockNames(array $templateIds, array $taskIds): array
	{
		$lockNames = [
			...$this->mapIdsToLockNames($templateIds, self::TEMPLATE_LOCK_PREFIX),
			...$this->mapIdsToLockNames($taskIds, self::TASK_LOCK_PREFIX),
		];
		sort($lockNames, SORT_STRING);

		return $lockNames;
	}

	private function mapIdsToLockNames(array $ids, string $prefix): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		$ids = array_filter($ids, static fn (int $id): bool => $id > 0);

		return array_map(static fn (int $id): string => $prefix . $id, $ids);
	}
}
