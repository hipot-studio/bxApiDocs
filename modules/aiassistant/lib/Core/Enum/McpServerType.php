<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

/**
 * MCP Server Types
 */
enum McpServerType: string
{
	case Internal = 'internal';
	case External = 'external';
	case Ragnarok = 'ragnarok';
}
