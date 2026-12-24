<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Store: the one a document product row points at, and the one the wizard offers to pick.
 */
class StoreDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $id;

	/** Title of the store, or its address when the title is empty. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_TITLE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_TITLE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $title;

	/** Only a store of a dictionary carries it: a store named by a document row is not a choice. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_IS_DEFAULT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_IS_DEFAULT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?bool $isDefault;
}
