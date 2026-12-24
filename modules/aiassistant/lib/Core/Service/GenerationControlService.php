<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Enum\GenerationControlAction;
use Bitrix\AiAssistant\Core\Enum\GenerationStopClaim;
use Bitrix\AiAssistant\Core\Repository\GenerationStopRepository;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Request\Service\Authentication\RequestSignerService;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Security\Sign\BadSignatureException;

/**
 * Answers Marta's control poll: is the user still waiting for this turn, has somebody asked to stop
 * it, or is there nothing to control here any more.
 *
 * Every refusal - an unreadable signature, a finished turn, somebody else's turn - is answered with
 * Terminal rather than an error. The endpoint always returns HTTP 200 with a parsable body: nginx
 * rewrites non-200 bodies on production, and Marta reads an unparsable answer as a transient glitch
 * and keeps polling every three seconds until the turn ends. Terminal is also what "no active
 * session" answers, so a stranger cannot tell a foreign generation from an absent one.
 */
class GenerationControlService
{
	/**
	 * Marta gives the whole poll one second, so the shared pending lock is taken without waiting.
	 * A busy lock means a terminal path is finishing this turn right now, and Continue is already
	 * the right answer for that. Waiting PENDING_LOCK_TIMEOUT instead would pin a worker for five
	 * seconds on a request the client gave up on after one - and every retry would pin another.
	 */
	private const LOCK_WAIT_SECONDS = 0;

	private const LOG_REASON_BAD_CREDENTIALS = 'bad_credentials';
	private const LOG_REASON_NO_SESSION = 'no_session';
	private const LOG_REASON_FOREIGN_USER = 'foreign_user';

	public function decide(?string $signedUserId, ?string $signedContextId): GenerationControlAction
	{
		$userId = $this->resolveUserId($signedUserId);
		$contextId = $this->resolveContextId($signedContextId);
		if ($userId === null || $contextId === null)
		{
			$this->logRefusal(self::LOG_REASON_BAD_CREDENTIALS, 0);

			return GenerationControlAction::Terminal;
		}

		$session = $this->getSessionManager()->getSessionData($contextId);
		if ($session === null)
		{
			// The turn is over and no poll will ever match this context again: an intent left by a
			// click that lost the race to a terminal path would stay here forever.
			$this->getStopIntentService()->drop($contextId);
			$this->logRefusal(self::LOG_REASON_NO_SESSION, 0);

			return GenerationControlAction::Terminal;
		}

		$chatId = (int)$session['chatId'];
		if ((int)$session['userId'] !== $userId)
		{
			$this->logRefusal(self::LOG_REASON_FOREIGN_USER, $chatId);

			return GenerationControlAction::Terminal;
		}

		return $this->resolveStopIntent($chatId, $contextId);
	}

	/**
	 * The common case - an ordinary generation nobody stopped - is answered by a single read on the
	 * primary key, without taking the lock: the whole poll has a one-second budget on Marta's side.
	 */
	private function resolveStopIntent(int $chatId, string $contextId): GenerationControlAction
	{
		if ($this->getStopRepository()->find($contextId) === null)
		{
			return GenerationControlAction::Continue;
		}

		$lockKey = SendContextualStatus::buildPendingLockKey($chatId, $contextId);
		if ($lockKey === null)
		{
			return GenerationControlAction::Continue;
		}

		$connection = Application::getConnection();
		if (!$connection->lock($lockKey, self::LOCK_WAIT_SECONDS))
		{
			// A terminal path is finishing this turn right now. Continue is the safe answer: Marta
			// polls again shortly, and no false stop can come out of a poll that changed nothing.
			return GenerationControlAction::Continue;
		}

		try
		{
			$claim = $this->getStopIntentService()->claim($contextId);
			if ($claim->isRequested())
			{
				// Both claimed cases answer the same - the interrupt is still due - but only the
				// pickup is an event. Marta re-polls every few seconds until the turn ends, so
				// logging the repeats would write the same line hundreds of times per stop.
				if ($claim === GenerationStopClaim::JustClaimed)
				{
					$this->logClaim($claim->name, $chatId);
				}

				return GenerationControlAction::Interrupt;
			}

			return GenerationControlAction::Continue;
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}


	private function resolveUserId(?string $signedUserId): ?int
	{
		if ($signedUserId === null || trim($signedUserId) === '')
		{
			return null;
		}

		try
		{
			return $this->getRequestSigner()->resolveSignedUserId($signedUserId);
		}
		catch (BadSignatureException)
		{
			return null;
		}
	}

	private function resolveContextId(?string $signedContextId): ?string
	{
		if ($signedContextId === null || trim($signedContextId) === '')
		{
			return null;
		}

		try
		{
			$contextId = $this->getRequestSigner()->unsignSessionId($signedContextId);
		}
		catch (BadSignatureException)
		{
			return null;
		}

		return $contextId === '' ? null : $contextId;
	}

	/** Neither the signed values nor the callback address may reach the log. */
	private function logRefusal(string $reason, int $chatId): void
	{
		$this->getTracedLogger()->info('Generation control refused: {reason} for chat {chatId}', [
			'reason' => $reason,
			'chatId' => $chatId,
		]);
	}

	/** @internal protected only as a test seam (the logging test records the lines); not a stable override point. */
	protected function logClaim(string $claim, int $chatId): void
	{
		$this->getTracedLogger()->info('Generation control interrupt: {claim} for chat {chatId}', [
			'claim' => $claim,
			'chatId' => $chatId,
		]);
	}

	private function getSessionManager(): SessionManager
	{
		return ServiceLocator::getInstance()->get(SessionManager::class);
	}

	private function getStopIntentService(): GenerationStopIntentService
	{
		return ServiceLocator::getInstance()->get(GenerationStopIntentService::class);
	}

	private function getStopRepository(): GenerationStopRepository
	{
		return ServiceLocator::getInstance()->get(GenerationStopRepository::class);
	}

	private function getRequestSigner(): RequestSignerService
	{
		return ServiceLocator::getInstance()->get(RequestSignerService::class);
	}

	private function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
