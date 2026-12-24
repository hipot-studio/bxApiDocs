<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Exception;

/**
 * A rejected issue request. The reason is carried in the error code so the controller can map it
 * onto the message the cloud form already shows for the same reason.
 */
class ValidationException extends McpTokenException
{
	public const TITLE_REQUIRED = 'MCP_TOKEN_TITLE_REQUIRED';
	public const TITLE_TOO_LONG = 'MCP_TOKEN_TITLE_TOO_LONG';
	public const INVALID_TTL = 'MCP_TOKEN_INVALID_TTL';
	public const SCOPES_REQUIRED = 'MCP_TOKEN_SCOPES_REQUIRED';
	public const INVALID_SCOPE = 'MCP_TOKEN_INVALID_SCOPE';

	public function __construct(private readonly string $errorCode = 'MCP_TOKEN_VALIDATION')
	{
		parent::__construct($errorCode);
	}

	public function getErrorCode(): string
	{
		return $this->errorCode;
	}

	public function getHttpStatus(): int
	{
		return 400;
	}
}
