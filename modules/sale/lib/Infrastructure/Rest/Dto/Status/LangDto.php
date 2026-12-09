<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Dto\Status;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Sale\Infrastructure\Rest\Dto\Mapping\Status\LangMapper;
use Bitrix\Sale\Infrastructure\Rest\Service\FieldAccessPolicy;

/**
 * Name and description of a status in a language: sale.status.lang.*.
 *
 * The composition is the one of the V1 schema (`Bitrix\Sale\Rest\View\StatusLang`). A row is keyed
 * by the status and the language together and has no identifier of its own; it is made and taken
 * away, never changed, as in V1.
 */
#[MappedBy(LangMapper::class)]
#[FieldAccess(FieldAccessPolicy::class)]
class LangDto extends Dto
{
	#[Filterable, Sortable]
	#[Required(['add'])]
	#[Editable(['add'])]
	#[Title(new LocalizableMessage('SALE_REST_V3_STATUS_LANG_STATUS_ID', null, null, __FILE__))]
	public ?string $statusId;

	#[Filterable, Sortable]
	#[Required(['add'])]
	#[Editable(['add'])]
	#[Title(new LocalizableMessage('SALE_REST_V3_STATUS_LANG_LID', null, null, __FILE__))]
	public ?string $lid;

	#[Filterable, Sortable]
	#[Required(['add'])]
	#[Editable(['add'])]
	#[Title(new LocalizableMessage('SALE_REST_V3_STATUS_LANG_NAME', null, null, __FILE__))]
	public ?string $name;

	#[Filterable, Sortable]
	#[Editable(['add'])]
	#[Title(new LocalizableMessage('SALE_REST_V3_STATUS_LANG_DESCRIPTION', null, null, __FILE__))]
	public ?string $description;
}
