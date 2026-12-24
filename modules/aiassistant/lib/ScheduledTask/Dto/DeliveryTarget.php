<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Dto;

/**
 * Where a scheduled run publishes and which bot authors its messages.
 * A null bot keeps the default Marta bot; origin and dedicated task chats answer as BitrixGPT.
 */
final class DeliveryTarget
{
	public function __construct(
		public readonly int $chatId,
		public readonly ?int $botId = null,
	)
	{
	}
}
