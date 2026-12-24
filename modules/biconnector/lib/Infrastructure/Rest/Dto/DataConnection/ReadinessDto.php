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
final class ReadinessDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_READINESS_SUPPORTEDPLACEMENT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $supportedPlacement;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_READINESS_BIACCESS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $biAccess;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_READINESS_EXTERNALDATAADD_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $externalDataAdd;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_READINESS_TARIFF_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $tariff;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_READINESS_REGION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $region;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_READINESS_SOURCEKINDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType(SourceKindCapabilityDto::class)]
	public DtoCollection $sourceKinds;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_READINESS_AGENTAVAILABILITY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $agentAvailability;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_READINESS_APPCONTEXT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $appContext;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_READINESS_SQLVERIFICATION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public CapabilityCheckDto $sqlVerification;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_READINESS_BLOCKEDBY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType('string')]
	public array $blockedBy;
}
