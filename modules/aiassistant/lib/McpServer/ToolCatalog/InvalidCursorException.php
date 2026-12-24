<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpServer\ToolCatalog;

/** A tools/list cursor does not belong to the current catalog snapshot. */
final class InvalidCursorException extends \InvalidArgumentException
{
}
