<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpServer\ToolCatalog;

/**
 * The requested tool name is not in the caller's catalog: either it does not exist or the caller
 * may not list it. Both answers are the same protocol error (-32602) - the catalog is the truth.
 */
class UnknownToolException extends \Exception
{
}
