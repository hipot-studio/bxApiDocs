<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping\WizardProductMapper;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * Product the wizard has just saved.
 *
 * The wizard saves on every one of its steps, so this is the answer of both creation and change alike:
 * the caller puts the id back into the next call and keeps the photos in step with what was stored.
 * The id is the id of the trade offer, not of the parent product.
 */
#[MappedBy(WizardProductMapper::class)]
class WizardProductDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public int $id;

	#[ElementType(WizardProductPhotoDto::class)]
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_MORE_PHOTO_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_MORE_PHOTO_DESCRIPTION', phraseSrcFile: __FILE__))]
	public DtoCollection $morePhoto;
}
