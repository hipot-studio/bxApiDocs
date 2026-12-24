<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class ResourceCapabilitiesDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCECAPABILITIES_CREATE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $create;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCECAPABILITIES_SCHEMA_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $schema;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCECAPABILITIES_SAMPLE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $sample;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCECAPABILITIES_VERIFY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $verify;
}
