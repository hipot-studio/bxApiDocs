<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Enum\PendingPlaceholderOutcome;

/** @internal */
final class ExpiredSessionDispatchResult
{
	public function __construct(
		public readonly PendingPlaceholderOutcome $placeholderOutcome,
		public readonly ?string $terminalOutcome = null,
	)
	{
	}
}
