<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Exception;

/**
 * Base of token issue failures. Carries an error code, never secret material.
 */
abstract class McpTokenException extends \Exception
{
	abstract public function getErrorCode(): string;

	abstract public function getHttpStatus(): int;
}
