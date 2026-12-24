<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpServer\Protocol;

/** Carries a transport-level limiter outcome out of the JSON-RPC dispatch boundary. */
final class ToolCallQuotaException extends \RuntimeException
{
	public function __construct(public readonly string $outcome)
	{
		parent::__construct('Tool call quota is unavailable');
	}
}
