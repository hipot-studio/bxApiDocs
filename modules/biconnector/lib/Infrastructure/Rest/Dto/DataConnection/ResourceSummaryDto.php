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
final class ResourceSummaryDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCESUMMARY_RESOURCEREF_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ResourceReferenceDto $resourceRef;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCESUMMARY_TITLE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $title;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCESUMMARY_NAME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $name;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCESUMMARY_KIND_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $kind;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCESUMMARY_CAPABILITIES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ResourceCapabilitiesDto $capabilities;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCESUMMARY_DATASETIDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType('int')]
	public array $datasetIds;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCESUMMARY_VISIBILITY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public VisibilityDto $visibility;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_RESOURCESUMMARY_CREDENTIALSSAVED_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $credentialsSaved;
}
