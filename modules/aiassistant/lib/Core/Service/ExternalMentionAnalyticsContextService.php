<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Facade\TracedLogger;

/** @internal */
class ExternalMentionAnalyticsContextService
{
	public function __construct(
		private readonly ?MessageParamsRepository $repository,
		private readonly ?TracedLogger $logger,
	)
	{
	}

	public function save(int $messageId, int $chatId, array $context): bool
	{
		try
		{
			$repository = $this->getRepository();
			if ($repository === null)
			{
				$this->warn($messageId, $chatId, 'repository_unavailable');

				return false;
			}

			if ($repository->setParam($messageId, $chatId, 'copilotExternalMentionAnalytics', $context) === true)
			{
				return true;
			}

			$this->warn($messageId, $chatId, 'repository_save_failed');
		}
		catch (\Throwable)
		{
			$this->warn($messageId, $chatId, 'repository_exception');
		}

		return false;
	}

	private function warn(int $messageId, int $chatId, string $reason): void
	{
		try
		{
			$this->logger?->warning(
				'copilot_external_mention_analytics_context_save_failed',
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

	protected function getRepository(): ?MessageParamsRepository
	{
		return $this->repository;
	}
}
