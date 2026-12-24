<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\FormFeedback;

use Bitrix\AiAssistant\Core\Dto\FormFeedbackScoreDto;
use Bitrix\AiAssistant\Core\Service\AiClient;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Schedules and performs background delivery of a form feedback submission
 * for a BitrixGPT message to Langfuse via the Marta form feedback endpoint.
 *
 * The synchronous path (schedule) is intentionally cheap: it only enqueues
 * a background job (the feature flag and all input validation are already
 * handled by the controller before the DTO is built). All I/O (HTTP) happens
 * in submit, which runs in the tail of the request as a background job.
 */
class FormFeedbackScoreService
{
	/**
	 * Cheap synchronous entry point called right after the controller has validated
	 * and sanitized the submission. Does not perform any I/O itself — only enqueues
	 * the actual work as a background job so the user's submit is never blocked on network.
	 */
	public function schedule(FormFeedbackScoreDto $dto): void
	{
		$this->enqueue([$this, 'submit'], [$dto]);
	}

	/**
	 * Background job body: sends the form feedback through the Marta client.
	 *
	 * Any failure is logged and swallowed — this method must never throw,
	 * since it runs detached from the original request/response cycle.
	 */
	public function submit(FormFeedbackScoreDto $dto): void
	{
		try
		{
			$this->getAiClient()->sendFormFeedback($dto);
		}
		catch (\Throwable $throwable)
		{
			$this->getTracedLogger()->error(sprintf(
				"FormFeedbackScoreService failed to submit form feedback. Message ID: %s, User ID: %s. Error: %s",
				$dto->messageId,
				$dto->userId,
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

	protected function getAiClient(): AiClient
	{
		return ServiceLocator::getInstance()->get(AiClient::class);
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
