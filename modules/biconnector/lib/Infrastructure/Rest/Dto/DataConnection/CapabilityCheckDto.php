<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class CapabilityCheckDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CAPABILITYCHECK_STATUS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $status;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_CAPABILITYCHECK_MESSAGE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $message;
}
