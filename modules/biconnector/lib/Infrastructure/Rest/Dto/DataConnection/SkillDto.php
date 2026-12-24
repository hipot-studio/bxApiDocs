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
final class SkillDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SKILL_REVISION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $revision;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SKILL_RULES_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $rules;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SKILL_SECTIONS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[ElementType(SkillSectionDto::class)]
	public DtoCollection $sections;

	#[Title(new LocalizableMessage(
		code: 'BICONNECTOR_DATA_CONNECTION_SKILL_NEXT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	public string $next;
}
