<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\MessageFeedback;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Enum\MessageVoteValue;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Service\AiClient;
use Bitrix\AiAssistant\Core\Dto\FeedbackScoreDto;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;

/** Sends legacy one-shot feedback jobs kept for callers outside the message vote service. */
class MessageVoteScoreService
{
	/**
	 * Legacy one-shot entry point kept for callers outside the message vote service.
	 */
	public function scheduleForVote(int $messageId, int $userId, MessageVoteValue $vote): void
	{
		if (!$this->getFeature()->isMessageVoteFeedbackEnabled())
		{
			return;
		}

		$this->enqueue([$this, 'submitForVote'], [$messageId, $userId, $vote]);
	}

	/**
	 * Background job body: resolves the Langfuse trace id for the message and, if present,
	 * sends the feedback score through the Marta client.
	 *
	 * Missing trace id is a normal case in production (not every message is traced) and is
	 * treated as a silent no-op, not an error. Any unexpected failure is logged and swallowed —
	 * this method must never throw, since it runs detached from the original request/response cycle.
	 */
	public function submitForVote(int $messageId, int $userId, MessageVoteValue $vote): void
	{
		try
		{
			$params = $this->getMessageParamsRepository()->getMessageParams($messageId);
			$traceId = $params[LangfuseTraceId::PARAM_NAME] ?? null;

			if (!is_string($traceId) || $traceId === '')
			{
				return;
			}

			$dto = FeedbackScoreDto::forVote($traceId, $messageId, $vote, $userId);

			$this->getAiClient()->sendFeedback($dto);
		}
		catch (\Throwable $throwable)
		{
			$this->getTracedLogger()->error(sprintf(
				"MessageVoteScoreService failed to submit feedback score. Message ID: %s, User ID: %s. Error: %s",
				$messageId,
				$userId,
				$throwable->getMessage(),
			));
		}
	}

	/**
	 * Seam for tests: puts a callable on the application's background job queue.
	 */
	protected function enqueue(callable $callback, array $parameters): void
	{
		Application::getInstance()->addBackgroundJob($callback, $parameters);
	}

	protected function getFeature(): Feature
	{
		return Feature::getInstance();
	}

	protected function getMessageParamsRepository(): MessageParamsRepository
	{
		return ServiceLocator::getInstance()->get(MessageParamsRepository::class);
	}

	protected function getAiClient(): AiClient
	{
		return ServiceLocator::getInstance()->get(AiClient::class);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
