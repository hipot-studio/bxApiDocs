<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\V2\Internal\Exception\Binding\RuleViolation;
use Bitrix\Main\Application;
use Bitrix\Main\Repository\Exception\PersistenceException;

final class MutationRunner
{
	public function __construct(private readonly MutationBarrier $barrier)
	{
	}

	public function run(callable $operation): mixed
	{
		if (!$this->barrier->acquire())
		{
			throw new RuleViolation('LOCK_TIMEOUT');
		}

		$committed = false;
		try
		{
			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				$result = $operation();
			}
			catch (\Throwable $exception)
			{
				$connection->rollbackTransaction();
				throw $exception;
			}
			$connection->commitTransaction();
			$committed = true;

			return $result;
		}
		finally
		{
			try
			{
				$this->barrier->release();
			}
			catch (\Throwable $exception)
			{
				if ($committed)
				{
					throw new PersistenceException('Failed to release the binding mutation barrier.', $exception);
				}
			}
		}
	}
}
