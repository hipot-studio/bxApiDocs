<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

/**
 * DTO for sending a form feedback submission to Marta (FORM-01 contract)
 * Note: userId is used by the client for request signing and is intentionally
 * excluded from the wire payload (toArray())
 */
final class FormFeedbackScoreDto
{
	/**
	 * @param array<string, string[]> $values Sanitized form values (field code => list of string values)
	 */
	public function __construct(
		public readonly string $traceId,
		public readonly int $messageId,
		public readonly int $resultId,
		public readonly int $formId,
		public readonly string $formSec,
		public readonly array $values,
		public readonly int $userId,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'trace_id' => $this->traceId,
			'message_id' => $this->messageId,
			'result_id' => $this->resultId,
			'form' => [
				'id' => $this->formId,
				'sec' => $this->formSec,
			],
			'values' => $this->values,
		];
	}
}
