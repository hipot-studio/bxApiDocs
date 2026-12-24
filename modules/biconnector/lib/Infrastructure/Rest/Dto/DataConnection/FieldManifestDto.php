<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class FieldManifestDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_FIELDMANIFEST_EXTERNALCODE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $externalCode;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_FIELDMANIFEST_NAME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $name;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_FIELDMANIFEST_TYPE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $type;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_FIELDMANIFEST_LABEL_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $label;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_FIELDMANIFEST_VISIBLE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $visible;
}
