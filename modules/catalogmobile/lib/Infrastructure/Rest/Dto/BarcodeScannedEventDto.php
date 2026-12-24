<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Payload of a barcode scanner relay event.
 *
 * `id` is the id of the scanning session opened by the web page, not a product or document id.
 */
class BarcodeScannedEventDto extends Dto
{
	#[NotEmpty]
	#[Required(['add'])]
	#[Editable(['add'])]
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_BARCODE_SCANNED_EVENT_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_BARCODE_SCANNED_EVENT_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public string $id;

	#[NotEmpty]
	#[Required(['add'])]
	#[Editable(['add'])]
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_BARCODE_SCANNED_EVENT_BARCODE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_BARCODE_SCANNED_EVENT_BARCODE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public string $barcode;
}
