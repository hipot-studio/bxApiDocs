<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Image of a product together with the preview generated for it.
 *
 * The shape repeats what the mobile file helper emits, so the two layers describe a file the same way.
 */
class FileDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $id;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $name;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_TYPE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_TYPE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $type;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_URL_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_URL_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $url;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_WIDTH_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_WIDTH_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $width;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_HEIGHT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_HEIGHT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $height;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_PREVIEW_URL_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_PREVIEW_URL_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $previewUrl;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_PREVIEW_WIDTH_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_PREVIEW_WIDTH_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $previewWidth;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_PREVIEW_HEIGHT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_FILE_PREVIEW_HEIGHT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $previewHeight;
}
