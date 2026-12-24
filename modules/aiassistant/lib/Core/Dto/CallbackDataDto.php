<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

class CallbackDataDto
{
	public function __construct(
		readonly ChatContextDto $chatContext,
		readonly array $responseBody = [],
		readonly ?array $sessionData = null,
		readonly bool $externalOperationMayContinue = false,
		readonly ?string $externalOperationParseReason = null,
	)
	{
	}

	public static function fromArray(array $data): self
	{
		$responseBody = is_array($data['responseBody'] ?? null) ? $data['responseBody'] : [];
		$externalOperationMayContinue = false;
		$externalOperationParseReason = null;
		if (array_key_exists('external_operation_may_continue', $responseBody))
		{
			if (is_bool($responseBody['external_operation_may_continue']))
			{
				$externalOperationMayContinue = $responseBody['external_operation_may_continue'];
			}
			else
			{
				$externalOperationParseReason = 'not_boolean';
			}
		}

		return new self(
			$data['chatContext'],
			$responseBody,
			$data['sessionData'] ?? null,
			$externalOperationMayContinue,
			$externalOperationParseReason,
		);
	}
}
