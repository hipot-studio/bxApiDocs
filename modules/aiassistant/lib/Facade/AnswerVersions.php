<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Facade;

use Bitrix\AiAssistant\Core\Regeneration\Enum\RegenerateDecision;
use Bitrix\AiAssistant\Core\Regeneration\Repository\AnswerVersionRepository;
use Bitrix\AiAssistant\Core\Regeneration\Service\AnswerVersionService;
use Bitrix\AiAssistant\Core\Regeneration\Service\RegenerationService;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Service\MessageFeedback\MessageVoteService;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use RuntimeException;
use Throwable;

class AnswerVersions
{
	private const ERROR_CODES = [
		'INVALID_ARGUMENT', 'ACCESS_DENIED', 'STATE_UNAVAILABLE', 'INVALID_VERSION', 'REVISION_CONFLICT',
		'CONTINUATION_RESERVED', 'SELECTION_FROZEN', 'CLIENT_UNSUPPORTED', 'FEATURE_DISABLED',
		'NOT_ELIGIBLE', 'START_FAILED',
	];
	private const SNAPSHOT_ERRORS = ['REVISION_CONFLICT', 'CONTINUATION_RESERVED', 'SELECTION_FROZEN'];
	private const ATTEMPT_STATUSES = [
		'reserved', 'submitting', 'accepted', 'unknown', 'delivering', 'success', 'failed', 'stopped',
	];

	public function __construct(
		private readonly AnswerVersionRepository $repository,
		private readonly AnswerVersionService $versions,
		private readonly RegenerationService $regeneration,
		private readonly MessageParamsRepository $messageParams,
	)
	{
	}

	public function get(int $userId, int $chatId, array $messageIds): Result
	{
		try
		{
			if (!array_is_list($messageIds) || count($messageIds) < 1 || count($messageIds) > 100)
			{
				throw new RuntimeException('INVALID_ARGUMENT');
			}
			$this->assertIds($messageIds);
			$this->accessibleMessages($userId, $chatId, $messageIds);
			$this->versions->recoverUnboundReservations($chatId);
			$chains = $this->repository->getByMessageIds($messageIds);
			$params = $this->messageParams->getMessagesParams($messageIds);
			$unversioned = [];
			foreach ($messageIds as $id)
			{
				$metadata = $params[$id] ?? [];
				$triggerId = array_key_exists(MessageParamsRepository::ANSWER_VERSIONS, $metadata)
					? $id
					: ($metadata[MessageParamsRepository::ANSWER_VERSION_REF]['triggerMessageId'] ?? null);
				if ($triggerId === null)
				{
					$unversioned[] = $id;
				}
				elseif (!isset($chains[$triggerId]))
				{
					throw new RuntimeException('STATE_UNAVAILABLE');
				}
			}
			foreach ($chains as $chain)
			{
				if (($chain['chatId'] ?? null) !== $chatId)
				{
					throw new RuntimeException('ACCESS_DENIED');
				}
			}

			return (new Result())->setData([
				'items' => $this->project($chains, $userId),
				'unversionedMessageIds' => $unversioned,
			]);
		}
		catch (Throwable $exception)
		{
			return $this->failure($exception);
		}
	}

	public function select(int $userId, int $triggerMessageId, int $version, int $expectedRevision): Result
	{
		try
		{
			$source = $this->accessibleMessage($triggerMessageId, $userId);
			if ((int)$source->getAuthorId() !== $userId)
			{
				throw new RuntimeException('ACCESS_DENIED');
			}
			if (!in_array($version, [1, 2], true) || $expectedRevision <= 0)
			{
				throw new RuntimeException('INVALID_VERSION');
			}
			$this->versions->recoverUnboundReservations((int)$source->getChatId());
			$chain = $this->versions->select($userId, $triggerMessageId, $version, $expectedRevision);

			return (new Result())->setData(['item' => $this->project([$chain], $userId)[0]]);
		}
		catch (Throwable $exception)
		{
			return $this->failure($exception, $userId, $triggerMessageId);
		}
	}

	public function regenerate(
		int $userId,
		int $answerMessageId,
		?int $expectedRevision,
		string $clientCapability,
	): Result
	{
		$triggerMessageId = null;
		try
		{
			$answer = $this->accessibleMessage($answerMessageId, $userId);
			$triggerMessageId = (int)$answer->getParams()->get(Params::COPILOT_TRIGGER_MESSAGE_ID)->getValue();
			$source = $this->accessibleMessage($triggerMessageId, $userId);
			if (
				(int)$source->getChatId() !== (int)$answer->getChatId()
				|| (int)$source->getAuthorId() !== $userId
			)
			{
				throw new RuntimeException('ACCESS_DENIED');
			}
			if ($clientCapability !== AnswerVersionService::CLIENT_CAPABILITY)
			{
				throw new RuntimeException('CLIENT_UNSUPPORTED');
			}
			if ($expectedRevision !== null && $expectedRevision <= 0)
			{
				throw new RuntimeException('INVALID_ARGUMENT');
			}
			$result = $this->regeneration->regenerateVersioned(
				$userId, $answerMessageId, $expectedRevision, $clientCapability,
			);
			if (($result['decision'] ?? null) === RegenerateDecision::Error->value)
			{
				throw new RuntimeException('START_FAILED');
			}

			return (new Result())->setData([
				'item' => $this->project([$result['item']], $userId)[0],
				'alreadyRunning' => ($result['alreadyRunning'] ?? false) === true,
			]);
		}
		catch (Throwable $exception)
		{
			return $this->failure($exception, $userId, $triggerMessageId);
		}
	}

	private function accessibleMessage(int $messageId, int $userId): Message
	{
		if ($messageId <= 0 || $userId <= 0)
		{
			throw new RuntimeException('ACCESS_DENIED');
		}
		$messages = $this->loadMessages([$messageId]);
		$message = $messages[$messageId] ?? null;
		if ($message === null)
		{
			throw new RuntimeException('ACCESS_DENIED');
		}
		$this->accessibleMessages($userId, (int)$message->getChatId(), [$messageId], $messages);

		return $message;
	}

	private function accessibleMessages(
		int $userId,
		int $chatId,
		array $messageIds,
		?MessageCollection $messages = null,
	): MessageCollection
	{
		$chat = Chat::getInstance($chatId);
		if (
			$userId <= 0 || $chatId <= 0
			|| $chat->getType() !== Chat::IM_TYPE_COPILOT
			|| $chat->getRelationByUserId($userId) === null
			|| !$chat->checkAccess($userId)->isSuccess()
		)
		{
			throw new RuntimeException('ACCESS_DENIED');
		}
		$messages ??= $this->loadMessages($messageIds);
		foreach ($messageIds as $id)
		{
			if (!$this->isMessageAvailable($messages[$id] ?? null, $chatId, $userId))
			{
				throw new RuntimeException('ACCESS_DENIED');
			}
		}

		return $messages;
	}

	private function isMessageAvailable(?Message $message, int $chatId, int $userId): bool
	{
		return $message !== null
			&& (int)$message->getChatId() === $chatId
			&& $message->getParams()->get(Params::IS_DELETED)->getValue() !== true
			&& $message->checkAccess($userId)->isSuccess();
	}

	private function project(array $chains, int $userId): array
	{
		$allIds = [];
		foreach ($chains as $chain)
		{
			$allIds[] = $chain['triggerMessageId'];
			if (isset($chain['frozenByTurn']))
			{
				$allIds[] = $chain['frozenByTurn'];
			}
			foreach (['v1', 'v2'] as $key)
			{
				if (is_array($chain[$key] ?? null))
				{
					$allIds = [...$allIds, ...$this->resultIds($chain[$key])];
				}
			}
			$allIds = [...$allIds, ...($chain['currentAttempt']['outputMessageIds'] ?? [])];
		}
		$this->assertIds(array_values(array_unique($allIds)), errorCode: 'STATE_UNAVAILABLE');
		$messages = $this->loadMessages(array_values(array_unique($allIds)));
		$permissionsByTrigger = $this->versions->getPermissionsForChains($chains, $userId);
		$items = [];
		foreach ($chains as $chain)
		{
			$chatId = $chain['chatId'];
			$this->accessibleMessages($userId, $chatId, [$chain['triggerMessageId']], $messages);
			if (
				!is_int($chain['authorId']) || $chain['authorId'] <= 0
				|| (int)$messages[$chain['triggerMessageId']]->getAuthorId() !== $chain['authorId']
				|| !is_int($chain['revision']) || $chain['revision'] <= 0
				|| !in_array($chain['selectedVersion'], [1, 2], true)
				|| !array_key_exists('frozenByTurn', $chain)
				|| ($chain['frozenByTurn'] !== null
					&& (!is_int($chain['frozenByTurn']) || $chain['frozenByTurn'] <= 0))
				|| !is_array($chain['v1'] ?? null)
				|| ($chain['selectedVersion'] === 2 && ($chain['v2']['status'] ?? null) !== 'success')
			)
			{
				throw new RuntimeException('STATE_UNAVAILABLE');
			}
			$versions = [];
			foreach ([1 => 'v1', 2 => 'v2'] as $number => $key)
			{
				$result = $chain[$key] ?? null;
				if ($result === null)
				{
					continue;
				}
				if (!in_array($result['status'] ?? null, ['success', 'failed', 'stopped'], true))
				{
					throw new RuntimeException('STATE_UNAVAILABLE');
				}
				$ids = $this->resultIds($result);
				$available = array_values(array_filter(
					$ids,
					fn (int $id): bool => $this->isMessageAvailable($messages[$id] ?? null, $chatId, $userId),
				));
				$mainId = in_array($result['mainMessageId'] ?? null, $available, true) ? $result['mainMessageId'] : null;
				$availability = $available === [] ? 'unavailable' : 'partial';
				if ($available !== [] && count($available) === count($ids))
				{
					$availability = 'available';
				}
				$versions[] = [
					'version' => $number,
					'status' => $result['status'],
					'mainMessageId' => $mainId,
					'outputMessageIds' => array_values(array_intersect($result['outputMessageIds'], $available)),
					'availability' => $availability,
					'canVote' => $result['status'] === 'success' && $mainId !== null
						&& MessageVoteService::resolveBotCode((int)$messages[$mainId]->getAuthorId()) !== null,
				];
			}
			$attempt = $chain['currentAttempt'] ?? null;
			if ($attempt !== null)
			{
				if (
					!is_string($attempt['id'] ?? null)
					|| preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $attempt['id']) !== 1
					|| !is_int($attempt['number'] ?? null) || $attempt['number'] <= 0
					|| !in_array($attempt['state'] ?? null, self::ATTEMPT_STATUSES, true)
				)
				{
					throw new RuntimeException('STATE_UNAVAILABLE');
				}
				$visible = array_filter(
					$attempt['outputMessageIds'] ?? [],
					fn (int $id): bool => $this->isMessageAvailable($messages[$id] ?? null, $chatId, $userId),
				);
				$attempt = [
					'id' => $attempt['id'],
					'number' => $attempt['number'],
					'status' => $attempt['state'],
					'hasVisibleResult' => $visible !== [],
				];
			}
			$permissions = $permissionsByTrigger[$chain['triggerMessageId']] ?? null;
			if (!is_bool($permissions['canSelect'] ?? null) || !is_bool($permissions['canRegenerate'] ?? null))
			{
				throw new RuntimeException('STATE_UNAVAILABLE');
			}
			$frozenByTurn = $chain['frozenByTurn'];
			if ($frozenByTurn !== null && !$this->isMessageAvailable($messages[$frozenByTurn] ?? null, $chatId, $userId))
			{
				$frozenByTurn = null;
			}
			$items[] = [
				'triggerMessageId' => $chain['triggerMessageId'],
				'chatId' => $chatId,
				'authorId' => $chain['authorId'],
				'revision' => $chain['revision'],
				'selectedVersion' => $chain['selectedVersion'],
				'frozenVersion' => $chain['frozenByTurn'] !== null ? $chain['selectedVersion'] : null,
				'frozenByTurn' => $frozenByTurn,
				'versions' => $versions,
				'attempt' => $attempt,
				'canSelect' => ($permissions['canSelect'] ?? false) === true && $chain['authorId'] === $userId,
				'canRegenerate' => ($permissions['canRegenerate'] ?? false) === true && $chain['authorId'] === $userId,
			];
		}

		return $items;
	}

	private function resultIds(array $result): array
	{
		$ids = $result['outputMessageIds'] ?? [];
		if (($result['mainMessageId'] ?? null) !== null)
		{
			$ids[] = $result['mainMessageId'];
		}
		$this->assertIds($ids, false, 'STATE_UNAVAILABLE');

		return array_values(array_unique($ids));
	}

	private function assertIds(array $ids, bool $unique = true, string $errorCode = 'INVALID_ARGUMENT'): void
	{
		foreach ($ids as $id)
		{
			if (!is_int($id) || $id <= 0)
			{
				throw new RuntimeException($errorCode);
			}
		}
		if ($unique && count(array_unique($ids)) !== count($ids))
		{
			throw new RuntimeException($errorCode);
		}
	}

	private function loadMessages(array $ids): MessageCollection
	{
		return (new MessageCollection($ids))->fillParams();
	}

	private function failure(Throwable $exception, int $userId = 0, ?int $triggerMessageId = null): Result
	{
		$code = $exception instanceof RuntimeException && in_array($exception->getMessage(), self::ERROR_CODES, true)
			? $exception->getMessage()
			: 'STATE_UNAVAILABLE';
		$customData = null;
		if ($triggerMessageId !== null && in_array($code, self::SNAPSHOT_ERRORS, true))
		{
			try
			{
				$chain = $this->versions->getChain($triggerMessageId);
				if ($chain !== null)
				{
					$customData = ['item' => $this->project([$chain], $userId)[0]];
				}
			}
			catch (Throwable)
			{
				$code = 'STATE_UNAVAILABLE';
			}
		}

		return (new Result())->addError(new Error('Answer version request failed.', $code, $customData));
	}
}
