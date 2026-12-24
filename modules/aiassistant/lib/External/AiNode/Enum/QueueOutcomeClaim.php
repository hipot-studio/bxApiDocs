<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Enum;

enum QueueOutcomeClaim: string
{
	case Dispatch = 'dispatch';
	case Duplicate = 'duplicate';
	case Dispatching = 'dispatching';
}
