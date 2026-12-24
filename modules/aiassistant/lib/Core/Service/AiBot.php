<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Dto\CommandMessageDto;
use Bitrix\AiAssistant\Core\Dto\ReactionDto;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Regeneration\Service\GroupAiTurnMarker;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Message\ErrorMessage;
use Bitrix\AiAssistant\Core\Service\Bot\BotManager;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Core\Dto\ChatContextDto;
use Bitrix\AiAssistant\Core\Dto\HintDto;
use Bitrix\AiAssistant\Core\Dto\HintHandlerDto;
use Bitrix\AiAssistant\Core\Dto\GenerationStartOutcome;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Enum\ChatMode;
use Bitrix\AiAssistant\Core\Enum\NegativeReactionCode;
use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\AiAssistant\Core\Message\Message;
use Bitrix\AiAssistant\Core\Service\Bot\ChatManager;
use Bitrix\AiAssistant\Core\Service\Command\CommandProcessor;
use Bitrix\AiAssistant\Core\Service\Hint\HintEventHandler;
use Bitrix\AiAssistant\Core\Service\Hint\HintMessageFactory;
use Bitrix\AiAssistant\Core\Service\Voice\VoiceMessageDetector;
use Bitrix\AiAssistant\Core\Service\Voice\VoiceMessageTurnCoordinator;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Integrations\Timeman\Notify;
use Bitrix\AiAssistant\RemoteMcp\Service\ChatMcpSelectionState;
use Bitrix\AiAssistant\Service\GuardService;
use Bitrix\AiAssistant\Widget\Hint\HintSender;
use Bitrix\Im\V2;
use Bitrix\Im\V2\Message\Reaction\ReactionEvent;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\AiAssistant\Core\Service\Hint\HintTriggerHandler;
use Bitrix\Main\Localization\Loc;
use Throwable;

class AiBot
{
	protected const MODULE_ID = 'aiassistant';
	private readonly MessageRequestPreparer $messageRequestPreparer;

	public function __construct(
		private readonly BotManager $botManager,
		private readonly ChatManager $chatManager,
		private readonly MessageSender $messageSender,
		private readonly CommandProcessor $commandProcessor,
		MessageParser $messageParser,
		private readonly MessageParamsRepository $messageParamsRepository,
		?MessageRequestPreparer $messageRequestPreparer = null,
	)
	{
		$this->messageRequestPreparer = $messageRequestPreparer
			?? new MessageRequestPreparer($messageParser)
		;
	}

	public function isAvailable(): bool
	{
		return $this->botManager->isAvailable();
	}

	/**
	 * @throws LoaderException
	 */
	public function register(array $params = []): ?int
	{
		return $this->botManager->register($params);
	}

	public function unregister(): bool
	{
		return $this->botManager->unRegister();
	}

	public function getBotId(): int
	{
		return $this->botManager->getMartaBotId();
	}

	public function getValidatedBotId(): int
	{
		return $this->botManager->getValidatedBotId();
	}

	public function isRegistered(): bool
	{
		return $this->botManager->isRegistered();
	}

	public function getBotAvatar(): string
	{
		return $this->botManager->getBotAvatar();
	}

	public function handleIncomingMessage(MessageDto $messageDto): void
	{
		$this->handleMessage($messageDto);
	}

	/** @internal Called by the im integration before the request is submitted. */
	public function saveExternalMentionAnalyticsContext(int $messageId, int $chatId, array $context): bool
	{
		return (new ExternalMentionAnalyticsContextService(
			$this->messageParamsRepository,
			$this->getTracedLogger(),
		))->save($messageId, $chatId, $context);
	}

	/** @internal Called by the im integration before the request is submitted. */
	public function saveIncomingMessageParams(
		int $messageId,
		int $chatId,
		array $params,
		bool $preserveExternalMentionContext = false,
	): bool
	{
		if ($preserveExternalMentionContext && is_callable([$this->messageParamsRepository, 'saveExternalMentionEnvelope']))
		{
			$saved = $this->messageParamsRepository->saveExternalMentionEnvelope($messageId, $chatId, $params);
		}
		else
		{
			$saved = $this->messageParamsRepository->setMessageParams($messageId, $chatId, $params);
		}

		if (!$saved)
		{
			$this->warnExternalMentionAnalytics($messageId, $chatId, 'repository_save_failed');
		}

		return $saved;
	}

	/** @internal Called when an external-mention analytics side effect cannot be completed. */
	public function warnExternalMentionAnalytics(int $messageId, int $chatId, string $reason): void
	{
		try
		{
			$this->getTracedLogger()->warning(
				in_array($reason, ['repository_exception', 'repository_save_failed'], true)
					? 'copilot_message_params_save_failed'
					: 'copilot_external_mention_analytics_context_save_failed',
				[
					'messageId' => $messageId,
					'chatId' => $chatId,
					'reason' => $reason,
				],
			);
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * Unlike the incoming path, the repeat needs to know what the user was already told, so it
	 * answers with the outcome of the attempt instead of a bare success flag. The guard below never
	 * reaches the queue client, so its refusal is answered here; the rest comes from the client.
	 */
	public function handleRegeneration(MessageDto $messageDto): GenerationStartOutcome
	{
		$this->logIncomingMessage($messageDto);

		$refusal = $this->refuseWhenAssistantUnavailable($messageDto);
		if ($refusal !== null)
		{
			return $refusal;
		}

		try
		{
			$started = $this->startTurn($messageDto);
		}
		catch (\Throwable $exception)
		{
			// The outcome is recorded the moment the queue takes the turn, before the bookkeeping
			// that can fail after it. A turn the queue already holds will be answered, so telling
			// the user it failed would leave an error notice above a new answer arriving a minute
			// later. What broke is worth a log, not a refusal.
			$outcome = $this->getAiClientService()->takeStartOutcome();
			if ($outcome === null || ($outcome->status !== GenerationStartOutcome::STATUS_ACCEPTED
				&& $outcome->status !== GenerationStartOutcome::STATUS_UNKNOWN))
			{
				throw $exception;
			}

			$this->getTracedLogger()->error('Bookkeeping of a submitted repeat failed', [
				'messageId' => $messageDto->id,
				'userId' => $messageDto->authorId,
				'exception' => $exception->getMessage(),
			]);

			return $outcome;
		}

		$outcome = $this->getAiClientService()->takeStartOutcome();
		if ($outcome !== null)
		{
			return $outcome;
		}

		// A voice turn can be accepted by the local transcription preflight before AiClient is called.
		return $started
			? GenerationStartOutcome::accepted()
			: GenerationStartOutcome::refused(false)
		;
	}

	private function handleMessage(MessageDto $messageDto): bool
	{
		$this->logIncomingMessage($messageDto);

		if ($this->refuseWhenAssistantUnavailable($messageDto) !== null)
		{
			return false;
		}

		$groupTurnMarker = null;
		if ($this->isMultiMemberCopilot($messageDto->chatId))
		{
			$groupTurnMarker = $this->getGroupAiTurnMarker();
			if (!$groupTurnMarker->markPending($messageDto->chatId, $messageDto->id, $messageDto->authorId))
			{
				$this->getTracedLogger()->error('Unable to mark a group AI turn before dispatch', [
					'messageId' => $messageDto->id,
					'chatId' => $messageDto->chatId,
				]);
				$this->messageSender->sendError(
					$messageDto->chatId,
					new ErrorMessage(
						Loc::getMessage(\Bitrix\AiAssistant\Core\Enum\ErrorMessage::RequestError->value),
						\Bitrix\AiAssistant\Core\Enum\ErrorMessage::RequestError->name,
						$messageDto->id,
					),
					isset($messageDto->params['senderBotId']) ? (int)$messageDto->params['senderBotId'] : null,
				);

				return false;
			}

			// Preparation may fail before AiClient resets its outcome for the next request.
			$this->getAiClientService()->takeStartOutcome();
		}

		try
		{
			$this->getAiClientService()->prepareAnswerVersionContinuation($messageDto);
			$started = $this->startTurn($messageDto);
		}
		catch (Throwable $exception)
		{
			if ($groupTurnMarker !== null)
			{
				$this->finishGroupTurnMarker($groupTurnMarker, $messageDto);
			}

			throw $exception;
		}
		finally
		{
			$this->getAiClientService()->releaseUnsubmittedAnswerVersionContinuation($messageDto);
		}

		if ($groupTurnMarker !== null)
		{
			$this->finishGroupTurnMarker($groupTurnMarker, $messageDto);
		}

		return $started;
	}

	private function finishGroupTurnMarker(GroupAiTurnMarker $marker, MessageDto $messageDto): void
	{
		$outcome = $this->getAiClientService()->takeStartOutcome();
		if ($outcome === null || $outcome->status === GenerationStartOutcome::STATUS_UNKNOWN)
		{
			// An absent or explicitly unknown outcome may still have reached the queue. Keep the
			// pending marker until a callback proves acceptance or a confirmed refusal clears it.
			return;
		}

		$saved = $outcome->accepted
			? $marker->markAccepted($messageDto->id, $messageDto->authorId)
			: $marker->markRefused($messageDto->id, $messageDto->authorId)
		;
		if (!$saved)
		{
			$this->getTracedLogger()->error('Unable to finalize a group AI turn marker', [
				'messageId' => $messageDto->id,
				'chatId' => $messageDto->chatId,
			]);
		}
	}

	private function logIncomingMessage(MessageDto $messageDto): void
	{
		$this->getTracedLogger()->debug(
			'New message {messageId} in module {moduleId} from user {userId}',
			[
				'userId' => $messageDto->authorId,
				'moduleId' => self::MODULE_ID,
				'messageId' => $messageDto->id,
			],
		);
	}

	/**
	 * Refuses the turn when the assistant is unavailable for this portal or user, telling the user
	 * about it. Returns null when nothing stands in the way of the turn.
	 */
	private function refuseWhenAssistantUnavailable(MessageDto $messageDto): ?GenerationStartOutcome
	{
		if (ServiceLocator::getInstance()->get(GuardService::class)->canUseMarta())
		{
			return null;
		}

		$senderBotId = isset($messageDto->params['senderBotId']) ? (int)$messageDto->params['senderBotId'] : null;
		$errorMessage = new ErrorMessage(
			Loc::getMessage('AI_ASSISTANT_BOT_MESSAGE_NOT_WORK'),
			'AI_ASSISTANT_BOT_MESSAGE_NOT_WORK',
			$messageDto->id,
		);

		if (ChatMode::fromParams($messageDto->params) === ChatMode::Inline)
		{
			$errorMessage->setReplyId($messageDto->id);
		}

		$messageId = $this->messageSender->sendError($messageDto->chatId, $errorMessage, $senderBotId);

		return GenerationStartOutcome::refused($messageId > 0);
	}

	private function startTurn(MessageDto $messageDto): bool
	{
		$this->syncMcpSelectionState($messageDto);

		[$parsedMessageDto, $directAttachments] =
			$this->prepareMessageForRequestWithDirectAttachments($messageDto)
		;
		$pendingVoiceAttachments = $this->getVoiceMessageDetector()->findPendingVoiceAttachments(
			$parsedMessageDto,
			$directAttachments,
		);
		if (
			$pendingVoiceAttachments !== []
			&& $this->isOneToOneCopilot($messageDto->chatId)
		)
		{
			return $this->getVoiceMessageTurnCoordinator()->start(
				$parsedMessageDto,
				$pendingVoiceAttachments,
				$this->getBotId(),
				$directAttachments,
			);
		}

		return $this->getAiClientService()->sendRequest($parsedMessageDto);
	}

	public function prepareMessageForRequest(MessageDto $messageDto): MessageDto
	{
		return $this->prepareMessageForRequestWithDirectAttachments($messageDto)[0];
	}

	/**
	 * @return array{0: MessageDto, 1: array}
	 */
	protected function prepareMessageForRequestWithDirectAttachments(MessageDto $messageDto): array
	{
		return $this->messageRequestPreparer->prepareWithDirectAttachments($messageDto);
	}

	protected function isOneToOneCopilot(int $chatId): bool
	{
		return ChatScenarioHelper::isOneToOneCopilot(V2\Chat::getInstance($chatId));
	}

	protected function isMultiMemberCopilot(int $chatId): bool
	{
		$chat = V2\Chat::getInstance($chatId);

		return $chat->getType() === V2\Chat::IM_TYPE_COPILOT && $chat->getUserCount() > 2;
	}

	protected function getGroupAiTurnMarker(): GroupAiTurnMarker
	{
		return new GroupAiTurnMarker($this->messageParamsRepository);
	}

	private function syncMcpSelectionState(MessageDto $messageDto): void
	{
		if (!$this->carriesClientChatSelection($messageDto))
		{
			return;
		}

		if (($messageDto->params['mcpAuthIdsInvalid'] ?? false) === true)
		{
			return;
		}

		$isPluralSelection =
			array_key_exists('mcpAuthIds', $messageDto->params)
			&& ($messageDto->params['mcpAuthId'] ?? null) === null
		;
		$hasScalarSelection =
			array_key_exists('mcpAuthId', $messageDto->params)
			&& $messageDto->params['mcpAuthId'] !== null
		;
		if (!$isPluralSelection && !$hasScalarSelection)
		{
			return;
		}

		try
		{
			$selectionState = $this->getChatMcpSelectionState();
			if ($isPluralSelection)
			{
				$selectionState->syncAuthIdsFromIncomingMessage(
					$messageDto->authorId,
					$messageDto->chatId,
					$messageDto->params['mcpAuthIds'],
				);

				return;
			}

			$selectionState->syncFromIncomingMessage(
				$messageDto->authorId,
				$messageDto->chatId,
				$messageDto->params['mcpAuthId'],
			);
		}
		catch (Throwable $e)
		{
			$this->getTracedLogger()->warning(
				'Unable to sync MCP selection for message {messageId} in module {moduleId}',
				[
					'userId' => $messageDto->authorId,
					'chatId' => $messageDto->chatId,
					'moduleId' => self::MODULE_ID,
					'messageId' => $messageDto->id,
					'exceptionClass' => $e::class,
					'message' => $e->getMessage(),
				],
			);
		}
	}

	/**
	 * Only the chat selector feeds this state. A message carrying AI_ASSISTANT_MCP_AUTH_ID comes from
	 * another selector and must not overwrite the chat scoped one, and a server created message just
	 * carries back the value already stored here.
	 */
	private function carriesClientChatSelection(MessageDto $messageDto): bool
	{
		if (($messageDto->params['generationSource'] ?? null) !== null)
		{
			return false;
		}

		return ($messageDto->params[ImBot::PARAM_MCP_AUTH_SOURCE] ?? null) === ImBot::MCP_AUTH_SOURCE_COPILOT;
	}

	public function handleCommand(CommandMessageDto $commandMessageDto): void
	{
		$this->getTracedLogger()->debug(
			'Process command {command} in module {moduleId} for user {userId} messageId {messageId}',
			[
				'command' => $commandMessageDto->command,
				'userId' => $commandMessageDto->userId,
				'moduleId' => self::MODULE_ID,
				'messageId' => $commandMessageDto->messageId,
			],
		);

		$this->commandProcessor->process($commandMessageDto);
	}

	public function onTriggerHandler(HintDto $hintDto): void
	{
		$this->getTracedLogger()->debug(
			'Trigger call hint {hintId} in module {moduleId} for user {userId}',
			[
				'userId' => $hintDto->userId,
				'moduleId' => self::MODULE_ID,
				'hintId' => $hintDto->hintId,
			],
		);

		ServiceLocator::getInstance()->get(HintTriggerHandler::class)->handle($hintDto);
	}

	/**
	 * Posts the trigger message straight into the user's Marta chat (legacy InstantMessage behavior).
	 */
	public function onInstantMessageTrigger(HintDto $hintDto): void
	{
		$this->getTracedLogger()->debug(
			'Trigger instant message {hintId} in module {moduleId} for user {userId}',
			[
				'userId' => $hintDto->userId,
				'moduleId' => self::MODULE_ID,
				'hintId' => $hintDto->hintId,
			],
		);

		$message = ServiceLocator::getInstance()->get(HintMessageFactory::class)->createFromHintDto($hintDto);
		$chatId = $this->chatManager->getChatId($hintDto->userId);
		$this->messageSender->sendMessage($chatId, $message);
	}

	public function onHintHandler(HintHandlerDto $hintHandlerDto): ?int
	{
		$this->getTracedLogger()->debug(
			'Hint {hintId} in module {moduleId} for user {userId}',
			[
				'userId' => $hintHandlerDto->userId,
				'moduleId' => self::MODULE_ID,
				'hintId' => $hintHandlerDto->hintId,
			],
		);

		return ServiceLocator::getInstance()->get(HintEventHandler::class)->handle($hintHandlerDto);
	}

	public function onAgentMessage(ChatContextDto $chatContext, Message $message): int
	{
		if ($chatContext->shouldReplyToParent)
		{
			$message->setReplyId($chatContext->lastMessageId);
		}

		$messageId = $this->messageSender->sendMessage($chatContext->chatId, $message, $chatContext->botId ?: null);
		$this->getTracedLogger()->debug(
			'New message {messageId} in module {moduleId} from marta-bot {botId}',
			[
				'userId' => $chatContext->userId,
				'moduleId' => self::MODULE_ID,
				'messageId' => $messageId,
				'botId' => $chatContext->botId,
			],
		);

		return $messageId;
	}

	public function notifyAboutPlans(int $userId): void
	{
		if (!Loader::includeModule('im'))
		{
			return;
		}

		if ($message = ServiceLocator::getInstance()->get(Notify::class)->getPlans($userId))
		{
			$this->messageSender->sendNotifyMessage($message);
		}
	}

	protected function getAiClientService(): AiClient
	{
		return ServiceLocator::getInstance()->get(AiClient::class);
	}

	protected function getVoiceMessageDetector(): VoiceMessageDetector
	{
		return ServiceLocator::getInstance()->get(VoiceMessageDetector::class);
	}

	protected function getVoiceMessageTurnCoordinator(): VoiceMessageTurnCoordinator
	{
		return ServiceLocator::getInstance()->get(VoiceMessageTurnCoordinator::class);
	}

	protected function getChatMcpSelectionState(): ChatMcpSelectionState
	{
		return ServiceLocator::getInstance()->get(ChatMcpSelectionState::class);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	public function onReactionHandle(ReactionDto $reactionDto): void
	{
		$this->getTracedLogger()->debug(
			'Process reaction {reactionType}:{reactionCode} for message {messageId} in module {moduleId} for user {userId}',
			[
				'reactionType' => $reactionDto->reactionType,
				'reactionCode' => $reactionDto->reactionCode,
				'messageId' => $reactionDto->messageId,
				'userId' => $reactionDto->authorId,
				'moduleId' => self::MODULE_ID,
			],
		);

		if ($reactionDto->reactionType !== ReactionEvent::ADD_REACTION)
		{
			return;
		}

		if (!NegativeReactionCode::isNegative($reactionDto->reactionCode))
		{
			return;
		}

		(new HintSender())->showFeedbackForm($reactionDto->authorId, ImBot::getMessageById($reactionDto->messageId));
	}

	public function onChatStartHandle(string $dialogId, array $joinFields, string $messageForLeaveGroupChat): bool
	{
		$chatType = $joinFields['CHAT_TYPE'] ?? null;

		if ($chatType === V2\Chat::IM_TYPE_PRIVATE)
		{
			if ($this->isUserOpened($joinFields))
			{
				$this->chatManager->sendFirstMessageIfEmptyChat($joinFields['USER_ID']);
			}

			return true;
		}

		$this->chatManager->processLeaveFromChat($dialogId);

		return false;
	}

	protected function isUserOpened(array $joinFields): bool
	{
		return !empty($joinFields['USER_ID'])
			&& is_int($joinFields['USER_ID'])
			&& !empty($joinFields['TO_USER_ID'])
			&& $joinFields['TO_USER_ID'] === $joinFields['USER_ID'];
	}
}
