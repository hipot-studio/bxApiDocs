<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Sale\Infrastructure\Rest\Dto\Mapping\TradePlatformMapper;
use Bitrix\Sale\Infrastructure\Rest\Service\FieldAccessPolicy;

/**
 * Trading platform: sale.tradeplatform.list.
 *
 * The composition is the one of the V1 schema (`Bitrix\Sale\Rest\View\TradePlatform`). A platform
 * is read only, as in V1: it is made and set up by its own module, so no field is editable.
 */
#[MappedBy(TradePlatformMapper::class)]
#[FieldAccess(FieldAccessPolicy::class)]
class TradePlatformDto extends Dto
{
	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEPLATFORM_ID', null, null, __FILE__))]
	public ?int $id;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEPLATFORM_CODE', null, null, __FILE__))]
	public ?string $code;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEPLATFORM_ACTIVE', null, null, __FILE__))]
	public ?bool $active;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEPLATFORM_NAME', null, null, __FILE__))]
	public ?string $name;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEPLATFORM_DESCRIPTION', null, null, __FILE__))]
	public ?string $description;

	// The settings are the platform's own shape: the column is serialized and every platform keeps
	// a structure of its own there, so the field carries it as stored and neither filters nor sorts.
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEPLATFORM_SETTINGS', null, null, __FILE__))]
	public string|array|null $settings;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEPLATFORM_CATALOG_SECTION_TAB_CLASS_NAME', null, null, __FILE__))]
	public ?string $catalogSectionTabClassName;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEPLATFORM_CLASS', null, null, __FILE__))]
	public ?string $class;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage('SALE_REST_V3_TRADEPLATFORM_XML_ID', null, null, __FILE__))]
	public ?string $xmlId;
}
