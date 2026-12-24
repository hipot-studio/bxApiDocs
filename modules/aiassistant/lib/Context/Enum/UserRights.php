<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Context\Enum;

enum UserRights: string
{
	case NoCheck = 'NO_CHECK';
	case Check = 'CHECK';
}