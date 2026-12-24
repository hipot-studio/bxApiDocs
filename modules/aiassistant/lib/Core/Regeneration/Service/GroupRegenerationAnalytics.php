<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Regeneration\Service;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Throwable;

/** Emits the quota event from either the accepted start or its late callback, never both. */
final class GroupRegenerationAnalytics
{
	public function __construct(
		private readonly GroupRegenerationQuota $quota,
		private readonly AnalyticsService $analytics,
	)
	{
	}

	public function sendForConfirmedContext(int $triggerMessageId, string $contextId, ?MessageDto $source): void
	{
		if ($source === null || $source->id !== $triggerMessageId || $contextId === '')
		{
			return;
		}

		try
		{
			$chatAnalytics = $this->analytics->getChatAnalytics($triggerMessageId);
			if (
				$chatAnalytics === null
				|| ($chatAnalytics['chatId'] ?? null) !== $source->chatId
				|| ($chatAnalytics['userId'] ?? null) !== $source->authorId
			)
			{
				return;
			}

			$answerMessageId = $this->quota->claimLimitEventForContext($triggerMessageId, $contextId);
			if ($answerMessageId !== null)
			{
				$this->analytics->sendGroupRegenerationLimitEvent($chatAnalytics, $source, $answerMessageId);
			}
		}
		catch (Throwable)
		{
			// Analytics must never change the accepted regeneration or callback result.
		}
	}
}
