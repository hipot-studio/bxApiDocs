<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\ToolSet;

enum ProductGroup: string
{
	case Tasks = 'mcp.tasks';
	case Crm = 'mcp.crm';
	case UsersChat = 'mcp.users_chat';
	case Hr = 'mcp.hr';
	case Invitations = 'mcp.invitations';
	case Mail = 'mcp.mail';
	case Bi = 'mcp.bi';
}
