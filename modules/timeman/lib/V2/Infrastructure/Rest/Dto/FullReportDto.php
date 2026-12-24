<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\RelationToMany;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Timeman\V2\Public\Dto\FullReport\FullReportAssessment;

#[Title(new LocalizableMessage(
	code: 'TIMEMAN_REST_DTO_FULLREPORT_TITLE',
	phraseSrcFile: __FILE__,
))]
#[Description(new LocalizableMessage(
	code: 'TIMEMAN_REST_DTO_FULLREPORT_DESCRIPTION',
	phraseSrcFile: __FILE__,
))]
class FullReportDto extends Dto
{
	#[Sortable]
	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $id;

	#[Filterable]
	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_USERID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_USERID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $userId;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_PERIODTYPE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_PERIODTYPE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $periodType;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_DATEFROM_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_DATEFROM_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DateTime $dateFrom;

	#[Filterable, Sortable]
	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_DATETO_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_DATETO_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DateTime $dateTo;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_TEXT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_TEXT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $text;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_TEXTPLAIN_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_TEXTPLAIN_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $textPlain;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_GENERATEDTEXT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_GENERATEDTEXT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $generatedText;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_GENERATEDBY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_GENERATEDBY_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $generatedBy;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_PLANS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_PLANS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $plans;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_ASSESSMENT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_ASSESSMENT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?FullReportAssessment $assessment;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_ASSESSEDBY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_ASSESSEDBY_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $assessedBy;

	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_ASSESSEDAT_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_ASSESSEDAT_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DateTime $assessedAt;

	#[RelationToMany('id', 'reportId', ['order' => ['id' => 'asc']])]
	#[ElementType(FullReportCommentDto::class)]
	#[Title(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_COMMENTS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TIMEMAN_REST_DTO_FULLREPORT_COMMENTS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public DtoCollection $comments;
}
