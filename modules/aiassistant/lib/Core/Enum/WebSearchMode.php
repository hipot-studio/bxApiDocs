<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

enum WebSearchMode: string
{
	case Force = 'force';
	case Auto = 'auto';
	case Off = 'off';
}
