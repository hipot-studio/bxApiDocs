<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Infrastructure\Rest\V3\Exception;

use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

final class ScheduledTaskLimitRestException extends RestException implements SkipWriteToLogException
{
	protected const STATUS = '409 Conflict';

	public function getRegistryCode(): string
	{
		return 'AIASSISTANT_SCHEDULED_TASK_LIMIT_EXCEEDED';
	}

	protected function getMessagePhraseCode(): string
	{
		return 'AIASSISTANT_REST_V3_SCHEDULED_TASK_LIMIT_EXCEEDED';
	}
}
