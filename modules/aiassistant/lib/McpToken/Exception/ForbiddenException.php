<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Exception;

class ForbiddenException extends McpTokenException
{
	public function getErrorCode(): string
	{
		return 'MCP_TOKEN_FORBIDDEN';
	}

	public function getHttpStatus(): int
	{
		return 403;
	}
}
