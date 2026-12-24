<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Dto\AiRequestSubmissionResult;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Bitrix\AiAssistant\Core\Dto\SessionOriginDto;
use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Limiter\QueryLimiter;
use Bitrix\AiAssistant\Core\Service\AiClient;
use Bitrix\AiAssistant\Core\Service\Bot\MessageSender;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\ScheduledTask\Exception\PermanentExecutionException;
use Bitrix\AiAssistant\ScheduledTask\Exception\RecoverableExecutionException;
use Bitrix\AiAssistant\ScheduledTask\Repository\ScheduledTaskRepository;
use Bitrix\AiAssistant\Service\GuardService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;

final class ScheduledTaskExecutionService
{
	private const ERROR_FEATURE_DISABLED = 'FEATURE_DISABLED';
	private const ERROR_INVALID_USER = 'INVALID_USER';
	private const ERROR_USER_LOOKUP_UNAVAILABLE = 'USER_LOOKUP_UNAVAILABLE';
	private const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';
	private const ERROR_SUBSCRIPTION_INACTIVE = 'SUBSCRIPTION_INACTIVE';
	private const ERROR_QUERY_LIMIT = 'QUERY_LIMIT';
	private const ERROR_QUERY_LIMIT_UNAVAILABLE = 'QUERY_LIMIT_UNAVAILABLE';
	private const ERROR_REQUEST_MESSAGE_UNAVAILABLE = 'REQUEST_MESSAGE_UNAVAILABLE';
	private const ERROR_REQUEST_PREPARATION_FAILED = 'REQUEST_PREPARATION_FAILED';

	/**
	 * _MAX_TRIGGER_INFO_BYTES of the AI service, measured as JSON with escaped unicode.
	 */
	private const TRIGGER_INFO_MAX_BYTES = 100000;

	private readonly MarketplaceSubscriptionGuard $subscriptionGuard;
	private readonly DeliveryTargetResolver $deliveryTargetResolver;
	private readonly ScheduledTaskOwnerProvider $ownerProvider;
	private readonly ScheduledTaskRepository $taskRepository;
	private ?TracedLogger $logger;

	public function __construct(
		private readonly GuardService $guardService,
		private readonly Feature $feature,
		private readonly QueryLimiter $queryLimiter,
		private readonly MessageSender $messageSender,
		private readonly AiClient $aiClient,
		?MarketplaceSubscriptionGuard $subscriptionGuard = null,
		?DeliveryTargetResolver $deliveryTargetResolver = null,
		?ScheduledTaskOwnerProvider $ownerProvider = null,
		private readonly ScheduledTaskRequestMention $requestMention = new ScheduledTaskRequestMention(),
		?ScheduledTaskRepository $taskRepository = null,
		?TracedLogger $logger = null,
	)
	{
		$this->subscriptionGuard = $subscriptionGuard ?? new MarketplaceSubscriptionGuard();
		$this->deliveryTargetResolver = $deliveryTargetResolver
			?? new DeliveryTargetResolver();
		$this->ownerProvider = $ownerProvider ?? new ScheduledTaskOwnerProvider();
		$this->taskRepository = $taskRepository ?? new ScheduledTaskRepository();
		$this->logger = $logger;
	}

	public function execute(array $task, array $run): AiRequestSubmissionResult
	{
		if (!$this->feature->isScheduledTasksEnabled())
		{
			throw new PermanentExecutionException(self::ERROR_FEATURE_DISABLED);
		}

		$userId = (int)($task['USER_ID'] ?? 0);
		if ($userId <= 0)
		{
			throw new PermanentExecutionException(self::ERROR_INVALID_USER, true);
		}

		try
		{
			$owner = $this->ownerProvider->findById($userId);
		}
		catch (\Throwable $exception)
		{
			throw new RecoverableExecutionException(
				self::ERROR_USER_LOOKUP_UNAVAILABLE,
				0,
				$exception,
			);
		}

		if ($owner === null || ($owner['ACTIVE'] ?? null) !== 'Y')
		{
			throw new PermanentExecutionException(self::ERROR_INVALID_USER, true);
		}

		if (!$this->guardService->canUseMarta($userId))
		{
			throw new PermanentExecutionException(self::ERROR_ACCESS_DENIED, true);
		}

		// An expired Marketplace subscription silently deactivates the task: no IM side
		// effects have happened yet, and stopTask ends all future runs.
		if (!$this->subscriptionGuard->isSubscriptionActive())
		{
			throw new PermanentExecutionException(self::ERROR_SUBSCRIPTION_INACTIVE, true);
		}

		try
		{
			$canMakeQuery = $this->queryLimiter->canMakeQuery($userId);
		}
		catch (\Throwable $exception)
		{
			throw new RecoverableExecutionException(
				self::ERROR_QUERY_LIMIT_UNAVAILABLE,
				0,
				$exception,
			);
		}

		if (!$canMakeQuery)
		{
			throw new PermanentExecutionException(self::ERROR_QUERY_LIMIT);
		}

		$target = $this->deliveryTargetResolver->resolve($task);
		$chatId = $target->chatId;

		$requestMessageId = $this->publishRequest($task, $run, $chatId, $userId);

		try
		{
			return $this->aiClient->sendScheduledRequest(
				new MessageDto(
					id: $requestMessageId,
					chatId: $chatId,
					authorId: $userId,
					type: MessageType::Default,
					content: (string)($task['PROMPT'] ?? ''),
					params: $this->buildRequestParams($task, $run, $target->botId, $chatId, $requestMessageId),
					dateCreate: date('Y-m-d H:i:s'),
				),
				SessionOriginDto::scheduledTask((int)($run['ID'] ?? 0)),
			);
		}
		catch (\Throwable $exception)
		{
			try
			{
				$this->messageSender->deleteMessage($requestMessageId);
			}
			catch (\Throwable)
			{
			}

			throw new RecoverableExecutionException(
				self::ERROR_REQUEST_PREPARATION_FAILED,
				0,
				$exception,
			);
		}
	}

	/**
	 * The bot travels with the request so the session stores it: the callback and the timeout
	 * branches publish as the same author the waiting message was sent from.
	 */
	private function buildRequestParams(array $task, array $run, ?int $botId, int $chatId, int $requestMessageId): array
	{
		$params = [
			'agentMode' => true,
			'triggerInfo' => $this->buildTriggerInfo((int)($task['ID'] ?? 0), (int)($run['ID'] ?? 0)),
		];

		if ($botId !== null)
		{
			$params['senderBotId'] = $botId;
		}

		if ($this->requestMention->isInline($chatId))
		{
			$params['chatMode'] = 'inline';
			$params['beforeMessageId'] = $requestMessageId;
		}

		return $params;
	}

	/**
	 * The task row of execute() comes from a selection without STATE, so the state is read here.
	 */
	private function buildTriggerInfo(int $taskId, int $runId): array
	{
		$stateRow = $this->taskRepository->findStateById($taskId);
		$triggerInfo = [
			'type' => SessionOriginDto::TYPE_SCHEDULED_TASK,
			'taskId' => $taskId,
			'runId' => $runId,
			'state' => ScheduledTaskOutputFormatter::decodeState($stateRow['STATE'] ?? null),
			'lastSuccessAt' => ScheduledTaskOutputFormatter::formatUtc($stateRow['LAST_SUCCESS_AT'] ?? null),
		];

		if ($triggerInfo['state'] === null)
		{
			return $triggerInfo;
		}

		$triggerInfoBytes = $this->measure($triggerInfo);
		if ($triggerInfoBytes === null || $triggerInfoBytes > self::TRIGGER_INFO_MAX_BYTES)
		{
			// The run must not be lost because of its state: without one the AI service may send a new state.
			$triggerInfo['state'] = null;
			$this->getTracedLogger()->error('Scheduled task state dropped from triggerInfo', [
				'taskId' => $taskId,
				'runId' => $runId,
				'triggerInfoBytes' => $triggerInfoBytes,
			]);
		}

		return $triggerInfo;
	}

	private function measure(array $triggerInfo): ?int
	{
		try
		{
			return strlen(json_encode($triggerInfo, JSON_THROW_ON_ERROR));
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function getTracedLogger(): TracedLogger
	{
		return $this->logger ??= ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	/**
	 * Without a request message a delivered answer reads as if the bot spoke on its own: the chat
	 * shows neither which task ran nor what it asked, and the history sent on later turns carries no
	 * user intent at all. It is also the trigger message of the turn - no waiting bubble is sent, so
	 * the placeholder the statuses update is the one the standard status path creates.
	 */
	private function publishRequest(array $task, array $run, int $chatId, int $userId): int
	{
		$text = $this->buildRequestMessage(
			trim((string)($task['TITLE'] ?? '')),
			trim((string)($task['PROMPT'] ?? '')),
		);

		try
		{
			$text = $this->requestMention->getPrefix($chatId) . $text;

			$messageId = $this->messageSender->sendUserMessage(
				$chatId,
				$userId,
				$text,
				[ImBot::PARAM_SCHEDULED_TASK_RUN_ID => (int)($run['ID'] ?? 0)],
			);
		}
		catch (\Throwable $exception)
		{
			throw new RecoverableExecutionException(
				self::ERROR_REQUEST_MESSAGE_UNAVAILABLE,
				0,
				$exception,
			);
		}

		if ($messageId <= 0)
		{
			throw new RecoverableExecutionException(self::ERROR_REQUEST_MESSAGE_UNAVAILABLE);
		}

		return $messageId;
	}

	private function buildRequestMessage(string $title, string $prompt): string
	{
		if ($title === '')
		{
			$title = $prompt;
			$prompt = '';
		}

		if ($prompt === '' || $prompt === $title)
		{
			$message = Loc::getMessage(
				'AIASSISTANT_SCHEDULED_TASK_REQUEST_SHORT',
				['#TITLE#' => $title],
			);

			return is_string($message) && $message !== '' ? $message : $title;
		}

		$message = Loc::getMessage('AIASSISTANT_SCHEDULED_TASK_REQUEST', [
			'#TITLE#' => $title,
			'#PROMPT#' => $prompt,
		]);

		return is_string($message) && $message !== '' ? $message : $title . "\n\n" . $prompt;
	}
}
