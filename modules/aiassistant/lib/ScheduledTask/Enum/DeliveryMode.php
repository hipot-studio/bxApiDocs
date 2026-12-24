<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Enum;

/**
 * Where the scheduled task result is delivered.
 * Origin and Custom target a stored chat id (the chat the task was created from /
 * an explicitly chosen one). New gets a chat of its own, created on the first run
 * and stored in the same field.
 */
enum DeliveryMode: string
{
	case Origin = 'origin';
	case New = 'new';
	case Custom = 'custom';

	public function requiresChatId(): bool
	{
		return $this === self::Origin || $this === self::Custom;
	}
}
