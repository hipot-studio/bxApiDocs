<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

enum VibePlusLimitState
{
	case NotApplicable;
	case TechnicalLimit;
	case BuyWithDemo;
	case BuyWithoutDemo;
}
