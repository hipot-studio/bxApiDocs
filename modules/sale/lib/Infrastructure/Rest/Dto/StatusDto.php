<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\DynamicEnum;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Sale\Infrastructure\Rest\Dto\Enum\StatusTypeEnum;
use Bitrix\Sale\Infrastructure\Rest\Dto\Mapping\StatusMapper;
use Bitrix\Sale\Infrastructure\Rest\Service\FieldAccessPolicy;

/**
 * Status of an order or of a shipment: sale.status.*.
 *
 * The composition is the one of the V1 schema (`Bitrix\Sale\Rest\View\Status`); the names of a
 * status live in its languages, a resource of their own.
 */
#[MappedBy(StatusMapper::class)]
#[FieldAccess(FieldAccessPolicy::class)]
class StatusDto extends Dto
{
	// The key is chosen by the client and never changes afterwards, as in V1.
	#[Filterable, Sortable]
	#[Required(['add'])]
	#[Editable(['add'])]
	#[Title(new LocalizableMessage('SALE_REST_V3_STATUS_ID', null, null, __FILE__))]
	public ?string $id;

	// V1 demands the type on a change as well, so the type is named on every write.
	#[Filterable, Sortable]
	#[Required(['add', 'update'])]
	#[Editable(['add', 'update'])]
	#[DynamicEnum(StatusTypeEnum::class)]
	#[Title(new LocalizableMessage('SALE_REST_V3_STATUS_TYPE', null, null, __FILE__))]
	public ?string $type;

	#[Filterable, Sortable]
	#[Editable(['add', 'update'])]
	#[Title(new LocalizableMessage('SALE_REST_V3_STATUS_SORT', null, null, __FILE__))]
	public ?int $sort;

	#[Filterable, Sortable]
	#[Editable(['add', 'update'])]
	#[Title(new LocalizableMessage('SALE_REST_V3_STATUS_NOTIFY', null, null, __FILE__))]
	public ?bool $notify;

	#[Filterable, Sortable]
	#[Editable(['add', 'update'])]
	#[Title(new LocalizableMessage('SALE_REST_V3_STATUS_COLOR', null, null, __FILE__))]
	public ?string $color;

	#[Filterable, Sortable]
	#[Editable(['add', 'update'])]
	#[Title(new LocalizableMessage('SALE_REST_V3_STATUS_XML_ID', null, null, __FILE__))]
	public ?string $xmlId;
}
