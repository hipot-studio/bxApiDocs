<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository\ORM;

use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Repository\TransactionHandlerInterface;
use Bitrix\Main\Application;
use Throwable;

class TransactionHandler implements TransactionHandlerInterface
{
	public function handle(callable $fn, string $errType = null): mixed
	{
		Application::getConnection()->startTransaction();

		try
		{
			$result = $fn();

			Application::getConnection()->commitTransaction();

			return $result;
		}
		catch (\Throwable $e)
		{
			Application::getConnection()->rollbackTransaction();

			if ($errType && !($e instanceof $errType))
			{
				throw $this->keepClientContract(new $errType($e->getMessage()), $e);
			}

			throw $e;
		}
	}

	/**
	 * The failure the caller asked for, carrying the public code and data of the one that actually happened.
	 */
	private function keepClientContract(Throwable $failure, Throwable $cause): Throwable
	{
		if (
			$failure instanceof Exception
			&& $cause instanceof Exception
			&& $cause->getPublicCode() !== ''
		)
		{
			$failure
				->setPublicCode($cause->getPublicCode())
				->setIsPublic($cause->isPublic())
				->setCustomData($cause->getCustomData())
			;
		}

		return $failure;
	}
}
