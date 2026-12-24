<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Client of a realization: the company and the contacts the order of the shipment is bound to.
 *
 * Only the bindings are given, not the entities behind them: the old layer answered with the entity
 * information of the CRM editor - requisites, communications, name templates - and that is the internal
 * shape of a card, not a public contract. The right to read every entity is checked all the same, and an
 * entity the caller may not read is left out rather than answered with a placeholder of the interface.
 */
class ClientDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_CLIENT_COMPANY_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_CLIENT_COMPANY_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $companyId;

	/**
	 * Ids of the contacts of the order.
	 *
	 * @var int[]
	 */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_CLIENT_CONTACT_IDS_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_CLIENT_CONTACT_IDS_DESCRIPTION', phraseSrcFile: __FILE__))]
	public array $contactIds;
}
