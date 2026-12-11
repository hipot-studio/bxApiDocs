<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Catalog;

use Bitrix\Booking\Entity\BaseEntityCollection;
use Bitrix\Booking\Entity\Sku\SkuCollection;
use Bitrix\Booking\Internals\Service\DataLoader\DataLoaderInterface;
use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Booking;

class SkuDataLoader implements DataLoaderInterface
{
	public function __construct(
		private readonly ServiceSkuProvider $serviceSkuProvider,
		private CurrentUser|null $currentUser = null,
	)
	{
		$this->currentUser = $currentUser ?? CurrentUser::get();
	}

	/**
	 * @param SkuCollection ...$collections
	 */
	public function loadForCollection(BaseEntityCollection ...$collections): void
	{
		if (!Loader::includeModule('catalog'))
		{
			return;
		}

		if (!$this->checkCatalogReadAccess())
		{
			$this->applyForbiddenPermissions($collections);

			return;
		}

		$this->loadData($collections);
	}

	/**
	 * Catalog prices of the given services, with no entity collection involved.
	 *
	 * @param int[] $skuIds
	 * @return array<int, array{price: float|null, currencyId: string|null}>
	 */
	public function getPricesBySkuIds(array $skuIds): array
	{
		if (!Loader::includeModule('catalog') || !$this->checkCatalogReadAccess())
		{
			return [];
		}

		$prices = [];
		foreach ($this->getIndexedServices($skuIds) as $skuId => $service)
		{
			$prices[$skuId] = [
				'price' => $service->getPrice(),
				'currencyId' => $service->getCurrencyId(),
			];
		}

		return $prices;
	}

	private function checkCatalogReadAccess(): bool
	{
		$userId = (int)$this->currentUser->getId();
		if (!$userId)
		{
			// current user not defined, probably it's a system action
			return true;
		}

		return AccessController::getInstance($userId)
			->check(ActionDictionary::ACTION_CATALOG_READ)
		;
	}

	/**
	 * @param SkuCollection[] $collections
	 */
	private function applyForbiddenPermissions(array $collections): void
	{
		$forbidReadPermissions = [Booking\Entity\Sku\Sku::PERMISSION_READ => false];

		foreach ($collections as $collection)
		{
			array_map(
				static fn (Booking\Entity\Sku\Sku $sku) => $sku->setPermissions($forbidReadPermissions),
				$collection->getCollectionItems(),
			);
		}
	}

	/**
	 * @param SkuCollection[] $collections
	 */
	private function loadData(array $collections): void
	{
		$indexedServices = $this->getIndexedServices($this->extractEntityIds($collections));
		if (empty($indexedServices))
		{
			return;
		}

		$this->fillSkuData($indexedServices, $collections);
	}

	/**
	 * @param int[] $skuIds
	 * @return array<int, Sku>
	 */
	private function getIndexedServices(array $skuIds): array
	{
		$skuIds = array_values(array_unique($skuIds));
		if (empty($skuIds))
		{
			return [];
		}

		return $this->indexServicesByIds($this->serviceSkuProvider->get($skuIds));
	}

	/**
	 * @param SkuCollection[] $collections
	 */
	private function extractEntityIds(array $collections): array
	{
		$entityIds = [];
		foreach ($collections as $collection)
		{
			foreach ($collection->getCollectionItems() as $sku)
			{
				$entityIds[] = $sku->getId();
			}
		}

		return $entityIds;
	}

	/**
	 * @param array<int, Sku> $indexedServices
	 * @param SkuCollection[] $collections
	 */
	private function fillSkuData(array $indexedServices, array $collections): void
	{
		foreach ($collections as $collection)
		{
			foreach ($collection as $sku)
			{
				$skuId = $sku->getId();
				if (!isset($indexedServices[$skuId]))
				{
					continue;
				}

				$catalogSku = $indexedServices[$skuId];

				$sku->setName($catalogSku->getName());
				$sku->setPrice($catalogSku->getPrice());
				$sku->setCurrencyId($catalogSku->getCurrencyId());

				$sku->setPermissions([
					Booking\Entity\Sku\Sku::PERMISSION_READ => true,
				]);
			}
		}
	}

	/**
	 * @param Sku[] $services
	 * @return array<int, Sku>
	 */
	private function indexServicesByIds(array $services): array
	{
		$indexed = [];
		foreach ($services as $service)
		{
			$indexed[$service->getId()] = $service;
		}

		return $indexed;
	}
}
