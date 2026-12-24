<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * One photo of a product as the wizard knows it after a save.
 *
 * The signed id is what the next step of the wizard sends back to keep the photo: an image is addressed
 * by a signed value rather than by a file id, so the file of another portal member cannot be attached
 * to one's own product.
 */
class WizardProductPhotoDto extends Dto
{
	/** Id of the value of the image property the photo is stored in. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_PHOTO_IBLOCK_PROPERTY_VALUE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_PHOTO_IBLOCK_PROPERTY_VALUE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $iblockPropertyValue;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_PHOTO_FILE_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_PHOTO_FILE_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $fileId;

	/** Key of the photo inside the property: `PROPERTY_{propertyId}_{propertyValueId}`. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_PHOTO_VALUE_CODE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_PHOTO_VALUE_CODE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $valueCode;

	/** Empty when the image input did not sign the photo, and then the photo cannot be resent. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_PHOTO_SIGNED_FILE_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PRODUCT_PHOTO_SIGNED_FILE_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $signedFileId;
}
