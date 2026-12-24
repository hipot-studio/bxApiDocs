<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Infrastructure\Rest\V3\Exception;

use Bitrix\Rest\V3\Exception\RestException;

final class ScheduledTaskEmptyUpdateRestException extends RestException
{
	public function getRegistryCode(): string
	{
		return 'AIASSISTANT_SCHEDULED_TASK_EMPTY_UPDATE';
	}

	protected function getMessagePhraseCode(): string
	{
		return 'AIASSISTANT_REST_V3_SCHEDULED_TASK_EMPTY_UPDATE';
	}
}
