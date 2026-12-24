<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Infrastructure\Rest\V3\Exception;

use Bitrix\Rest\V3\Exception\RestException;

final class ScheduledTaskStateRestException extends RestException
{
	protected const STATUS = '409 Conflict';

	public function getRegistryCode(): string
	{
		return 'AIASSISTANT_SCHEDULED_TASK_INVALID_STATE';
	}

	protected function getMessagePhraseCode(): string
	{
		return 'AIASSISTANT_REST_V3_SCHEDULED_TASK_INVALID_STATE';
	}
}
