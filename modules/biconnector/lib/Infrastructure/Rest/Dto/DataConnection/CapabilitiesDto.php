<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class CapabilitiesDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CAPABILITIES_READINESS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ReadinessDto $readiness;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CAPABILITIES_NEXTACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public NextActionDto $nextAction;
}
