<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Exception;

final class ScheduledTaskValidationException extends \InvalidArgumentException
{
	public function __construct(
		private readonly string $field,
		private readonly string $reason,
		private readonly ?string $expected = null,
		private readonly array $allowedValues = [],
		private readonly array $conflictingFields = [],
	)
	{
		parent::__construct('Scheduled task input is invalid');
	}

	public function getField(): string
	{
		return $this->field;
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	public function getDetails(): array
	{
		$details = [
			'field' => $this->field,
			'reason' => $this->reason,
		];

		if ($this->expected !== null)
		{
			$details['expected'] = $this->expected;
		}
		if ($this->allowedValues !== [])
		{
			$details['allowedValues'] = $this->allowedValues;
		}
		if ($this->conflictingFields !== [])
		{
			$details['conflictingFields'] = $this->conflictingFields;
		}

		return $details;
	}
}
