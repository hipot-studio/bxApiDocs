<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Infrastructure\Rest\Dto\DataConnection;

use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionFieldAccessProvider;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

#[FieldAccess(DataConnectionFieldAccessProvider::class)]
final class VerificationCountDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_VERIFICATIONCOUNT_SOURCE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?int $source;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_VERIFICATIONCOUNT_BI_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?int $bi;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_VERIFICATIONCOUNT_STATUS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $status;
}
