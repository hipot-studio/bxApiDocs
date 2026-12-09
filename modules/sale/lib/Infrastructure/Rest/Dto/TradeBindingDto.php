<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Attribute\TypeAlias;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Sale\Infrastructure\Rest\Dto\Mapping\TradeBindingMapper;
use Bitrix\Sale\Infrastructure\Rest\Service\FieldAccessPolicy;

/**
 * Binding of an order to a trading platform: sale.tradebinding.list.
 *
 * The bindings of every order in one list, as V1 gives them (`Bitrix\Sale\Controller\TradeBinding`):
 * the fields of a binding the order resource gives out ({@see Order\TradeBindingDto}) and the order
 * the binding belongs to. A binding is written with its order and never on its own, so no field is
 * editable here.
 *
 * The data type of the order part has the same short name, and the schema of the documentation is
 * named after the type: the alias keeps the two schemas apart.
 */
#[MappedBy(TradeBindingMapper::class)]
#[FieldAccess(FieldAccessPolicy::class)]
#[TypeAlias('TradeBindingResourceDto')]
class TradeBindingDto extends Dto
{
	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEBINDING_ID', null, null, __FILE__))]
	public ?int $id;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEBINDING_ORDER_ID', null, null, __FILE__))]
	public ?int $orderId;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEBINDING_TRADING_PLATFORM_ID', null, null, __FILE__))]
	public ?int $tradingPlatformId;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEBINDING_TRADING_PLATFORM_XML_ID', null, null, __FILE__))]
	public ?string $tradingPlatformXmlId;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEBINDING_EXTERNAL_ORDER_ID', null, null, __FILE__))]
	public ?string $externalOrderId;

	// The parameters are the platform's own shape: the column is serialized and every platform keeps
	// a structure of its own there, so the field carries it as stored and neither filters nor sorts.
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEBINDING_PARAMS', null, null, __FILE__))]
	public string|array|null $params;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEBINDING_XML_ID', null, null, __FILE__))]
	public ?string $xmlId;
}
