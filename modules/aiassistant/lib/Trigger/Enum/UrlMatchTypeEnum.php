<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Enum;

enum UrlMatchTypeEnum: string
{
	case DoNotCompare = 'do_not_compare';
	case Exact = 'exact';
	case IgnoreDigits = 'ignore_digits';
}
