<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Unit of measure of a product.
 */
class MeasureDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MEASURE_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MEASURE_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $id;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MEASURE_CODE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MEASURE_CODE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $code;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MEASURE_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MEASURE_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $name;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MEASURE_IS_DEFAULT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MEASURE_IS_DEFAULT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $isDefault;
}
