<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class TableVerificationDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLEVERIFICATION_DATASETID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public int $datasetId;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLEVERIFICATION_VISIBILITY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $visibility;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLEVERIFICATION_TYPES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $types;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLEVERIFICATION_COUNT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public VerificationCountDto $count;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_TABLEVERIFICATION_LIMITATIONS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public LimitationsDto $limitations;
}
