<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\RequisitePreset;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\RequisitePreset\PresetService;
use Bitrix\Main;
use Bitrix\Main\DB\TransactionException;

final class SaveCommand
{
	public function __construct(
		private readonly int $userId,
		private readonly ?int $id,
		private readonly array $fields,
		private readonly string $source = 'blank',
		private readonly ?int $sampleId = null,
		private readonly ?PresetService $service = null,
	)
	{
	}

	public function run(): Main\Result
	{
		$result = new Main\Result();
		if ($this->userId <= 0 || $this->userId !== (int)Container::getInstance()->getContext()->getUserId()
			|| !Container::getInstance()->getUserPermissions($this->userId)->isCrmAdmin())
		{
			return $result->addError(new Main\Error('', 'ACCESS_DENIED'));
		}
		$connection = Main\Application::getConnection();
		$transactionStarted = false;
		if ($this->id !== null)
		{
			$connection->startTransaction();
			$transactionStarted = true;
		}
		try
		{
			$result = ($this->service ?? new PresetService())->save(
				$this->id,
				$this->fields,
				$this->source,
				$this->sampleId,
			);
			if ($this->id !== null)
			{
				if ($result->isSuccess())
				{
					$connection->commitTransaction();
					$transactionStarted = false;
				}
				else
				{
					$this->rollbackTransaction($connection, $transactionStarted);
				}
			}
		}
		catch (\Throwable)
		{
			$this->rollbackTransaction($connection, $transactionStarted);

			return (new Main\Result())->addError(new Main\Error('', 'PRESET_OPERATION_FAILED'));
		}

		return $result;
	}

	private function rollbackTransaction(Main\DB\Connection $connection, bool &$transactionStarted): void
	{
		if (!$transactionStarted)
		{
			return;
		}
		$transactionStarted = false;
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
			// The savepoint has already been rolled back in a nested transaction.
		}
	}
}
