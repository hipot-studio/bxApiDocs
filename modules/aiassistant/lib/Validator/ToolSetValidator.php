<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Validator;

use Bitrix\AiAssistant\Exceptions\ValidationException;

class ToolSetValidator
{
	private const UNSUPPORTED_CHARS_PATTERN = '/[^a-zA-Z0-9_-]/';

	public function validateToolSetId(string $toolSetId): array
	{
		$parts = explode('.', $toolSetId, 2);
		if (count($parts) !== 2)
		{
			throw new ValidationException("Invalid tool set ID format: {$toolSetId}. Expected 'moduleId.toolSetCode'");
		}

		foreach ($parts as $part)
		{
			if (preg_match(self::UNSUPPORTED_CHARS_PATTERN, $part))
			{
				throw new ValidationException("Invalid characters in tool set ID: {$toolSetId}. Only alphanumeric characters, underscores, dots, and hyphens are allowed");
			}
		}

		return $parts;
	}

	public function validateToolId(string $toolId): void
	{
		$parts = explode('.', $toolId);
		if (count($parts) !== 3)
		{
			throw new ValidationException("Invalid tool ID format: {$toolId}. Expected 'moduleId.toolSetCode.toolName'");
		}

		foreach ($parts as $part)
		{
			if (preg_match(self::UNSUPPORTED_CHARS_PATTERN, $part))
			{
				throw new ValidationException("Invalid characters in tool ID: {$toolId}. Only alphanumeric characters, underscores, dots, and hyphens are allowed");
			}
		}
	}

	public function isValidToolSetId(string $toolSetId): bool
	{
		try
		{
			$this->validateToolSetId($toolSetId);

			return true;
		}
		catch (ValidationException)
		{
			return false;
		}
	}

	public function isValidToolId(string $toolId): bool
	{
		try
		{
			$this->validateToolId($toolId);

			return true;
		}
		catch (ValidationException)
		{
			return false;
		}
	}
}
