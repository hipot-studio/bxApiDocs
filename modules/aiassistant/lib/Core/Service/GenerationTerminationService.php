<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\Im\V2\Chat\Copilot\GenerationStatus;
use Bitrix\Main\DI\ServiceLocator;

/**
 * What every ordinary end of a turn owes, whichever way it ended: announce that the generation is
 * over, and take the stop intent with it.
 *
 * The announcement matters because the client enters the locked state on a pull signal and leaves it
 * on a terminal one - without it the input stays blocked until the whole chat is loaded again. The
 * intent matters because a click that lost the race to an ordinary answer leaves behind a row nobody
 * will ever poll for.
 *
 * The confirmed-stop path does not go through here: it has its own ordering under the pending lock
 * (see StoppedTurnFinalizer).
 */
class GenerationTerminationService
{
	public function completed(int $chatId, int $userId, ?string $contextId, ?int $messageId = null): void
	{
		$this->dropStopIntent($contextId);
		$this->publish(GenerationStatus::Completed->value, $chatId, $userId, $messageId);
	}

	public function failed(int $chatId, int $userId, ?string $contextId, ?int $messageId = null): void
	{
		$this->dropStopIntent($contextId);
		$this->publish(GenerationStatus::Error->value, $chatId, $userId, $messageId);
	}

	private function dropStopIntent(?string $contextId): void
	{
		if ($contextId === null || $contextId === '')
		{
			return;
		}

		$this->getStopIntentService()->drop($contextId);
	}

	/** @internal protected only as a test seam (the termination test records the signal); not a stable override point. */
	protected function publish(string $status, int $chatId, int $userId, ?int $messageId = null): void
	{
		$publisher = $this->getGenerationStatePublisher();

		match ($status)
		{
			GenerationStatus::Completed->value => $publisher->publishCompleted($chatId, $userId, $messageId),
			GenerationStatus::Error->value => $publisher->publishError($chatId, $userId, $messageId),
			default => null,
		};
	}

	protected function getStopIntentService(): GenerationStopIntentService
	{
		return ServiceLocator::getInstance()->get(GenerationStopIntentService::class);
	}

	protected function getGenerationStatePublisher(): CopilotGenerationStatePublisher
	{
		return ServiceLocator::getInstance()->get(CopilotGenerationStatePublisher::class);
	}
}
