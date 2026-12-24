<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\Main\HttpRequest;
use Bitrix\Main\Validation\Rule\PositiveNumber;

final class GenerationStopRequestDto
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $agentMessageId,
	)
	{
	}

	public static function createFromRequest(HttpRequest $request): self
	{
		$value = $request->get('agentMessageId');
		if (is_int($value))
		{
			return new self($value);
		}

		if (is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value) === 1)
		{
			$normalized = filter_var(
				$value,
				FILTER_VALIDATE_INT,
				['options' => ['min_range' => 1]],
			);
			if ($normalized !== false)
			{
				return new self($normalized);
			}
		}

		return new self(0);
	}
}
