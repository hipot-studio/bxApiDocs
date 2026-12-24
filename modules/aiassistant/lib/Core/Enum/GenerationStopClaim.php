<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

/**
 * Outcome of picking a stop intent up on the polling endpoint. The endpoint answers Marta the same
 * way for both claimed cases - the interrupt is still due - but only the first pickup is worth a
 * log line, and only it may be treated as "this poll is the one that handed the stop over".
 */
enum GenerationStopClaim
{
	case NotRequested;
	case JustClaimed;
	case AlreadyClaimed;

	public function isRequested(): bool
	{
		return $this !== self::NotRequested;
	}
}
