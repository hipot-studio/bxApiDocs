<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Dto\Enum;

use Bitrix\Rest\V3\Dto\DynamicEnum\DynamicEnumProvider;
use Bitrix\Rest\V3\Dto\DynamicEnum\DynamicEnumType;
use Bitrix\Sale\DeliveryStatus;
use Bitrix\Sale\OrderStatus;

/**
 * The types of a status: a status of an order or of a shipment.
 *
 * The values are constants of the product rather than data of the portal, the same two V1 gave out
 * through `sale.enum.getstatustypes`; the contract of the field closes that method.
 */
final class StatusTypeEnum implements DynamicEnumProvider
{
	public function getType(): DynamicEnumType
	{
		return DynamicEnumType::String;
	}

	public function getValues(): array
	{
		return [OrderStatus::TYPE, DeliveryStatus::TYPE];
	}
}
