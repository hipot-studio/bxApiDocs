<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

/**
 * What a single submission is charged as and to whom. The user is the one the turn is attributed
 * to, which on a repeat is the author of the original turn rather than whoever pressed the button,
 * so it is deliberately not the same value as the limiter and analytics keep using.
 */
final class UsageAttributionDto
{
	public function __construct(
		public readonly string $feature,
		public readonly int $userId,
	)
	{
	}
}
