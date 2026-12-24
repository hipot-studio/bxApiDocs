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
final class ConnectionDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_RESOURCES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType(ResourceSummaryDto::class)]
	public DtoCollection $resources;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_NEXTCURSOR_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $nextCursor;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_RESOURCEREF_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ResourceReferenceDto $resourceRef;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_TITLE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $title;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_NAME_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $name;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_KIND_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $kind;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_CAPABILITIES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ResourceCapabilitiesDto $capabilities;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_DATASETIDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType('int')]
	public array $datasetIds;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_VISIBILITY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public VisibilityDto $visibility;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_CREDENTIALSSAVED_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $credentialsSaved;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_NEXTACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public NextActionDto $nextAction;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_CORRELATIONID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $correlationId;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_MANIFESTHASH_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $manifestHash;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_MANIFEST_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ManifestDto $manifest;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_TABLEGROUPIDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType('int')]
	public array $tableGroupIds;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_LIMITATIONS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public LimitationsDto $limitations;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_STATUS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $status;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CONNECTION_RESULTS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType(TableVerificationDto::class)]
	public DtoCollection $results;
}
