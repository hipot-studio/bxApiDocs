<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpServer\ToolCatalog;

/** A bounded MCP response is rejected whole; no prefix may expose a partial catalog. */
final class ResponseLimitException extends \RuntimeException
{
}
