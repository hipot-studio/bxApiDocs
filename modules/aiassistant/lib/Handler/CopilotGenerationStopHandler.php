<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Handler;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\GenerationStopIntentService;
use Bitrix\AiAssistant\Core\Service\SessionManager;
use Bitrix\AiAssistant\Core\Service\StoppedTurnFinalizer;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;

/**
 * Handles the user's wish to stop a BitrixGPT turn, reacting to the im `OnCopilotGenerationStop`
 * event. A voice turn that is still being transcribed is finalized locally because Marta has not
 * been called yet. Once dispatch has started, Marta learns about the wish from the generationControl
 * endpoint, stops on its own terms and confirms with `outcome="stopped"`.
 *
 * The Marta path deliberately does not delete the session or render a terminal result from the click:
 * callbacks may overtake each other, so the confirmed terminal path must win that race.
 */
class CopilotGenerationStopHandler
{
	public static function onCopilotGenerationStop(Event $event): void
	{
		$parameters = $event->getParameters();

		self::getInstance()->handle(
			(string)($parameters['contextId'] ?? ''),
			(int)($parameters['chatId'] ?? 0),
			(int)($parameters['userId'] ?? 0),
			isset($parameters['messageId']) ? (int)$parameters['messageId'] : null,
		);
	}

	private static function getInstance(): self
	{
		return ServiceLocator::getInstance()->get(self::class);
	}

	public function handle(string $contextId, int $chatId, int $userId, ?int $messageId = null): void
	{
		if ($contextId === '' || $chatId <= 0 || $userId <= 0 || ($messageId !== null && $messageId <= 0))
		{
			return;
		}

		if (!$this->isStopAvailable())
		{
			return;
		}

		$transcriptionStop = $this->getStoppedTurnFinalizer()->finalizeTranscribing(
			$contextId,
			$chatId,
			$userId,
			$messageId,
		);
		if ($transcriptionStop !== false)
		{
			return;
		}

		$lockKey = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
		if ($lockKey === null)
		{
			return;
		}

		$this->withPendingLock($lockKey, function () use ($contextId, $chatId, $userId, $messageId): bool {
			// Re-read under lock: a terminal callback or the expiry cleanup may have taken the turn
			// since im looked it up. A stop intent left after them is an orphan nobody polls for.
			$session = $this->getSessionManager()->getSessionData($contextId);
			if (
				$session === null
				|| (int)$session['chatId'] !== $chatId
				|| (int)$session['userId'] !== $userId
				|| ($messageId !== null && (int)$session['messageId'] !== $messageId)
			)
			{
				return false;
			}

			if (!$this->getStopIntentService()->request($contextId))
			{
				return false;
			}

			return true;
		});
	}

	protected function isStopAvailable(): bool
	{
		return Feature::getInstance()->isBitrixGptStopGenerationAvailable() && Loader::includeModule('im');
	}

	/**
	 * Runs the critical section under the pending lock shared with the substep and callback paths, so
	 * the intent cannot be written next to a terminal path that is already finishing the same turn.
	 *
	 * @return bool result of the callback, or false when the lock could not be acquired.
	 */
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

	protected function getStopIntentService(): GenerationStopIntentService
	{
		return ServiceLocator::getInstance()->get(GenerationStopIntentService::class);
	}

	protected function getStoppedTurnFinalizer(): StoppedTurnFinalizer
	{
		return ServiceLocator::getInstance()->get(StoppedTurnFinalizer::class);
	}
}
