<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Crm\DataLoader;

use Bitrix\Booking\Entity\BaseEntityCollection;
use Bitrix\Booking\Entity\ExternalData\ExternalDataItem;
use Bitrix\Booking\Internals\Integration\Crm\ClientAccessProvider;
use Bitrix\Booking\Internals\Integration\Crm\DealDataProvider;
use Bitrix\Booking\Internals\Integration\Crm\ExternalDataItemExtractor;
use Bitrix\Booking\Internals\Service\DataLoader\ExternalDataLoaderInterface;
use Bitrix\Crm\Item;
use Bitrix\Main\Loader;

class DealDataLoader implements ExternalDataLoaderInterface
{
	public function __construct(
		private readonly DealDataProvider $dealDataProvider,
		private readonly ExternalDataItemExtractor $externalDataExtractor,
		private readonly ClientAccessProvider $clientAccessProvider,
	)
	{
	}

	public function loadForCollection(
		BaseEntityCollection $collection,
		int $userId,
		bool $checkPermissions = true,
	): void
	{
		if (!Loader::includeModule('crm'))
		{
			return;
		}

		$dealIds = $this->externalDataExtractor->getDealIdsFromCollections([$collection]);
		if (empty($dealIds))
		{
			return;
		}

		$readAccessMap = null;

		if ($checkPermissions)
		{
			$readAccessMap = $this->clientAccessProvider->getItemReadAccessMap(
				\CCrmOwnerType::Deal,
				$dealIds,
				$userId,
			);
			$dealIds = array_values(
				array_filter($dealIds, static fn (int $dealId): bool => $readAccessMap[$dealId] ?? false),
			);
		}

		$deals = empty($dealIds) ? [] : $this->dealDataProvider->getByIds($dealIds);

		$this->processDealData($collection, $deals, $readAccessMap);
	}

	/**
	 * @param array<int, bool>|null $readAccessMap null when the rights are not checked
	 */
	private function processDealData(BaseEntityCollection $collection, array $deals, array|null $readAccessMap): void
	{
		/** @var ExternalDataItem $externalDataItem */
		foreach ($collection as $externalDataItem)
		{
			$dealId = $this->externalDataExtractor->getDealId($externalDataItem);
			if ($dealId === null)
			{
				continue;
			}
			if ($readAccessMap !== null && !($readAccessMap[$dealId] ?? false))
			{
				$externalDataItem->setData([]);

				continue;
			}
			if (!isset($deals[$dealId]))
			{
				continue;
			}

			/** @var Item\Deal $deal */
			$deal = $deals[$dealId];

			$externalDataItem->setData([
				'currencyId' => $deal->getCurrencyId(),
				'opportunity' => $deal->getOpportunity(),
				'createdTimestamp' => $deal->getCreatedTime()?->getTimestamp(),
			]);
		}
	}
}
