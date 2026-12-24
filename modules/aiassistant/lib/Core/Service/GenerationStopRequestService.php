<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Helper\ChatScenarioHelper;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\SimpleReasoning\ReasoningPlanLifecycle;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

class GenerationStopRequestService
{
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';
	public const ERROR_TEMPORARY_UNAVAILABLE = 'TEMPORARY_UNAVAILABLE';

	public function stop(int $userId, int $agentMessageId): Result
	{
		$messageContext = $this->resolveMessageContext($agentMessageId, $userId);
		if ($messageContext === null)
		{
			return $this->accepted();
		}

		$chatId = $messageContext['chatId'];
		$session = $this->getSessionManager()->findActiveByChatAndAgentMessageId($chatId, $agentMessageId);
		if ($session === null)
		{
			return $this->accepted();
		}

		if (!$this->canStopSession($session, $messageContext, $userId, $agentMessageId))
		{
			return $this->error('Generation is not accessible.', self::ERROR_ACCESS_DENIED);
		}

		$lockKey = SendContextualStatus::buildPendingLockKey(
			(int)$session['chatId'],
			(string)$session['contextId'],
		);
		if ($lockKey === null)
		{
			return $this->error('Generation is temporarily unavailable.', self::ERROR_TEMPORARY_UNAVAILABLE);
		}

		$accessDenied = false;
		$processed = $this->withPendingLock(
			$lockKey,
			function () use ($chatId, $userId, $agentMessageId, &$accessDenied): bool {
				$freshMessageContext = $this->resolveMessageContext($agentMessageId, $userId);
				if ($freshMessageContext === null)
				{
					return true;
				}
				if ($freshMessageContext['chatId'] !== $chatId)
				{
					$accessDenied = true;

					return false;
				}

				$freshSession = $this->getSessionManager()->findActiveByChatAndAgentMessageId(
					$chatId,
					$agentMessageId,
				);
				if ($freshSession === null)
				{
					return true;
				}

				if (!$this->canStopSession($freshSession, $freshMessageContext, $userId, $agentMessageId))
				{
					$accessDenied = true;

					return false;
				}

				$contextId = (string)$freshSession['contextId'];
				if (!$this->getStopIntentService()->request($contextId))
				{
					return false;
				}

				$this->getReasoningPlanLifecycle()->dropPlanOfSurvivingPlaceholder(
					(int)$freshSession['chatId'],
					$agentMessageId,
					$contextId,
					ReasoningPlanLifecycle::TERMINAL_PATH_STOP_REQUEST,
				);
				$this->getStopPresentationService()->renderStopping(
					(int)$freshSession['chatId'],
					$agentMessageId,
				);

				return true;
			},
		);
		if (!$processed)
		{
			if ($accessDenied)
			{
				return $this->error('Generation is not accessible.', self::ERROR_ACCESS_DENIED);
			}

			return $this->error('Generation is temporarily unavailable.', self::ERROR_TEMPORARY_UNAVAILABLE);
		}

		return $this->accepted();
	}

	/**
	 * @param array{contextId: string, chatId: int, userId: int, agentMessageId: ?int} $session
	 * @param array{chatId: int, accessible: bool} $messageContext
	 */
	private function canStopSession(
		array $session,
		array $messageContext,
		int $userId,
		int $agentMessageId,
	): bool
	{
		$chatId = (int)$session['chatId'];

		if (!$messageContext['accessible'] || $messageContext['chatId'] !== $chatId)
		{
			return false;
		}

		if ((int)$session['userId'] !== $userId)
		{
			return false;
		}

		if ((int)($session['agentMessageId'] ?? 0) !== $agentMessageId)
		{
			return false;
		}

		return $this->isGroupChat($chatId);
	}

	/** @return array{chatId: int, accessible: bool}|null */
	protected function resolveMessageContext(int $messageId, int $userId): ?array
	{
		if (!Loader::includeModule('im'))
		{
			return null;
		}

		$message = new Message($messageId);
		$chatId = (int)$message->getChatId();
		if ((int)$message->getId() <= 0 || $chatId <= 0)
		{
			return null;
		}

		return [
			'chatId' => $chatId,
			'accessible' => $message->checkAccess($userId)->isSuccess(),
		];
	}

	protected function isGroupChat(int $chatId): bool
	{
		return Loader::includeModule('im')
			&& ChatScenarioHelper::isRealGroupChat(Chat::getInstance($chatId));
	}

	protected function withPendingLock(string $lockKey, callable $callback): bool
	{
		$connection = Application::getConnection();
		if (!$connection->lock($lockKey, SendContextualStatus::PENDING_LOCK_TIMEOUT))
		{
			return false;
		}

		try
		{
			return (bool)$callback();
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	private function accepted(): Result
	{
		$result = new Result();
		$result->setData(['accepted' => true]);

		return $result;
	}

	private function error(string $message, string $code): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}

	protected function getSessionManager(): SessionManager
	{
		return ServiceLocator::getInstance()->get(SessionManager::class);
	}

	protected function getStopIntentService(): GenerationStopIntentService
	{
		return ServiceLocator::getInstance()->get(GenerationStopIntentService::class);
	}

	protected function getStopPresentationService(): StopPresentationService
	{
		return ServiceLocator::getInstance()->get(StopPresentationService::class);
	}

	protected function getReasoningPlanLifecycle(): ReasoningPlanLifecycle
	{
		return ServiceLocator::getInstance()->get(ReasoningPlanLifecycle::class);
	}
}
