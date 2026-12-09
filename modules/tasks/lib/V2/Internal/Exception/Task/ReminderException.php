<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Exception\Task;

use Bitrix\Main\SystemException;

class ReminderException extends SystemException
{
	public function __construct(
		string $message = '',
		private readonly ?string $reminderErrorCode = null,
		private readonly ?string $field = null,
		private readonly ?string $reason = null,
	)
	{
		parent::__construct($message);
	}

	public static function fromReminderError(string $code, ?string $field = null, ?string $reason = null): self
	{
		return new self($code, $code, $field, $reason);
	}

	public function getReminderErrorCode(): ?string
	{
		return $this->reminderErrorCode;
	}

	public function getField(): ?string
	{
		return $this->field;
	}

	public function getReason(): ?string
	{
		return $this->reason;
	}
}
