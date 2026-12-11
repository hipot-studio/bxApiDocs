<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\Booking;

use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Provider\ResourceSkuPriceProvider;
use Bitrix\Main\Loader;

class BookingProvider
{
	private ResourceSkuPriceProvider|null $resourceSkuPriceProvider = null;

	public function isBookingDelayed(int $bookingId): bool|null
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		return $this->getById($bookingId)?->isDelayed();
	}

	public function getResourceSkuPrice(int $resourceId, int $skuId, string $currencyId): float|null
	{
		if (!$this->isAvailable() || !class_exists(ResourceSkuPriceProvider::class))
		{
			return null;
		}

		return $this->getResourceSkuPriceProvider()->getPrice($resourceId, $skuId, $currencyId);
	}

	public function getSkuQuantity(int $skuId, int $dateFromTs, int $dateToTs): float|null
	{
		if (!$this->isAvailable() || !class_exists(ResourceSkuPriceProvider::class))
		{
			return null;
		}

		return $this->getResourceSkuPriceProvider()->getQuantity($skuId, $dateFromTs, $dateToTs);
	}

	private function getResourceSkuPriceProvider(): ResourceSkuPriceProvider
	{
		$this->resourceSkuPriceProvider ??= new ResourceSkuPriceProvider();

		return $this->resourceSkuPriceProvider;
	}

	private function getById(int $id): ?Booking
	{
		return (new \Bitrix\Booking\Provider\BookingProvider())->getById(userId: 0, id: $id);
	}

	private function isAvailable(): bool
	{
		return Loader::includeModule('booking');
	}
}
