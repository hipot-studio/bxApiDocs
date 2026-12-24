<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

enum RouterMode: string
{
	case Orchestrated = 'orchestrated';
	case SingleTurn = 'single_turn';
}
