<?php

declare(strict_types=1);

namespace Bitrix\Booking\Integration\BizProc\NodeFilter;

use Bitrix\Booking\Entity\ExternalData\ItemType\CrmDealItemType;
use Bitrix\Booking\Internals\Model\BookingExternalDataTable;
use Bitrix\Booking\Internals\Model\Enum\EntityType;
use Bitrix\Main\Loader;

/**
 * The deal a booking was created for, seen as a bizproc document: the node filter publishes it beside the
 * bookings it finds, so a deal node acts on it as on an ordinary document of its own.
 */
final class DealDocument
{
	public static function getDocumentType(): ?array
	{
		if (!Loader::includeModule('crm'))
		{
			return null;
		}

		return \CCrmBizProcHelper::ResolveDocumentType(\CCrmOwnerType::Deal);
	}

	public static function getDocumentIdByBooking(int $bookingId): ?array
	{
		if (!Loader::includeModule('crm'))
		{
			return null;
		}

		$dealId = self::getDealId($bookingId);
		if ($dealId <= 0)
		{
			return null;
		}

		return \CCrmBizProcHelper::ResolveDocumentId(\CCrmOwnerType::Deal, $dealId);
	}

	private static function getDealId(int $bookingId): int
	{
		if ($bookingId <= 0)
		{
			return 0;
		}

		$dealItemType = new CrmDealItemType();
		$row = BookingExternalDataTable::getRow([
			'select' => ['VALUE'],
			'filter' => [
				'=ENTITY_ID' => $bookingId,
				'=ENTITY_TYPE' => EntityType::Booking->value,
				'=MODULE_ID' => $dealItemType->getModuleId(),
				'=ENTITY_TYPE_ID' => $dealItemType->getEntityTypeId(),
			],
		]);

		return (int)($row['VALUE'] ?? 0);
	}
}
