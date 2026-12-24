<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Hint;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Trigger\Repository\ProgressRepository;
use Bitrix\AiAssistant\Trigger\Repository\UserTriggerStateRepository;
use Bitrix\AiAssistant\Widget\Service\HintService;
use Bitrix\Main\DI\ServiceLocator;

class HintTriggerHandler
{
	public function __construct(
		private readonly HintService $hintService,
		private readonly ProgressRepository $progressRepo,
		private readonly UserTriggerStateRepository $userStateRepo,
	)
	{
	}

	public function handle(HintDto $hintDto): void
	{
		$progressId = (int)$hintDto->triggerProgressId;
		if ($progressId > 0)
		{
			$triggerId = $this->progressRepo->getTriggerIdByProgressId($progressId, $hintDto->userId);
			if ($triggerId !== null && $this->userStateRepo->isClosedByUser($hintDto->userId, $triggerId))
			{
				// R-BLOCK-004: the user dismissed this tooltip earlier, so future shows are suppressed.
				$this->sendBlockedAnalytics($hintDto);

				return;
			}
		}

		$this->hintService->showHint($hintDto);
	}

	private function sendBlockedAnalytics(HintDto $hintDto): void
	{
		try
		{
			ServiceLocator::getInstance()->get(AnalyticsService::class)->sendTooltipBlockedEvent(
				$hintDto->userId,
				'R-BLOCK-004',
				(string)($hintDto->context['triggerCode'] ?? $hintDto->hintId),
			);
		}
		catch (\Throwable)
		{
			// Analytics must never break hint suppression.
		}
	}
}
