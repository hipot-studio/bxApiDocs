<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Exception;

class LimitException extends McpTokenException
{
	public function getErrorCode(): string
	{
		return 'MCP_TOKEN_LIMIT';
	}

	public function getHttpStatus(): int
	{
		return 400;
	}
}
