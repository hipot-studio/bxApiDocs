<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\MessageFeedback;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Enum\MessageVoteValue;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionService;
use Bitrix\AiAssistant\Core\Repository\MessageVoteRepository;
use Bitrix\AiAssistant\Core\Repository\MessageVoteSyncRepository;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\Im\V2\Message;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Loader;
use Bitrix\Main\Engine\UrlManager;

class MessageVoteService
{
	public function __construct(
		private readonly Feature $feature,
		private readonly MessageVoteRepository $voteRepository,
		private readonly MessageVoteSyncRepository $voteSyncRepository,
		private readonly MessageParamsRepository $messageParamsRepository,
		private readonly Connection $connection,
		private readonly AnswerVersionService $answerVersionService,
	)
	{
	}

	public function saveVote(Message $message, int $userId, MessageVoteValue $vote): bool
	{
		$botCode = $this->resolveVoteBotCode($message, $userId);
		if ($botCode === null)
		{
			return false;
		}

		return $this->changeVote($message, $userId, $vote, $botCode);
	}

	public function removeVote(Message $message, int $userId): bool
	{
		if ($this->resolveVoteBotCode($message, $userId) === null)
		{
			return false;
		}

		return $this->changeVote($message, $userId, null, null);
	}

	private function changeVote(Message $message, int $userId, ?MessageVoteValue $vote, ?string $botCode): bool
	{
		$messageId = (int)$message->getId();
		$feedbackEnabled = $this->feature->isMessageVoteFeedbackEnabled();
		if (!$feedbackEnabled && $vote !== null)
		{
			return $this->persistVote($message, $messageId, $userId, $vote, $botCode);
		}
		if ($vote !== null)
		{
			return $this->saveVoteWithFeedbackPolicy(
				$message,
				$messageId,
				$userId,
				$vote,
				$botCode,
				$feedbackEnabled,
			);
		}
		$traceId = $feedbackEnabled ? $this->resolveTraceId($messageId) : null;

		$portalBaseUrl = UrlManager::getInstance()->getHostUrl();

		$this->connection->startTransaction();
		try
		{
			$hadVote = $this->voteRepository->lockForUser($messageId, $userId);
			$lockedPair = $feedbackEnabled
				? $this->voteSyncRepository->lockPair($messageId, $userId)
				: $this->voteSyncRepository->lockExistingPair($messageId, $userId);
			if ($feedbackEnabled && $lockedPair === null)
			{
				$this->connection->rollbackTransaction();

				return false;
			}
			if (!$feedbackEnabled && $lockedPair === null && $vote === null && $hadVote)
			{
				$traceId = $this->resolveTraceId($messageId, true);
				if ($traceId !== null)
				{
					$lockedPair = $this->voteSyncRepository->lockPair($messageId, $userId);
					if ($lockedPair === null)
					{
						$this->connection->rollbackTransaction();

						return false;
					}
				}
			}
			$isSaved = $this->persistVote($message, $messageId, $userId, $vote, $botCode, $hadVote);
			$isQueued = $isSaved && ($lockedPair === null || $this->voteSyncRepository->recordChange(
				$messageId,
				$userId,
				$lockedPair,
				$vote,
				$traceId,
				$portalBaseUrl,
				$hadVote,
			));
			if (!$isQueued)
			{
				$this->connection->rollbackTransaction();

				return false;
			}
			$this->connection->commitTransaction();
		}
		catch (\Throwable $e)
		{
			$this->connection->rollbackTransaction();
			throw $e;
		}

		return true;
	}

	private function saveVoteWithFeedbackPolicy(
		Message $message,
		int $messageId,
		int $userId,
		MessageVoteValue $vote,
		?string $botCode,
		bool $feedbackEnabled,
	): bool
	{
		$this->connection->startTransaction();
		try
		{
			$isSaved = $this->persistVote($message, $messageId, $userId, $vote, $botCode);
			$lockedPair = !$isSaved
				? null
				: ($feedbackEnabled
					? $this->voteSyncRepository->lockPair($messageId, $userId)
					: $this->voteSyncRepository->lockExistingPair($messageId, $userId));
			$hadVote = $lockedPair !== null && !empty($lockedPair['DESIRED_VALUE']);
			$isQueued = $isSaved && (!$feedbackEnabled || $lockedPair !== null)
				&& ($lockedPair === null || $this->voteSyncRepository->recordChange(
				$messageId,
				$userId,
				$lockedPair,
				$vote,
				$feedbackEnabled ? $this->resolveTraceId($messageId) : null,
				UrlManager::getInstance()->getHostUrl(),
				$hadVote,
			));
			if (!$isQueued)
			{
				$this->connection->rollbackTransaction();

				return false;
			}
			$this->connection->commitTransaction();
		}
		catch (\Throwable $e)
		{
			$this->connection->rollbackTransaction();
			throw $e;
		}

		return true;
	}

	private function resolveTraceId(int $messageId, bool $strict = false): ?string
	{
		$params = $strict
			? $this->messageParamsRepository->getMessageParamsStrict($messageId)
			: $this->messageParamsRepository->getMessageParams($messageId);
		$traceId = $params[LangfuseTraceId::PARAM_NAME] ?? null;

		return is_string($traceId) && preg_match('/^[0-9a-f]{32}$/', $traceId) ? $traceId : null;
	}

	private function persistVote(
		Message $message,
		int $messageId,
		int $userId,
		?MessageVoteValue $vote,
		?string $botCode,
		?bool $hadVote = null,
	): bool
	{
		if ($vote === null)
		{
			return $hadVote === false || $this->voteRepository->deleteForUser($messageId, $userId);
		}

		return $this->voteRepository->upsert(
			$messageId,
			(int)$message->getChatId(),
			$userId,
			(int)$message->getAuthorId(),
			$botCode,
			$vote,
		);
	}

	public function collectUserVotes(array $messageIds, int $userId): array
	{
		if (!$this->feature->isBitrixGptV2Available() || $userId <= 0)
		{
			return [];
		}

		return $this->voteRepository->getByMessageIds($messageIds, $userId);
	}

	private function resolveVoteBotCode(Message $message, int $userId): ?string
	{
		$messageId = (int)$message->getId();
		$chatId = (int)$message->getChatId();
		$authorId = (int)$message->getAuthorId();
		if (($messageId <= 0) || ($chatId <= 0) || ($authorId <= 0) || ($userId <= 0))
		{
			return null;
		}

		if (!$this->feature->isBitrixGptV2Available())
		{
			return null;
		}

		if (!$message->checkAccess($userId)->isSuccess())
		{
			return null;
		}
		if ($this->answerVersionService->isSuccessfulMain($messageId) === false)
		{
			return null;
		}

		return self::resolveBotCode($authorId);
	}

	public static function resolveBotCode(?int $botId): ?string
	{
		if (($botId === null) || ($botId <= 0) || !Loader::includeModule('imbot'))
		{
			return null;
		}

		if ($botId === ImBot::getBotId())
		{
			return ImBot::BOT_CODE;
		}

		if ($botId === CopilotChatBot::getBotId())
		{
			return CopilotChatBot::BOT_CODE;
		}

		return null;
	}
}
