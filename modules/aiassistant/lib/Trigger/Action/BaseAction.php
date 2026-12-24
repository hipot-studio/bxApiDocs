<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Config\TooltipGate;
use Bitrix\AiAssistant\Core\Dto\HintButton;
use Bitrix\AiAssistant\Core\Enum\ButtonStyle;
use Bitrix\AiAssistant\Trigger\Dto\ChatContextDto;
use Bitrix\AiAssistant\Trigger\Enum\ProgressStatusEnum;
use Bitrix\AiAssistant\Trigger\Enum\RestartStatusEnum;
use Bitrix\AiAssistant\Trigger\Repository\ProgressRepository;
use Bitrix\AiAssistant\Trigger\Repository\RestartRepository;
use Bitrix\AiAssistant\Trigger\Repository\TriggerRepository;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;

abstract class BaseAction
{
	protected ProgressRepository $progressRepository;
	protected RestartRepository $restartRepository;
	protected TriggerRepository $triggerRepository;

	protected mixed $context;
	protected bool $welcomeRun = false;

	abstract public static function getCode(): string;

	abstract protected function shouldRunAction(TriggerInitDto $triggerInitDto): bool;

	abstract protected function runAction(int $userId, int $progressId): bool;

    abstract protected function needCompleteAfterRun(): bool;

	public function shouldRun(TriggerInitDto $triggerInitDto): bool
	{
		return $this->shouldRunAction($triggerInitDto);
	}

	public function run(int $userId, int $progressId): bool
	{
		return $this->runAction($userId, $progressId);
	}

	public function shouldRetryAfterFailure(): bool
	{
		return false;
	}

	public function afterRun(TriggerInitDto $triggerInitDto, int $progressId): void
	{
		if ($this->needCompleteAfterRun())
		{
			$this->complete($triggerInitDto, $progressId);
		}

		$this->afterRunAction($triggerInitDto, $progressId);
	}

	public function complete(TriggerInitDto $triggerInitDto, int $progressId): void
	{
		$this->setProgress(
			$progressId,
			$triggerInitDto,
			ProgressStatusEnum::Completed,
		);

		$this->completeAction($progressId, $triggerInitDto->userId);
	}

	public function click(int $progressId, TriggerInitDto $triggerInitDto): void
	{
		$this->setProgress(
			$progressId,
			$triggerInitDto,
			ProgressStatusEnum::Click,
		);

		$this->clickAction($progressId, $triggerInitDto->userId);
	}

	public function start(int $progressId, TriggerInitDto $triggerInitDto): void
	{
		$this->setProgress(
			$progressId,
			$triggerInitDto,
			ProgressStatusEnum::InProgress
		);

		$this->startAction($progressId, $triggerInitDto->userId);
	}

	public function cancel(int $progressId, TriggerInitDto $triggerInitDto): void
	{
		$this->setProgress(
			$progressId,
			$triggerInitDto,
			ProgressStatusEnum::Cancelled,
		);

		$this->cancelAction($progressId, $triggerInitDto->userId);
	}

	public function reject(int $progressId, TriggerInitDto $triggerInitDto): void
	{
		$this->setProgress(
			$progressId,
			$triggerInitDto,
			ProgressStatusEnum::Rejected,
			RestartStatusEnum::Rejected
		);

		$this->rejectAction($progressId, $triggerInitDto->userId);
	}

	public function getContext(): mixed
	{
		return $this->context;
	}

	public function setContext(mixed $context): void
	{
		$this->context = $context;
	}

	public function setWelcomeRun(bool $welcomeRun): void
	{
		$this->welcomeRun = $welcomeRun;
	}

	protected function isWelcomeRun(): bool
	{
		return $this->welcomeRun;
	}

	public function isEntityBound(): bool
	{
		return false;
	}

	public function isDirectExecutionAllowed(): bool
	{
		return true;
	}

	/**
	 * Whether chats created for this action are served by the agent routing mode.
	 * A property of the action itself: it takes no message, no chat and no page context.
	 */
	public function isAgentRoutedChat(): bool
	{
		return false;
	}

	/**
	 * Raw IM entity type this action accepts, or null for no restriction.
	 * Compared against \Bitrix\Im\V2\Chat::getEntityType() by the suggestion renderer.
	 */
	public function supportedEntityType(): ?string
	{
		return null;
	}

	public function getChatContext(): ChatContextDto
	{
		return new ChatContextDto();
	}

	public function getMessage(?string $entityId = null): string
	{
		return '';
	}

	public function getSuggestedTitle(?string $entityId = null): ?string
	{
		return null;
	}

	/**
	 * @param int $chatId Chat the initial message is posted into (0 when unknown).
	 * @return HintButton[]
	 */
	public function getInitialButtons(int $userId, ?string $entityId, int $chatId = 0): array
	{
		return [];
	}

	public function shouldNotifyInitialMessage(): bool
	{
		return false;
	}

	public function getExistingChatMessage(string $entityId): string
	{
		return '';
	}

	/**
	 * @return HintButton[]
	 */
	public function getExistingChatButtons(int $userId, string $entityId, int $chatId): array
	{
		return [];
	}

	protected function afterRunAction(TriggerInitDto $triggerInitDto, int $progressId): void
	{

	}

	protected function startAction(int $progressId, int $userId): void
	{

	}

	protected function completeAction(int $progressId, int $userId): void
	{

	}

	protected function clickAction(int $progressId, int $userId): void
	{

	}

	protected function cancelAction(int $progressId, int $userId): void
	{

	}

	protected function rejectAction(int $progressId, int $userId): void
	{

	}

	protected function setProgress(
		$progressId,
		TriggerInitDto $triggerInitDto,
		ProgressStatusEnum $progressStatus,
		RestartStatusEnum $restartStatus = null
	): void
	{
		$this->getProgressRepository()->setProgress($progressId, $progressStatus);

		if ($restartStatus !== null && $triggerInitDto->getRestartRuleEnum())
		{
			$this->getRestartRepository()->update(
				$triggerInitDto,
				(new DateTime())->getTimestamp(),
				$restartStatus
			);
		}
	}

	protected function rejectTriggerForUser(TriggerInitDto $triggerInitDto): void
	{
		$this->getProgressRepository()->rejectTrigger($triggerInitDto->userId, $triggerInitDto->triggerId);

		if ($triggerInitDto->getRestartRuleEnum() !== null)
		{
			$this->getRestartRepository()->rejectTrigger($triggerInitDto->userId, $triggerInitDto->triggerId);
		}
	}

	protected function getProgressRepository(): ProgressRepository
	{
		if (empty($this->progressRepository))
		{
			$this->progressRepository = ServiceLocator::getInstance()->get(ProgressRepository::class);
		}

		return $this->progressRepository;
	}

	protected function getRestartRepository(): RestartRepository
	{
		if (empty($this->restartRepository))
		{
			$this->restartRepository = ServiceLocator::getInstance()->get(RestartRepository::class);
		}

		return $this->restartRepository;
	}

	protected function getTriggerRepository(): TriggerRepository
	{
		if (empty($this->triggerRepository))
		{
			$this->triggerRepository = ServiceLocator::getInstance()->get(TriggerRepository::class);
		}

		return $this->triggerRepository;
	}

	/**
	 * @param array<string, string> $buttonConfigs
	 * @param string|null $command
	 * @param array<string, mixed>|null $commandData
	 * @param ButtonStyle $style
	 * @return HintButton[]
	 */
	protected function createButtons(
		array $buttonConfigs,
		?string $command = null,
		?array $commandData = null,
		ButtonStyle $style = ButtonStyle::Base
	): array
	{
		if (!Feature::getInstance()->isSuggestsEnabled())
		{
			return [];
		}

		$effectiveStyle = $this->isBitrixGptV2TriggersEnabled()
			? ButtonStyle::AiAssistant
			: $style;

		$buttons = [];
		foreach ($buttonConfigs as $type => $messageKey)
		{
			$title = Loc::getMessage($messageKey) ?? '';

			$buttonData = [
				'title' => $title,
				'text' => $title,
				'style' => $effectiveStyle,
				'keepActive' => false,
			];

			if ($command !== null)
			{
				$buttonData['command'] = $command;
				$buttonData['keepActive'] = true;
			}

			if ($commandData !== null)
			{
				$buttonData['commandData'] = array_merge(
					$commandData,
					['type' => $type]
				);
			}

			$buttons[] = new HintButton(...$buttonData);
		}

		return $buttons;
	}

	/**
	 * Gate decision for this very action, to be asked before any write inside shouldRunAction().
	 * RunnerService asks the same question earlier, but it is not the only entry point:
	 * ChatManager::getMessageForEmptyChat() calls an action directly.
	 */
	protected function isTooltipAllowed(): bool
	{
		return TooltipGate::getInstance()->resolveDecision(static::getCode())->allowed;
	}

	protected function isBitrixGptV2TriggersEnabled(): bool
	{
		return Feature::getInstance()->isBitrixGptV2Available('enable_copilot_triggers');
	}
}
