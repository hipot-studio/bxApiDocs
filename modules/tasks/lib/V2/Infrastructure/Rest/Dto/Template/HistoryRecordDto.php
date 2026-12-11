<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\History\ErrorDto;

class HistoryRecordDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $id;

	#[Filterable]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_TEMPLATE_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_TEMPLATE_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $templateId;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_TYPE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_TYPE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $type;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_CREATED_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_CREATED_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DateTime $created;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_MESSAGE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_MESSAGE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $message;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_RELATED_TASK_ID_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_RELATED_TASK_ID_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?int $relatedTaskId;

	#[ElementType(ErrorDto::class)]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_ERRORS_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_RECORD_ERRORS_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?DtoCollection $errors;
}
