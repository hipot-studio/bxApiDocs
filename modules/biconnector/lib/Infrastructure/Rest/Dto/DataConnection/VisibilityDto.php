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
final class VisibilityDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_VISIBILITY_TABLEGROUPIDS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType('int')]
	public array $tableGroupIds;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_VISIBILITY_SOURCEACCESSLEVEL_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public ?int $sourceAccessLevel;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_VISIBILITY_PRIVATE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public bool $private;
}
