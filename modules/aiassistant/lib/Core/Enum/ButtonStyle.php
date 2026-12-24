<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

enum ButtonStyle: string
{
	case Primary = 'primary';
	case Secondary = 'secondary';
	case Base = 'base';
	case AiAssistant = 'ai-assistant';
}
