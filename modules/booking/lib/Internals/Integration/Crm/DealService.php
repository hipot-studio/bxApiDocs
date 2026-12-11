<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Crm;

use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingDealFailReason;
use Bitrix\Booking\Entity\Booking\BookingSource;
use Bitrix\Booking\Internals\Integration\Catalog\ServiceSkuProvider;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use CCrmOwnerType;
use Bitrix\Crm\ProductType;
use Bitrix\Crm\Service\Factory;

class DealService
{
	private ServiceSkuProvider $serviceSkuProvider;

	public function __construct(ServiceSkuProvider $serviceSkuProvider)
	{
		$this->serviceSkuProvider = $serviceSkuProvider;
	}

	public function addProductsToDeal(int $dealId, array $skuIds): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		$skus = $this->serviceSkuProvider->get($skuIds);
		$skuProductMap = [];
		foreach ($skus as $sku)
		{
			// set price to 0 if null to avoid validation errors CCrmProductRow::Add
			$price = $sku->getPrice() ?? 0.0;

			$fields = [
				'OWNER_ID' => $dealId,
				'OWNER_TYPE' => \CCrmOwnerTypeAbbr::Deal,
				'PRODUCT_ID' => $sku->getId(),
				'PRODUCT_NAME' => $sku->getName(),
				'PRICE' => $price,
				'PRICE_ACCOUNT' => $price,
				'PRICE_EXCLUSIVE' => $price,
				'PRICE_NETTO' => $price,
				'PRICE_BRUTTO' => $price,
				'QUANTITY' => 1,
				'TYPE' => ProductType::TYPE_SERVICE,
			];
			$productRowId = \CCrmProductRow::Add($fields, false);
			if (!$productRowId)
			{
				//TODO: log error
				continue;
			}

			$skuProductMap[$sku->getId()] = ['productRowId' => $productRowId];
		}

		return $skuProductMap;
	}

	/**
	 * Settings come from the primary resource of the booking, which is already in memory by now, so no extra
	 * reading happens here. A funnel named by hand - manual creation from the booking card - outranks the funnel
	 * of the resource; the switch of the resource holds for the automatic way alone.
	 */
	public function createDealForBooking(
		Booking $booking,
		int $userId,
		int|null $explicitCategoryId = null,
		DealCreationTrigger $trigger = DealCreationTrigger::Automatic,
	): DealCreationResult
	{
		if (!$this->isAvailable())
		{
			return DealCreationResult::skipped();
		}

		$resource = $booking->getResourceCollection()->getPrimary();

		// the switch says whether a booking opens a deal on its own, not whether the user may open one by
		// hand: a deal asked for from the card is created whatever the resource is set to
		if (
			$trigger === DealCreationTrigger::Automatic
			&& $resource !== null
			&& !$resource->isDealCreationEnabled()
		)
		{
			return DealCreationResult::skipped();
		}

		/** @var Factory\Deal|null $factory */
		$factory = Container::getInstance()->getFactory(CCrmOwnerType::Deal);
		if (!$factory)
		{
			return DealCreationResult::skipped();
		}

		$categoryId = $explicitCategoryId
			?? $resource?->getDealCategoryId()
			?? (int)($factory->getDefaultCategory()?->getId() ?? 0)
		;

		// a funnel that is gone refuses the deal with a reason: falling back to the default one hides the loss
		if ($categoryId !== 0 && !$factory->isCategoryExists($categoryId))
		{
			return DealCreationResult::failed(BookingDealFailReason::CategoryNotFound);
		}

		$permissionFailure = $this->findPermissionFailure($userId, $categoryId);
		if ($permissionFailure !== null)
		{
			return DealCreationResult::failed($permissionFailure);
		}

		return $this->createDeal($booking, $factory, $categoryId, $userId);
	}

	public function deleteProductsFromDeal(array $skuIds): void
	{
		if (!$this->isAvailable())
		{
			return;
		}

		foreach ($skuIds as $skuId)
		{
			\CCrmProductRow::Delete($skuId, false);
		}
	}

	private function isAvailable(): bool
	{
		return Loader::includeModule('crm');
	}

	private function getCrmClientFromBooking(Booking $booking): array|null
	{
		$client = $booking->getClientCollection()->getPrimaryClient();
		if (!$client)
		{
			return null;
		}
		$clientType = $client->getType();

		if (!($clientType && $clientType->getModuleId() === 'crm'))
		{
			return null;
		}

		$clientId = (int)$client->getId();
		$clientTypeCode = $clientType->getCode();
		if (!in_array($clientTypeCode, [CCrmOwnerType::CompanyName, CCrmOwnerType::ContactName], true))
		{
			return null;
		}

		return [$clientType, $clientId];
	}

	private function createDeal(Booking $booking, Factory $factory, int $categoryId, int $userId): DealCreationResult
	{
		$item = $factory->createItem()
			->setSourceId('BOOKING')
			->setTypeId('SERVICES')
		;

		$crmClient = $this->getCrmClientFromBooking($booking);
		if ($crmClient)
		{
			[$clientType, $clientId] = $crmClient;

			match ($clientType->getCode())
			{
				CCrmOwnerType::CompanyName => $item->setCompanyId($clientId),
				CCrmOwnerType::ContactName => $item->setContactId($clientId),
				default => null,
			};
		}

		// the funnel goes first: the stages to choose from are the stages of that funnel
		$item->setCategoryId($categoryId);
		$this->setStartStage($factory, $item, $categoryId, $userId);

		$context = (new Context())
			->setUserId($userId)
			->setScope($this->getOperationScope($booking->getSource()))
		;

		$addResult = $this->launchAddOperation($factory, $item, $context);

		return $addResult->isSuccess()
			? DealCreationResult::created((int)$item->getId())
			: DealCreationResult::failed(BookingDealFailReason::AddFailed)
		;
	}

	/**
	 * All checks of the add operation stay disabled, so the funnel and the rights are checked here instead.
	 */
	protected function launchAddOperation(Factory $factory, Item $item, Context $context): Result
	{
		return $factory->getAddOperation($item, $context)->disableAllChecks()->launch();
	}

	private function setStartStage(Factory $factory, Item $item, int $categoryId, int $userId): void
	{
		if ($userId > 0)
		{
			$factory->setStartStageIdPermittedForUser($item, $userId);

			return;
		}

		// crm answers nothing about stages available to a user it does not know, so the funnel decides
		$firstStage = $factory->getStages($categoryId)->getAll()[0] ?? null;
		if ($firstStage !== null)
		{
			$item->setStageId($firstStage->getStatusId());
		}
	}

	private function findPermissionFailure(int $userId, int $categoryId): BookingDealFailReason|null
	{
		// a booking that came in without a user is a system action of an external channel, as before
		if ($userId <= 0)
		{
			return null;
		}

		$permissions = Container::getInstance()->getUserPermissions($userId)->entityType();

		if (!$permissions->canAddItems(CCrmOwnerType::Deal))
		{
			return BookingDealFailReason::NoDealPermission;
		}

		if (!$permissions->canAddItemsInCategory(CCrmOwnerType::Deal, $categoryId))
		{
			return BookingDealFailReason::NoCategoryPermission;
		}

		return null;
	}

	private function getOperationScope(BookingSource $source): string
	{
		return match ($source)
		{
			BookingSource::Rest => Context::SCOPE_REST,
			BookingSource::Yandex => Context::SCOPE_TASK,
			BookingSource::McpTools => Context::SCOPE_AI,
			// the schedule and the crm form, which sets no context of its own
			BookingSource::Internal, BookingSource::CrmForm => Context::SCOPE_MANUAL,
		};
	}
}
