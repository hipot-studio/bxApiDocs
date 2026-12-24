<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class SourceKindCapabilityDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SOURCEKINDCAPABILITY_KIND_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $kind;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SOURCEKINDCAPABILITY_AVAILABILITY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $availability;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SOURCEKINDCAPABILITY_CAPABILITIES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ResourceCapabilitiesDto $capabilities;
}
