<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Exception\Task;

use Bitrix\Main\SystemException;
use Throwable;

class RecurrenceValidationException extends SystemException
{
	public const INVALID_RULE = 'invalidRule';
	public const INVALID_END = 'invalidEnd';

	public function __construct(
		string $message,
		private readonly string $reason,
		private readonly string $fieldSuffix,
		?Throwable $previous = null,
	)
	{
		parent::__construct($message, 0, '', 0, $previous);
	}

	public static function forRule(
		string $message,
		string $fieldSuffix,
		?Throwable $previous = null,
	): self
	{
		return new self($message, self::INVALID_RULE, $fieldSuffix, $previous);
	}

	public static function forEnd(string $message, string $fieldSuffix): self
	{
		return new self($message, self::INVALID_END, $fieldSuffix);
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	public function getFieldSuffix(): string
	{
		return $this->fieldSuffix;
	}
}
