<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class ApplyDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_APPLY_DATASETIDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType('int')]
	public array $datasetIds;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_APPLY_RESOURCEREF_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ResourceReferenceDto $resourceRef;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_APPLY_LIMITATIONS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public LimitationsDto $limitations;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_APPLY_CORRELATIONID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $correlationId;
}
