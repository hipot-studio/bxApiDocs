<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template;

use Bitrix\Rest\V3\Exception\SkipWriteToLogException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;

class RelationConflictException extends TemplateRestException implements SkipWriteToLogException
{
	protected const STATUS = '409 Conflict';

	protected function getMessagePhraseCode(): string
	{
		return 'TASKS_V2_REST_EXCEPTION_TEMPLATE_RELATION_CONFLICT';
	}
}
