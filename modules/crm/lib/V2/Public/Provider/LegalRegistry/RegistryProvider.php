<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\LegalRegistry;

use Bitrix\Crm\V2\Internal\Service\LegalRegistry\FeatureGate;
use Bitrix\Crm\V2\Internal\Repository\LegalRegistry\ReadRepository;
use Bitrix\Crm\V2\Public\Entity\LegalRegistry\RegistryResult;
use Bitrix\Main\Provider\Params\GridParams;

final class RegistryProvider
{
	public function getList(int $userId, GridParams $params): RegistryResult
	{
		$availability = FeatureGate::requireEnabled();
		if (!$availability->isSuccess())
		{
			return $availability;
		}

		return (new ReadRepository())->getFacts($userId, $params);
	}

	/**
	 * Returns accessible facts matching the normalized registry filters, before keyset paging.
	 *
	 * @param int $userId
	 * @param array $scope
	 * @param int|null $cursor
	 * @param int $limit
	 * @return RegistryResult
	 */
	public function getFilteredList(int $userId, array $scope, ?int $cursor = null, int $limit = 50): RegistryResult
	{
		$availability = FeatureGate::requireEnabled();
		if (!$availability->isSuccess())
		{
			return $availability;
		}

		return (new ReadRepository())->getFilteredFacts($userId, $scope, $cursor, $limit);
	}

	public function getById(int $userId, int $factId): RegistryResult
	{
		$availability = FeatureGate::requireEnabled();
		if (!$availability->isSuccess())
		{
			return $availability;
		}

		return (new ReadRepository())->getFact($userId, $factId);
	}

	/** @param list<int> $factIds */
	public function getByIds(int $userId, array $factIds): RegistryResult
	{
		$availability = FeatureGate::requireEnabled();
		if (!$availability->isSuccess())
		{
			return $availability;
		}

		return (new ReadRepository())->getFactsByIds($userId, $factIds);
	}

	/**
	 * Returns the current revoke hint after checking fact visibility and lifecycle.
	 *
	 * @param int $userId
	 * @param int $factId
	 * @return array{canRevoke: bool}
	 */
	public function getCapabilities(int $userId, int $factId): array
	{
		try
		{
			if (!FeatureGate::requireEnabled()->isSuccess())
			{
				return ['canRevoke' => false];
			}

			return (new ReadRepository())->getFactCapabilities($userId, $factId);
		}
		catch (\Throwable)
		{
			return ['canRevoke' => false];
		}
	}

	/**
	 * Returns source state and subject link admission for a bounded readable fact page.
	 *
	 * @param int $userId
	 * @param list<int> $factIds
	 * @return array<int, array{sourceState: string, sourceUrl: ?string, subjectReadable: bool}>
	 */
	public function getReadMetadata(int $userId, array $factIds): array
	{
		if (!FeatureGate::requireEnabled()->isSuccess())
		{
			return [];
		}

		return (new ReadRepository())->getFactReadMetadata($userId, $factIds);
	}

	public function getPending(int $userId, ?int $cursor = null, int $limit = 50): RegistryResult
	{
		$availability = FeatureGate::requireEnabled();
		if (!$availability->isSuccess())
		{
			return $availability;
		}

		return (new ReadRepository())->getPending($userId, $cursor, $limit);
	}
}
