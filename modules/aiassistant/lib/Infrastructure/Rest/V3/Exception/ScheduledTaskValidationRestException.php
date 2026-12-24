<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Infrastructure\Rest\V3\Exception;

use Bitrix\AiAssistant\ScheduledTask\Exception\ScheduledTaskValidationException;
use Bitrix\Rest\V3\Exception\RestException;

final class ScheduledTaskValidationRestException extends RestException
{
	public function __construct(
		private readonly ScheduledTaskValidationException $validationException,
	)
	{
		parent::__construct($validationException);
	}

	public function getRegistryCode(): string
	{
		return 'AIASSISTANT_SCHEDULED_TASK_INVALID_INPUT';
	}

	public function output(?string $responseLanguage = null): array
	{
		return [
			...parent::output($responseLanguage),
			'details' => $this->validationException->getDetails(),
		];
	}

	protected function getMessagePhraseCode(): string
	{
		return 'AIASSISTANT_REST_V3_SCHEDULED_TASK_INVALID_INPUT';
	}
}
