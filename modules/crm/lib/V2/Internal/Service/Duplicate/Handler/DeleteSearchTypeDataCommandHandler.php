<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Handler;

use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchExclusionTable;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchRunTable;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchTemplateTable;
use Bitrix\Crm\V2\Internal\Service\Duplicate\RunLock;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchStorageSchema;
use Bitrix\Crm\V2\Public\Command\Duplicate\DeleteSearchTypeDataCommand;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/** @internal */
final class DeleteSearchTypeDataCommandHandler
{
	private const LOCK_TIMEOUT = 5;
	private const MAX_TYPE_ID = 2147483647;

	public function __construct(
		private readonly SearchStorageSchema $schema = new SearchStorageSchema(),
		private readonly RunLock $lock = new RunLock(),
	)
	{
	}

	public function handle(DeleteSearchTypeDataCommand $command): Result
	{
		$typeId = $command->getEntityTypeId();
		$result = new Result();
		if (!EntityType::isPossibleSmartProcessTypeId($typeId) || $typeId > self::MAX_TYPE_ID)
		{
			return $result->addError(new Error('', 'DUPLICATE_SEARCH_TYPE_UNKNOWN'));
		}

		$connection = Application::getConnection();
		$lockName = $this->lock->buildTypeStorageLockName($typeId);
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			return $result->addError(new Error('', 'DUPLICATE_SEARCH_QUEUE_BUSY'));
		}

		try
		{
			$pool = Application::getInstance()->getConnectionPool();
			$pool->useMasterOnly(true);
			try
			{
				if (TypeTable::query()
					->setSelect(['ID'])
					->where('ENTITY_TYPE_ID', $typeId)
					->setLimit(1)
					->fetch() !== false)
				{
					return $result->addError(new Error('', 'DUPLICATE_SEARCH_TYPE_STILL_EXISTS'));
				}
			}
			finally
			{
				$pool->useMasterOnly(false);
			}

			SearchRunTable::deleteByFilter(['=ENTITY_TYPE_ID' => $typeId]);
			SearchTemplateTable::deleteByFilter(['=ENTITY_TYPE_ID' => $typeId]);
			SearchExclusionTable::deleteByFilter(['=ENTITY_TYPE_ID' => $typeId]);
			$this->schema->drop($typeId);

			return $result;
		}
		catch (\Throwable $exception)
		{
			return $result->addError(new Error(
				$exception->getMessage(),
				'DUPLICATE_SEARCH_TYPE_CLEANUP_FAILED',
			));
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}
}
