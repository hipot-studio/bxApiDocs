<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Im\ServiceBlockAvailability;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\Helper\ThinkingDurationFormatter;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockItem;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\BlockService;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Entity\Color;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\Fold;
use Bitrix\Im\V2\Public\Message\BlocksBuilder\Field\List\UnorderedListElements;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class StopPresentationService
{
	public const STATE_PARAM = 'stopPresentationState';
	public const STATE_STOPPING = 'stopping';
	public const STATE_STOPPED = 'stopped';
	public const STOP_WARNING_BLOCK_ID = 'aiassistant-stop-warning';

	public function renderStopping(int $chatId, int $agentMessageId): bool
	{
		return $this->render($chatId, $agentMessageId, self::STATE_STOPPING);
	}

	public function renderStopped(int $chatId, int $agentMessageId): bool
	{
		return $this->render($chatId, $agentMessageId, self::STATE_STOPPED);
	}

	public static function getExternalOperationWarning(): string
	{
		return (string)Loc::getMessage('AIASSISTANT_STOP_PRESENTATION_WARNING');
	}

	private function render(int $chatId, int $agentMessageId, string $state): bool
	{
		try
		{
			return $this->doRender($chatId, $agentMessageId, $state);
		}
		catch (\Throwable)
		{
			$this->logFailure('exception', $chatId, $agentMessageId);

			return false;
		}
	}

	private function doRender(int $chatId, int $agentMessageId, string $state): bool
	{
		if ($chatId <= 0 || $agentMessageId <= 0)
		{
			return false;
		}

		$message = $this->resolveMessage($chatId, $agentMessageId);
		if (
			$message === null
			|| $message->getBlocksBuilder() === null
			|| $message->getBlocksBuilder()->getBlockById(SendContextualStatus::THINKING_SEARCH_BLOCK_ID) === null
		)
		{
			return false;
		}

		$paramsRepository = $this->getMessageParamsRepository();
		$params = $paramsRepository->getMessageParams($agentMessageId);
		$currentState = $params[self::STATE_PARAM] ?? null;
		if ($currentState === self::STATE_STOPPED)
		{
			$state = self::STATE_STOPPED;
		}

		$externalOperationMayContinue = ($params[StopEvidenceService::PARAM_NAME] ?? false) === true;
		if (!$this->syncWarningBlock($message, $externalOperationMayContinue))
		{
			$this->logFailure('warning', $chatId, $agentMessageId);

			return false;
		}

		$block = $state === self::STATE_STOPPED
			? $this->buildStoppedFoldBlock($params)
			: BlockItem::createAiAssistantSearchBlock(
				SendContextualStatus::getThinkingTitle(),
				$this->getStateText($state),
				SendContextualStatus::THINKING_SEARCH_BLOCK_ID,
			)
		;
		if (ServiceBlockAvailability::isAvailable())
		{
			$block = $block->asService();
		}

		if (!$this->updateBlock($message, $block))
		{
			$this->logFailure('block', $chatId, $agentMessageId);

			return false;
		}
		if ($state === self::STATE_STOPPED)
		{
			$componentParams = $message->getParams()->get(Params::COMPONENT_PARAMS)->getValue();
			$componentParams['COPILOT_STOPPED'] = true;
			$message->addParam(Params::COMPONENT_PARAMS, $componentParams);
			if (!$message->save()->isSuccess())
			{
				$this->logFailure('message', $chatId, $agentMessageId);

				return false;
			}

			$this->getMessageParamsPushService()->sendPull($message);
		}

		$params[self::STATE_PARAM] = $state;
		if (!$paramsRepository->setMessageParams($agentMessageId, $chatId, $params))
		{
			$this->logFailure('params', $chatId, $agentMessageId);

			return false;
		}

		return true;
	}

	private function buildStoppedFoldBlock(array $params): BlockItem
	{
		$history = is_array($params[SendContextualStatus::THINKING_HISTORY_KEY] ?? null)
			? array_values(array_filter(
				$params[SendContextualStatus::THINKING_HISTORY_KEY],
				static fn(mixed $item): bool => is_string($item) && $item !== '',
			))
			: [];
		$startedAt = (int)($params[SendContextualStatus::THINKING_STARTED_AT_KEY] ?? 0);
		if ($history === [] && $startedAt > 0)
		{
			$genericStep = SendContextualStatus::getGenericThinkingStep();
			if ($genericStep !== '')
			{
				$history[] = $genericStep;
			}
		}

		$stoppedText = $this->getStateText(self::STATE_STOPPED);
		if ($stoppedText !== '')
		{
			$history[] = $stoppedText;
		}
		$elements = UnorderedListElements::create();
		foreach ($history as $item)
		{
			$elements->addElement($item);
		}

		$elapsedSeconds = $startedAt > 0 ? max(1, time() - $startedAt) : 1;

		return BlockItem::createUnorderedListBlock(
			$elements,
			Color::Tertiary,
			null,
			Fold::create(ThinkingDurationFormatter::format($elapsedSeconds)),
			null,
			SendContextualStatus::THINKING_SEARCH_BLOCK_ID,
		);
	}

	protected function resolveMessage(int $chatId, int $agentMessageId): ?Message
	{
		return Chat::getInstance($chatId)->getMessage($agentMessageId);
	}

	protected function updateBlock(Message $message, BlockItem $blockItem): bool
	{
		return (new BlockService())->updateBlock(
			$message,
			SendContextualStatus::THINKING_SEARCH_BLOCK_ID,
			$blockItem,
		)->isSuccess();
	}

	protected function appendBlock(Message $message, BlockItem $blockItem): bool
	{
		return (new BlockService())->appendBlock($message, $blockItem)->isSuccess();
	}

	protected function updateWarningBlock(Message $message, BlockItem $blockItem): bool
	{
		return (new BlockService())->updateBlock(
			$message,
			self::STOP_WARNING_BLOCK_ID,
			$blockItem,
		)->isSuccess();
	}

	protected function deleteWarningBlock(Message $message): bool
	{
		return (new BlockService())->deleteBlock($message, self::STOP_WARNING_BLOCK_ID)->isSuccess();
	}

	protected function hasBlock(Message $message, string $blockId): bool
	{
		return $message->getBlocksBuilder()?->getBlockById($blockId) !== null;
	}

	private function getStateText(string $state): string
	{
		return (string)Loc::getMessage(
			$state === self::STATE_STOPPED
				? 'AIASSISTANT_STOP_PRESENTATION_STOPPED'
				: 'AIASSISTANT_STOP_PRESENTATION_STOPPING',
		);
	}

	private function syncWarningBlock(Message $message, bool $externalOperationMayContinue): bool
	{
		$warningExists = $this->hasBlock($message, self::STOP_WARNING_BLOCK_ID);
		$warning = $externalOperationMayContinue ? self::getExternalOperationWarning() : '';
		if ($warning === '')
		{
			return !$warningExists || $this->deleteWarningBlock($message);
		}

		$block = BlockItem::createTextBlock($warning, null, self::STOP_WARNING_BLOCK_ID);

		return $warningExists
			? $this->updateWarningBlock($message, $block)
			: $this->appendBlock($message, $block)
		;
	}

	private function logFailure(string $reason, int $chatId, int $agentMessageId): void
	{
		$this->getTracedLogger()->warning(
			'Stop presentation update failed: {reason}; chat {chatId}; message {agentMessageId}',
			[
				'reason' => $reason,
				'chatId' => $chatId,
				'agentMessageId' => $agentMessageId,
			],
		);
	}

	protected function getMessageParamsPushService(): Message\Param\PushService
	{
		return new Message\Param\PushService();
	}

	protected function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
