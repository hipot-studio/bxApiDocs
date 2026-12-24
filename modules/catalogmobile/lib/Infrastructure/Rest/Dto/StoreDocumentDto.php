<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping\StoreDocumentMapper;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Item of the list of store documents.
 *
 * The set of fields is constant and does not depend on the type of the document: the old layer built the
 * item out of the field configuration of the editor card, so a field with no value simply disappeared and
 * two documents of one list answered with different sets of keys.
 */
#[MappedBy(StoreDocumentMapper::class)]
class StoreDocumentDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public int $id;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_TITLE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_TITLE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $title;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_DOC_TYPE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_DOC_TYPE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public string $docType;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_DOC_NUMBER_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_DOC_NUMBER_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $docNumber;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_STATUS_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_STATUS_DESCRIPTION', phraseSrcFile: __FILE__))]
	public string $status;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_TOTAL_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_TOTAL_DESCRIPTION', phraseSrcFile: __FILE__))]
	public MoneyDto $total;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_DATE_CREATE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_DATE_CREATE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?DateTime $dateCreate;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_DATE_MODIFY_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_DATE_MODIFY_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?DateTime $dateModify;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_DATE_DOCUMENT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_DATE_DOCUMENT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?DateTime $dateDocument;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_CONTRACTOR_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_CONTRACTOR_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $contractorId;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_RESPONSIBLE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_STORE_DOCUMENT_RESPONSIBLE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?UserDto $responsible;
}
