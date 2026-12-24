<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Exception;

/**
 * Issuing could not complete safely (no CSPRNG, storage failure). Fail closed: no token is
 * returned and nothing is written.
 */
class IssueFailedException extends McpTokenException
{
	public function getErrorCode(): string
	{
		return 'MCP_TOKEN_ISSUE_FAILED';
	}

	public function getHttpStatus(): int
	{
		return 500;
	}
}
