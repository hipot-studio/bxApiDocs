<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping\RealizationDocumentMapper;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Item of the list of realizations.
 *
 * A realization looks like a document of the sales type, but it is a shipment of an order underneath, so
 * the fields of the item have little in common with those of a store document beyond the code of the state.
 * The state comes with a name of its own: the old layer sent the colours of the chip along with it, and
 * those belong to the client, not to the contract.
 */
#[MappedBy(RealizationDocumentMapper::class)]
class RealizationDocumentDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public int $id;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_TITLE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_TITLE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public string $title;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_DOC_TYPE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_DOC_TYPE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public string $docType;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_ACCOUNT_NUMBER_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_ACCOUNT_NUMBER_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $accountNumber;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_STATUS_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_STATUS_DESCRIPTION', phraseSrcFile: __FILE__))]
	public string $status;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_STATUS_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_STATUS_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public string $statusName;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_TOTAL_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_TOTAL_DESCRIPTION', phraseSrcFile: __FILE__))]
	public MoneyDto $total;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_DATE_INSERT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_DATE_INSERT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?DateTime $dateInsert;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_DATE_UPDATE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_DATE_UPDATE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?DateTime $dateUpdate;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_CLIENT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_CLIENT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?ClientDto $client;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_RESPONSIBLE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_REALIZATION_RESPONSIBLE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?UserDto $responsible;
}
