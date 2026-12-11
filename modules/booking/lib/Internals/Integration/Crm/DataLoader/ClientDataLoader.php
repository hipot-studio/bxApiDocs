<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Crm\DataLoader;

use Bitrix\Booking\Entity\Client\ClientCollection;
use Bitrix\Booking\Internals\Integration\Crm\ClientAccessProvider;
use Bitrix\Booking\Internals\Integration\Crm\ClientDataProvider;
use Bitrix\Main\Loader;
use CCrmOwnerType;
use CCrmViewHelper;

class ClientDataLoader
{
	public function __construct(
		private readonly ClientDataProvider $clientDataProvider,
		private readonly ClientAccessProvider $clientAccessProvider,
	)
	{
	}

	public function loadDataForCollection(
		int $userId,
		bool $checkPermissions,
		ClientCollection ...$clientCollections,
	): void
	{
		if (!Loader::includeModule('crm'))
		{
			return;
		}

		$contactIds = [];
		$companyIds = [];

		foreach ($clientCollections as $clientCollection)
		{
			foreach ($clientCollection as $client)
			{
				$clientId = $client->getId();
				$clientTypeCode = $client->getType()?->getCode();

				if ($clientTypeCode === CCrmOwnerType::ContactName)
				{
					$contactIds[$clientId] = $clientId;
				}

				if ($clientTypeCode === CCrmOwnerType::CompanyName)
				{
					$companyIds[$clientId] = $clientId;
				}
			}
		}

		$readAccessMap = [];

		if ($checkPermissions)
		{
			$readAccessMap = [
				CCrmOwnerType::ContactName => $this->getReadAccessMap(CCrmOwnerType::Contact, $contactIds, $userId),
				CCrmOwnerType::CompanyName => $this->getReadAccessMap(CCrmOwnerType::Company, $companyIds, $userId),
			];
			$contactIds = $this->filterReadableIds($contactIds, $readAccessMap[CCrmOwnerType::ContactName]);
			$companyIds = $this->filterReadableIds($companyIds, $readAccessMap[CCrmOwnerType::CompanyName]);
		}

		$clientData = [
			CCrmOwnerType::ContactName => $this->clientDataProvider->getContactsByIds($contactIds),
			CCrmOwnerType::CompanyName => $this->clientDataProvider->getCompaniesByIds($companyIds),
		];

		foreach ($clientCollections as $clientCollection)
		{
			foreach ($clientCollection as $client)
			{
				$clientId = $client->getId();
				$clientTypeCode = $client->getType()?->getCode();
				$entityTypeId = $this->getCrmEntityTypeId($clientTypeCode);

				if ($entityTypeId === null)
				{
					continue;
				}

				if ($checkPermissions && !($readAccessMap[$clientTypeCode][$clientId] ?? false))
				{
					$client->setData($this->getHiddenClientData($clientId, $entityTypeId));

					continue;
				}

				if (isset($clientData[$clientTypeCode][$clientId]))
				{
					$client->setData($clientData[$clientTypeCode][$clientId]);
				}
			}
		}
	}

	/**
	 * @return array<int, bool>
	 */
	private function getReadAccessMap(int $entityTypeId, array $ids, int $userId): array
	{
		if (empty($ids))
		{
			return [];
		}

		return $this->clientAccessProvider->getItemReadAccessMap(
			$entityTypeId,
			array_values($ids),
			$userId,
		);
	}

	private function filterReadableIds(array $ids, array $readAccessMap): array
	{
		return array_filter($ids, static fn ($id): bool => $readAccessMap[$id] ?? false);
	}

	private function getHiddenClientData(int|null $clientId, int $entityTypeId): array
	{
		$caption = CCrmViewHelper::GetHiddenEntityCaption($entityTypeId);

		return [
			'id' => $clientId,
			'name' => $caption,
			'nameOnly' => $caption,
			'image' => '',
			'url' => '',
			'phones' => [],
			'emails' => [],
			'isHidden' => true,
		];
	}

	private function getCrmEntityTypeId(string|null $clientTypeCode): int|null
	{
		return match ($clientTypeCode)
		{
			CCrmOwnerType::ContactName => CCrmOwnerType::Contact,
			CCrmOwnerType::CompanyName => CCrmOwnerType::Company,
			default => null,
		};
	}
}
