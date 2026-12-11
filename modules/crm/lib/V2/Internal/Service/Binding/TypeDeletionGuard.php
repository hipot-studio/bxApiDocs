<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Binding;

use Bitrix\Crm\V2\Internal\Repository\Binding\Repository;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Result;

final class TypeDeletionGuard
{
	public function __construct(private readonly Repository $repository = new Repository())
	{
	}

	public function check(int $entityTypeId): Result
	{
		$result = new Result();
		try
		{
			$usage = $this->repository->findTypeUsage($entityTypeId);
		}
		catch (PersistenceException)
		{
			return $result->addError(FailureFactory::create(ErrorCode::STORAGE_FAILED));
		}
		if ($usage === null)
		{
			return $result;
		}

		$code = $usage['isSource']
			? ($usage['isConnected'] ? ErrorCode::TYPE_SOURCE_AND_CONNECTION_USED : ErrorCode::TYPE_SOURCE_USED)
			: ErrorCode::TYPE_CONNECTION_USED;

		return $result->addError(FailureFactory::create($code, [
			'TITLE' => $usage['title'],
			'BINDING_ID' => $usage['bindingId'],
			'ENTITY_TYPE_ID' => $entityTypeId,
		]));
	}
}
