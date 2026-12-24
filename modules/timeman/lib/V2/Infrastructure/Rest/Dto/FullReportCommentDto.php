<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\ResolvedBy;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Timeman\V2\Infrastructure\Rest\Controller\FullReport\Comment;
use Bitrix\Timeman\V2\Infrastructure\Rest\Localization\CopilotNameMessage;

#[ResolvedBy(Comment::class)]
#[Title(new LocalizableMessage(
	code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_TITLE',
	phraseSrcFile: __FILE__,
))]
#[Description(new CopilotNameMessage(
	code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_DESCRIPTION',
	phraseSrcFile: __FILE__,
))]
class FullReportCommentDto extends Dto
{
	#[Sortable]
	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $id;

	#[Filterable]
	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_REPORTID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_REPORTID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $reportId;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_AUTHORID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_AUTHORID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $authorId;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_TEXT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_TEXT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $text;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_TEXTPLAIN_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_TEXTPLAIN_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $textPlain;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_CREATEDAT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORTCOMMENT_CREATEDAT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DateTime $createdAt;
}
