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
use Bitrix\Timeman\V2\Infrastructure\Rest\Controller\Record\Comment;

#[ResolvedBy(Comment::class)]
#[Title(new LocalizableMessage(
	code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_TITLE',
	phraseSrcFile: __FILE__,
))]
#[Description(new LocalizableMessage(
	code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_DESCRIPTION',
	phraseSrcFile: __FILE__,
))]
class RecordCommentDto extends Dto
{
	#[Sortable]
	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $id;

	#[Filterable]
	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_RECORDID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_RECORDID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $recordId;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_AUTHORID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_AUTHORID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $authorId;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_TEXT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_TEXT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $text;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_TEXTPLAIN_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_TEXTPLAIN_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $textPlain;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_CREATEDAT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_RECORDCOMMENT_CREATEDAT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DateTime $createdAt;
}
