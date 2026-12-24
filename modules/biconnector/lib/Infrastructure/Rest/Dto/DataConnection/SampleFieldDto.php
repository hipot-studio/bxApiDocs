<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class SampleFieldDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SAMPLEFIELD_NAME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $name;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SAMPLEFIELD_TYPE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $type;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SAMPLEFIELD_DESCRIPTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $description;
}
