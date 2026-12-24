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
final class LimitationsDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_LIMITATIONS_ROWLIMIT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public int $rowLimit;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_LIMITATIONS_COMPLETENESSKNOWN_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $completenessKnown;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_LIMITATIONS_ACCEPTEDTRUNCATION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $acceptedTruncation;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_LIMITATIONS_MESSAGES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType('string')]
	public array $messages;
}
