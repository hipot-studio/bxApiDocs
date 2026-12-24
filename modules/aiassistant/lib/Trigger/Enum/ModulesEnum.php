<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Enum;

enum ModulesEnum: string
{
	case ALL = 'all';
	case Crm = 'crm';
	case BizprocDesigner = 'bizprocdesigner';
}
