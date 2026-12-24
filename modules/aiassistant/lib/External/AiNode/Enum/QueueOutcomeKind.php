<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Enum;

enum QueueOutcomeKind: string
{
	case Success = 'success';
	case Error = 'error';
}
