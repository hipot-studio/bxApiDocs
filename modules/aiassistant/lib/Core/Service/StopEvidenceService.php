<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\GenerationStopRepository;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;

class StopEvidenceService
{
	public const PARAM_NAME = 'externalOperationMayContinue';

	public function acceptIntermediate(string $contextId): bool
	{
		if ($contextId === '')
		{
			return false;
		}

		$session = $this->getSessionManager()->getSessionData($contextId);
		$chatId = (int)($session['chatId'] ?? 0);
		$lockKey = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
		if ($lockKey === null)
		{
			return false;
		}

		return $this->withPendingLock($lockKey, function () use ($contextId, $chatId): bool {
			// Completion and stop intent changes use the same lock. The flag alone
			// must never initiate a stop or reopen an already completed turn.
			$session = $this->getSessionManager()->getSessionData($contextId);
			$agentMessageId = (int)($session['agentMessageId'] ?? 0);
			if (
				$session === null
				|| (int)$session['chatId'] !== $chatId
				|| $agentMessageId <= 0
				|| $this->getGenerationStopRepository()->find($contextId) === null
			)
			{
				return false;
			}

			if (!$this->markUnderLock($chatId, $agentMessageId))
			{
				return false;
			}

			return $this->getStopPresentationService()->renderStopping($chatId, $agentMessageId);
		});
	}

	/** Caller must hold the turn's pending lock. */
	public function markUnderLock(int $chatId, int $agentMessageId): bool
	{
		if ($chatId <= 0 || $agentMessageId <= 0)
		{
			return true;
		}

		$repository = $this->getMessageParamsRepository();
		$params = $repository->getMessageParams($agentMessageId);
		if (($params[self::PARAM_NAME] ?? false) === true)
		{
			return true;
		}

		$params[self::PARAM_NAME] = true;
		try
		{
			$saved = $repository->setMessageParams($agentMessageId, $chatId, $params);
			if (!$saved)
			{
				$this->logFailure('params', $chatId, $agentMessageId);
			}

			return $saved;
		}
		catch (\Throwable)
		{
			$this->logFailure('params', $chatId, $agentMessageId);

			return false;
		}
	}

	private function logFailure(string $reason, int $chatId, int $agentMessageId): void
	{
		$this->getTracedLogger()->warning(
			'Stop evidence was not persisted: {reason}; chat {chatId}; message {agentMessageId}',
			[
				'reason' => $reason,
				'chatId' => $chatId,
				'agentMessageId' => $agentMessageId,
			],
		);
	}

	protected function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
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

	protected function getSessionManager(): SessionManager
	{
		return ServiceLocator::getInstance()->get(SessionManager::class);
	}

	protected function getGenerationStopRepository(): GenerationStopRepository
	{
		return ServiceLocator::getInstance()->get(GenerationStopRepository::class);
	}

	protected function getStopPresentationService(): StopPresentationService
	{
		return ServiceLocator::getInstance()->get(StopPresentationService::class);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

}
