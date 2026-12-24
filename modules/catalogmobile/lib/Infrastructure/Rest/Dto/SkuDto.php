<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping\SkuMapper;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * Trade offer of a product: one variation the product card lets the user pick.
 *
 * The names of the fields follow the rest of the layer. In the old layer this shape was the only one
 * naming its keys in upper case, and a public contract cannot afford that difference.
 *
 * No property carries a default value on purpose: an initialized property always reaches the answer,
 * and the answer must contain exactly the fields the caller asked for.
 */
#[MappedBy(SkuMapper::class)]
class SkuDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_SKU_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_SKU_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public int $id;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_SKU_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_SKU_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $name;

	#[ElementType(FileDto::class)]
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_SKU_GALLERY_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_SKU_GALLERY_DESCRIPTION', phraseSrcFile: __FILE__))]
	public DtoCollection $gallery;
}
