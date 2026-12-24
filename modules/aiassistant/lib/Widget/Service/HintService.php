<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Widget\Service;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Config\TooltipGate;
use Bitrix\AiAssistant\Config\TooltipTriggerRegistry;
use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Service\AiBot;
use Bitrix\AiAssistant\Trigger\Service\RunnerService;
use Bitrix\AiAssistant\Widget\Hint\HintSender;
use Bitrix\AiAssistant\Widget\Repository\HintWidgetRepository;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;

class HintService
{
	private const TTL_REDUCTION_IN_SECONDS = 300;

	public function __construct(
		protected HintWidgetRepository $hintWidgetRepository,
	)
	{
	}

	public function showHint(HintDto $hintDto): void
	{
		if (!$this->isHintAllowed($hintDto, reportBlock: true))
		{
			return;
		}

		$this->getHintSender()->sendHint($hintDto);
		$this->saveHintToSession($hintDto);
	}

	public function saveHintToSession(HintDto $hintDto): void
	{
		$this->hintWidgetRepository->add(
			$hintDto,
			$this->getRunnerService()->getTimeForCancelled() - self::TTL_REDUCTION_IN_SECONDS
		);
	}

	public function retrieveHintFromSession(int $userId): ?HintDto
	{
		$hintDto = $this->hintWidgetRepository->get($userId, new DateTime());
		if ($hintDto === null)
		{
			return null;
		}

		/*
		 * The gate is re-checked after the cache read on purpose: the cache key does not depend on
		 * option values, so a hint stored before its option was closed would otherwise live out
		 * the whole TTL. The stored record is kept: reopening the option makes the hint available again.
		 * The denial stays silent: this runs on every page render, and the block is already reported
		 * once by showHint().
		 */
		if (!$this->isHintAllowed($hintDto))
		{
			return null;
		}

		return $hintDto;
	}

	public function removeHintFromSession(int $userId, int $triggerProgressId = 0): void
	{
		$this->hintWidgetRepository->clear($userId, new DateTime(), $triggerProgressId);
	}

	public function clear(int $userId, int $triggerProgressId = 0): void
	{
		$this->removeHintFromSession($userId, $triggerProgressId);
	}

	public function showChatById(int $userId, string $chatId): void
	{
		$this->getHintSender()->showChatById($userId, $chatId);
	}

	/**
	 * @return array that contains the ID of the bot, and a hint if it exists in session storage
	 */
	public function init(int $userId): array
	{
		return [
			'botId' => $this->getAiBot()->getBotId(),
			'botAvatarUrl' => $this->getAiBot()->getBotAvatar(),
			'hint' => $this->retrieveHintFromSession($userId)?->toArray(),
		];
	}

	private function isHintAllowed(HintDto $hintDto, bool $reportBlock = false): bool
	{
		$triggerCode = (string)($hintDto->context['triggerCode'] ?? $hintDto->hintId);
		$decision = TooltipGate::getInstance()->resolveDecision($triggerCode);
		if ($decision->allowed)
		{
			return true;
		}

		if ($reportBlock)
		{
			$this->reportBlockedHint($hintDto->userId, (string)$decision->reason, $triggerCode);
		}

		return false;
	}

	private function reportBlockedHint(int $userId, string $reason, string $triggerCode): void
	{
		// The code may come from the request, so only a registry code is reported as a trigger id.
		$reportedCode = TooltipTriggerRegistry::getLevel($triggerCode) === null ? '' : $triggerCode;

		try
		{
			$this->getAnalyticsService()->sendTooltipBlockedEvent($userId, $reason, $reportedCode);
		}
		catch (\Throwable)
		{
			// Analytics must never break the gate early-exit.
		}
	}

	private function getHintSender(): HintSender
	{
		return ServiceLocator::getInstance()->get(HintSender::class);
	}

	private function getAiBot(): AiBot
	{
		return ServiceLocator::getInstance()->get(AiBot::class);
	}

	private function getRunnerService(): RunnerService
	{
		return ServiceLocator::getInstance()->get(RunnerService::class);
	}

	private function getAnalyticsService(): AnalyticsService
	{
		return ServiceLocator::getInstance()->get(AnalyticsService::class);
	}
}
