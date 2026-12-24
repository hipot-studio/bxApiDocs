<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\RemoteMcp\Contract\McpSelectionContract;
use Bitrix\AiAssistant\RemoteMcp\Repository\McpSelectionRepository;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\CopilotChat;
use Throwable;

/**
 * Server side state of the MCP servers selected for a user and chat pair.
 */
class ChatMcpSelectionState
{
	public function __construct(
		private readonly McpSelectionRepository $repository,
		private readonly MessageMcpSelectionValidator $validator,
		private readonly TracedLogger $logger,
	)
	{
	}

	/**
	 * @param list<int> $authIds
	 */
	public function syncAuthIdsFromIncomingMessage(int $userId, int $chatId, array $authIds): void
	{
		$authIds = $this->normalizeAuthIds($authIds);
		if ($authIds === null)
		{
			return;
		}

		$this->syncNormalizedAuthIds($userId, $chatId, $authIds);
	}

	public function syncFromIncomingMessage(int $userId, int $chatId, mixed $rawAuthId): void
	{
		$authId = $this->normalizeAuthId($rawAuthId);
		if ($authId === null)
		{
			return;
		}

		$this->syncNormalizedAuthIds($userId, $chatId, [$authId], true);
	}

	/**
	 * @param list<int> $authIds
	 */
	private function syncNormalizedAuthIds(
		int $userId,
		int $chatId,
		array $authIds,
		bool $preserveExistingMultiSelection = false,
	): void
	{
		if ($userId <= 0 || $chatId <= 0)
		{
			return;
		}

		try
		{
			if (!$this->isAccessibleCopilotChat($userId, $chatId))
			{
				return;
			}

			$currentAuthIds = $this->repository->get($userId, $chatId);
			if ($preserveExistingMultiSelection && count($currentAuthIds) > 1)
			{
				return;
			}

			if ($currentAuthIds === $authIds)
			{
				return;
			}

			$this->repository->replaceIfMatches(
				$userId,
				$chatId,
				$currentAuthIds,
				$authIds,
			);
		}
		catch (Throwable $e)
		{
			$this->logger->warning('Unable to store MCP selection from incoming message', [
				'userId' => $userId,
				'chatId' => $chatId,
				'exceptionClass' => $e::class,
				'message' => $e->getMessage(),
			]);
		}
	}

	/**
	 * Returns the stored selection only while it stays available to the user.
	 * An unavailable authorization is not substituted, but it is never removed either.
	 *
	 * Chat access is rechecked on every read: the caller resolves the chat from a client supplied
	 * message id, so a user who has left the chat must not get their own server substituted there.
	 * The storage is read first, because most server created messages have nothing stored and the
	 * read is a single row, while the access check walks the chat and its relations. The feature
	 * lock comes even earlier: while it holds nothing can be substituted at all. It is an option
	 * lookup for the portals that keep the feature off and a regional tariff verdict for the rest,
	 * and both stay cheaper than the read they guard.
	 */
	public function resolveAuthId(int $userId, int $chatId): ?int
	{
		return $this->resolveAuthIds($userId, $chatId)[0] ?? null;
	}

	/**
	 * @return list<int>
	 */
	public function resolveAuthIds(int $userId, int $chatId): array
	{
		if ($userId <= 0 || $chatId <= 0)
		{
			return [];
		}

		try
		{
			if ($this->validator->isRemoteMcpLocked())
			{
				return [];
			}

			$authIds = $this->repository->get($userId, $chatId);
			if ($authIds === [])
			{
				return [];
			}

			if (!$this->isAccessibleCopilotChat($userId, $chatId))
			{
				return [];
			}

			foreach ($authIds as $authId)
			{
				if ($this->validator->getUnavailableReasonWithoutTokenRefresh($userId, $authId) !== null)
				{
					return [];
				}
			}

			return $authIds;
		}
		catch (Throwable $e)
		{
			$this->logger->warning('Unable to resolve MCP selection for a server created message', [
				'userId' => $userId,
				'chatId' => $chatId,
				'exceptionClass' => $e::class,
				'message' => $e->getMessage(),
			]);

			return [];
		}
	}

	/**
	 * Same admission rule the REST writer of this storage applies (McpSelectionService::validate()).
	 */
	protected function isAccessibleCopilotChat(int $userId, int $chatId): bool
	{
		$chat = Chat::getInstance($chatId);

		return $chat instanceof CopilotChat && $chat->checkAccess($userId)->isSuccess();
	}

	private function normalizeAuthId(mixed $value): ?int
	{
		return is_numeric($value) && (int)$value > 0 ? (int)$value : null;
	}

	/**
	 * @param array<mixed> $authIds
	 * @return list<int>|null
	 */
	private function normalizeAuthIds(array $authIds): ?array
	{
		if (
			!array_is_list($authIds)
			|| count($authIds) > McpSelectionContract::MAX_AUTH_IDS
		)
		{
			return null;
		}

		$normalizedIds = [];
		$seenIds = [];
		foreach ($authIds as $authId)
		{
			if (!is_int($authId) || $authId <= 0)
			{
				return null;
			}

			if (isset($seenIds[$authId]))
			{
				continue;
			}

			$seenIds[$authId] = true;
			$normalizedIds[] = $authId;
		}

		return $normalizedIds;
	}
}
