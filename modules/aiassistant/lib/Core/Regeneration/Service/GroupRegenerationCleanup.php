<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Regeneration\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Repository\MessageVoteRepository;
use Bitrix\AiAssistant\Core\Service\MessageFeedback\LangfuseTraceId;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\Model\MessageTable;
use Bitrix\Main\Engine\UrlManager;
use Throwable;

/** Removes the old visible version after a direct queue acceptance or a late callback. */
final class GroupRegenerationCleanup
{
	public function __construct(
		private readonly GroupRegenerationQuota $quota,
		private readonly MessageParamsRepository $messageParams,
		private readonly MessageVoteRepository $votes,
		private readonly TracedLogger $logger,
	)
	{
	}

	/** @param array{answerId:int,fileMessageIds:list<int>} $candidate */
	public function cleanupCandidate(int $chatId, array $candidate): bool
	{
		if ($this->quota->hasVersionedMessages([$candidate['answerId'], ...$candidate['fileMessageIds']]))
		{
			return true;
		}
		$synchronizeFeedback = Feature::getInstance()->isMessageVoteFeedbackEnabled();
		[$traceId, $portalBaseUrl] = $synchronizeFeedback
			? $this->feedbackContext($candidate['answerId'])
			: [null, null];
		$allDeleted = true;
		$answerBelongsToChat = true;
		foreach ([$candidate['answerId'], ...$candidate['fileMessageIds']] as $messageId)
		{
			$row = MessageTable::getRow(['select' => ['ID', 'CHAT_ID'], 'filter' => ['=ID' => $messageId]]);
			if ($row !== false && (int)$row['CHAT_ID'] !== $chatId)
			{
				$this->logger->warning('Group regeneration candidate belongs to another chat', [
					'messageId' => $messageId,
					'chatId' => $chatId,
				]);
				$allDeleted = false;
				if ($messageId === $candidate['answerId'])
				{
					$answerBelongsToChat = false;
				}
				continue;
			}
			if ($row !== false && !ImBot::deleteMessage($messageId))
			{
				$this->logger->warning('Unable to delete accepted group regeneration message {messageId}', [
					'messageId' => $messageId,
				]);
				$allDeleted = false;
			}
		}
		try
		{
			if ($answerBelongsToChat)
			{
				$this->votes->deleteByMessageId(
					$candidate['answerId'],
					$synchronizeFeedback,
					$traceId,
					$portalBaseUrl,
				);
			}
		}
		catch (Throwable $exception)
		{
			$this->logger->warning('Unable to delete votes for regenerated group answer', [
					'messageId' => $candidate['answerId'],
					'exception' => $exception,
			]);
			$allDeleted = false;
		}

		return $allDeleted;
	}

	public function cleanupForContext(int $chatId, int $triggerId, string $contextId): bool
	{
		$candidate = $this->quota->candidateForContext($triggerId, $contextId);
		if ($candidate === null)
		{
			return $this->quota->isCleanupDoneForContext($triggerId, $contextId);
		}
		return $this->cleanupCandidate($chatId, $candidate)
			&& $this->quota->markCleanupDoneForContext($triggerId, $contextId);
	}

	/** @return array{?string, string} */
	private function feedbackContext(int $messageId): array
	{
		$traceId = $this->messageParams->getMessageParams($messageId)[LangfuseTraceId::PARAM_NAME] ?? null;

		return [
			LangfuseTraceId::isValid($traceId) ? $traceId : null,
			UrlManager::getInstance()->getHostUrl(),
		];
	}
}
