<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\History;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

class ErrorDto extends Dto
{
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_ERROR_CODE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_ERROR_CODE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $code;

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_ERROR_MESSAGE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_DTO_TEMPLATE_HISTORY_ERROR_MESSAGE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public ?string $message;
}
