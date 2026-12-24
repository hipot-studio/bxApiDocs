<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class ManifestDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_MANIFEST_TABLES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType(TableManifestDto::class)]
	public DtoCollection $tables;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_MANIFEST_ACCEPTEDTRUNCATION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $acceptedTruncation;
}
