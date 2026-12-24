<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class ResourceReferenceDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCEREFERENCE_KIND_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $kind;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCEREFERENCE_SOURCEID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public int $sourceId;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCEREFERENCE_DATASETID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public int $datasetId;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCEREFERENCE_FILEREFERENCE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $fileReference;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCEREFERENCE_CSV_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public array $csv;
}
