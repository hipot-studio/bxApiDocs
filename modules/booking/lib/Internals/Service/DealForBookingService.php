<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service;

use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingSku;
use Bitrix\Booking\Entity\Booking\BookingSkuCollection;
use Bitrix\Booking\Entity\ExternalData\ExternalDataCollection;
use Bitrix\Booking\Entity\ExternalData\ItemType\CrmDealItemType;
use Bitrix\Booking\Internals\Integration\Crm\DealCreationResult;
use Bitrix\Booking\Internals\Integration\Crm\DealCreationTrigger;
use Bitrix\Booking\Internals\Integration\Crm\DealService;
use Bitrix\Booking\Internals\Model\Enum\EntityType;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;
use Bitrix\Booking\Internals\Repository\ORM\BookingExternalDataRepository;
use Bitrix\Booking\Internals\Repository\ORM\BookingSkuRepository;

class DealForBookingService
{
	public function __construct(
		private readonly DealService $dealService,
		private readonly BookingSkuRepository $bookingSkuRepository,
		private readonly BookingExternalDataRepository $bookingExternalDataRepository,
		private readonly BookingRepositoryInterface $bookingRepository,
	)
	{
	}

	public function onBookingUpdated(Booking $prevBooking, Booking $newBooking): void
	{
		$prevBookingDeal = $prevBooking
			->getExternalDataCollection()
			->filterByType((new CrmDealItemType())->buildFilter())
			->getFirstCollectionItem()
		;
		$newBookingDeal = $newBooking
			->getExternalDataCollection()
			->filterByType((new CrmDealItemType())->buildFilter())
			->getFirstCollectionItem()
		;

		if (!$prevBookingDeal && !$newBookingDeal)
		{
			return;
		}

		$dealChanged = $prevBookingDeal?->getValue() !== $newBookingDeal?->getValue();

		$prevSkus = $prevBooking->getSkuCollection();
		if (!$prevSkus->isEmpty())
		{
			$toDeleteSkus = $dealChanged
				? $prevSkus
				: $prevSkus->diff($newBooking->getSkuCollection())
			;
			$productRowIds = array_filter(
				array_map(
					static fn(BookingSku $sku) => $sku->getProductRowId(),
					$toDeleteSkus->getCollectionItems()
				)
			);
			if (!empty($productRowIds))
			{
				$this->dealService->deleteProductsFromDeal($productRowIds);
			}
		}

		// check there is new skus not linked to product rows of same deal
		$newBookingSkus = $newBooking->getSkuCollection();
		$newSkus = new BookingSkuCollection();
		foreach ($newBookingSkus as $bookingSku)
		{
			if (!$dealChanged && $bookingSku->getProductRowId())
			{
				continue;
			}

			$newSkus->add($bookingSku);
		}

		if (!$newBookingDeal || $newSkus->isEmpty())
		{
			return;
		}

		$skuProductRowMap = $this->dealService->addProductsToDeal(
			dealId: (int)$newBookingDeal->getValue(),
			skuIds: $newSkus->getEntityIds(),
		);
		if (empty($skuProductRowMap))
		{
			return;
		}

		$this->bookingSkuRepository->update($newBooking->getId(), $skuProductRowMap);

		return;
	}

	/**
	 * A booking that already carries a deal is the very first condition and stays that way: the deal a crm form
	 * handed over would otherwise be lost to a resource that creates none of its own.
	 */
	public function createAndLinkDeal(
		Booking $booking,
		int $userId,
		int|null $categoryId = null,
		DealCreationTrigger $trigger = DealCreationTrigger::Automatic,
	): DealCreationResult
	{
		$existDeal = $booking
			->getExternalDataCollection()
			->filterByType((new CrmDealItemType())->buildFilter())
			->getFirstCollectionItem()
		;

		if ($existDeal)
		{
			return DealCreationResult::skipped();
		}

		$result = $this->dealService->createDealForBooking($booking, $userId, $categoryId, $trigger);
		if (!$result->isCreated())
		{
			return $result;
		}

		$dealId = (int)$result->getDealId();

		$skuIds = $booking->getSkuCollection()->getEntityIds();
		if (!empty($skuIds))
		{
			$skuProductMap = $this->dealService->addProductsToDeal($dealId, $skuIds);
			$this->bookingSkuRepository->update($booking->getId(), $skuProductMap);
		}
		$this->attachBookingToDeal($dealId, $booking);

		return $result;
	}

	private function attachBookingToDeal(int $dealId, Booking $booking): void
	{
		$dealItem = (new CrmDealItemType())->createItem()->setValue((string)$dealId);
		$booking->getExternalDataCollection()->add($dealItem);
		$this->bookingExternalDataRepository->link(
			entityId: $booking->getId(),
			entityType: EntityType::Booking,
			collection: new ExternalDataCollection($dealItem),
		);

	}

}
