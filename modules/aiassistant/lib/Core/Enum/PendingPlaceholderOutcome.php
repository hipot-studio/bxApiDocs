<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

/**
 * What a terminal path did to the pending placeholder of a turn. Only Untouched leaves a bubble that
 * is still there to be written to; Retry asks the callback transport to deliver the same event again.
 */
enum PendingPlaceholderOutcome: string
{
	case Deleted = 'deleted';
	case Finalized = 'finalized';
	case None = 'none';
	case Retry = 'retry';
	case Untouched = 'untouched';
}
