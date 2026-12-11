<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Crm;

use Bitrix\Booking\Entity\Client\ClientType;
use Bitrix\Main\Loader;
use CCrmOwnerType;

class ClientSearcher
{
	private const SEARCH_LIMIT = 50;

	public function __construct(private readonly int $userId)
	{
	}

	/**
	 * @return array<string, int[]> ids of the found clients by the code of their type
	 */
	public function searchIds(string $query, int $limit = self::SEARCH_LIMIT): array
	{
		$query = trim($query);
		if ($query === '' || !Loader::includeModule('crm'))
		{
			return [];
		}

		$entityTypeIdByCode = [
			ClientType::CODE_CONTACT => CCrmOwnerType::Contact,
			ClientType::CODE_COMPANY => CCrmOwnerType::Company,
		];

		$result = [];
		foreach ($entityTypeIdByCode as $code => $entityTypeId)
		{
			$ids = $this->searchEntityIds($entityTypeId, $query, $limit);
			if ($ids !== [])
			{
				$result[$code] = $ids;
			}
		}

		return $result;
	}

	/**
	 * @return int[]
	 */
	private function searchEntityIds(int $entityTypeId, string $query, int $limit): array
	{
		$provider = \Bitrix\Crm\Search\Result\Factory::createProvider($entityTypeId);
		$provider->setLimit($limit);
		$provider->setUserId($this->userId);

		return array_map('intval', $provider->getSearchResult($query)->getIds());
	}
}
