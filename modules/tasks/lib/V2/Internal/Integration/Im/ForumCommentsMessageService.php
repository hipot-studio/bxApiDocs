<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Im;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Tasks\Internals\Registry\TaskRegistry;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Repository\ChatRepository;
use Bitrix\Tasks\V2\Internal\LoggerInterface;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\TaskLegacyFeatureService;
use Throwable;

class ForumCommentsMessageService
{
	private const PAGE_SIZE = 100;

	public function __construct(
		private readonly ForumCommentsMessageReader $reader,
		private readonly MessageSenderInterface $sender,
		private readonly ChatRepository $chatRepository,
		private readonly TaskLegacyFeatureService $legacyFeatureService,
		private readonly LoggerInterface $logger,
		private readonly float $timeBudget = 1.0,
	)
	{
	}

	public function ensure(Entity\Task $task, array &$scanState): Result
	{
		if (!Loader::includeModule('im'))
		{
			return $this->result('retry', reasonCode: 2);
		}

		$deadline = $this->now() + max(0, $this->timeBudget);
		$lockName = null;
		$chatId = $task->chatId ?? 0;
		$stage = 'read';
		$this->useMasterOnly(true);
		try
		{
			$chatId = $this->getCurrentChatId($task->getId());
			if (!$chatId || !$this->legacyFeatureService->hasForumComments($task->getId()))
			{
				$scanState = [];

				return $this->result('skipped');
			}
			if ($task->chatId !== $chatId)
			{
				$scanState = $this->initialState($chatId);

				return $this->result('retry', reasonCode: 6);
			}

			if (!$this->validState($scanState, $chatId))
			{
				$scanState = $this->initialState($chatId);
			}

			$name = 'tasks_forum_comments_' . $chatId;
			if (!$this->lock($name))
			{
				return $this->result('retry', reasonCode: 1);
			}

			$lockName = $name;
			$recheck = $this->recheck($task, $chatId, $scanState);
			if ($recheck !== null)
			{
				return $recheck;
			}

			while ($this->now() < $deadline)
			{
				if ($scanState['phase'] === 'probe')
				{
					$probe = $this->reader->probeBoundary($chatId, $scanState['probeId'], self::PAGE_SIZE);
					$scanState['probeId'] = $probe['probeId'];
					if (!$probe['exhausted'])
					{
						continue;
					}

					$scanState['windowEndId'] = $probe['highWaterId'];
					if ($scanState['windowEndId'] >= $scanState['windowStartId'])
					{
						$scanState['phase'] = 'scan';

						continue;
					}

					if ($this->now() >= $deadline)
					{
						return $this->result('pending');
					}

					$recheck = $this->recheck($task, $chatId, $scanState);
					if ($recheck !== null)
					{
						return $recheck;
					}

					if ($this->now() >= $deadline)
					{
						return $this->result('pending');
					}

					$stage = 'send';
					$result = $this->sender->sendMessage(
						$task->cloneWith(['chatId' => $chatId]),
						new Action\NotifyTaskHasForumComments($task),
					);
					if (!$result->isSuccess() || (int)$result->getId() <= 0)
					{
						return $this->result('retry', reasonCode: 4);
					}

					return $this->result('sent', (int)$result->getId());
				}

				$page = $this->reader->scan(
					$chatId,
					$task->getId(),
					$scanState['windowStartId'],
					$scanState['windowEndId'],
					$scanState['lastMessageId'],
					$scanState['lastMessageDate'],
					self::PAGE_SIZE,
				);
				if ($page['foundMessageId'] !== null)
				{
					return $this->recheck($task, $chatId, $scanState)
						?? $this->result('present', $page['foundMessageId']);
				}

				$scanState['lastMessageId'] = $page['lastId'];
				$scanState['lastMessageDate'] = $page['lastDate'];
				if ($page['exhausted'])
				{
					$scanState['windowStartId'] = $scanState['windowEndId'] + 1;
					$scanState['probeId'] = $scanState['windowEndId'];
					$scanState['lastMessageId'] = 0;
					$scanState['lastMessageDate'] = 0;
					$scanState['phase'] = 'probe';
				}
			}

			return $this->result('pending');
		}
		catch (Throwable)
		{
			$reason = $stage === 'send' ? 5 : 3;
			$this->logRetry($stage, $reason, $task->getId(), $chatId);

			return $this->result('retry', reasonCode: $reason);
		}
		finally
		{
			try
			{
				if ($lockName !== null)
				{
					$this->unlock($lockName);
				}
			}
			finally
			{
				$this->useMasterOnly(false);
			}
		}
	}

	protected function getCurrentChatId(int $taskId): ?int
	{
		$registry = TaskRegistry::getInstance()->drop($taskId);
		if (!$registry->getObject($taskId))
		{
			return null;
		}

		return $this->chatRepository->getByTaskId($taskId)?->getId();
	}

	protected function lock(string $name): bool
	{
		return Application::getConnection()->lock($name, 0);
	}

	protected function unlock(string $name): void
	{
		Application::getConnection()->unlock($name);
	}

	protected function useMasterOnly(bool $mode): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($mode);
	}

	protected function now(): float
	{
		return microtime(true);
	}

	private function recheck(Entity\Task $task, int $chatId, array &$scanState): ?Result
	{
		$currentChatId = $this->getCurrentChatId($task->getId());
		if (!$currentChatId || !$this->legacyFeatureService->hasForumComments($task->getId()))
		{
			$scanState = [];

			return $this->result('skipped');
		}

		if ($currentChatId !== $chatId)
		{
			$scanState = $this->initialState($currentChatId);

			return $this->result('retry', reasonCode: 6);
		}

		return null;
	}

	private function initialState(int $chatId): array
	{
		return [
			'chatId' => $chatId,
			'phase' => 'probe',
			'windowStartId' => 1,
			'windowEndId' => 0,
			'probeId' => 0,
			'lastMessageId' => 0,
			'lastMessageDate' => 0,
		];
	}

	private function validState(array $state, int $chatId): bool
	{
		foreach (['chatId', 'windowStartId', 'windowEndId', 'probeId', 'lastMessageId', 'lastMessageDate'] as $key)
		{
			if (!isset($state[$key]) || !is_int($state[$key]) || $state[$key] < 0)
			{
				return false;
			}
		}

		if ($state['chatId'] !== $chatId || $state['windowStartId'] < 1)
		{
			return false;
		}

		if (($state['phase'] ?? null) === 'probe')
		{
			return $state['windowEndId'] === $state['windowStartId'] - 1
				&& $state['probeId'] >= $state['windowEndId']
				&& $state['lastMessageId'] === 0 && $state['lastMessageDate'] === 0;
		}

		return ($state['phase'] ?? null) === 'scan'
			&& $state['windowEndId'] >= $state['windowStartId']
			&& $state['probeId'] === $state['windowEndId']
			&& (
				($state['lastMessageId'] === 0 && $state['lastMessageDate'] === 0)
				|| (
					$state['lastMessageId'] >= $state['windowStartId']
					&& $state['lastMessageId'] <= $state['windowEndId'] && $state['lastMessageDate'] > 0
				)
			);
	}

	private function logRetry(string $stage, int $reasonCode, int $taskId, int $chatId): void
	{
		try
		{
			$this->logger->logWarning([
				'stage' => $stage, 'reasonCode' => $reasonCode, 'taskId' => $taskId, 'chatId' => $chatId,
			], 'TASKS_FORUM_COMMENTS_MESSAGE_RETRY');
		}
		catch (Throwable)
		{
		}
	}

	private function result(string $status, ?int $messageId = null, int $reasonCode = 0): Result
	{
		$result = (new Result())->setDataValues(['status' => $status, 'reasonCode' => $reasonCode]);
		if ($messageId !== null && $messageId > 0)
		{
			$result->setId($messageId)->setDataValues(['messageId' => $messageId]);
		}
		if ($status === 'retry')
		{
			$result->addError(new Error('Could not ensure forum comments message'));
		}

		return $result;
	}
}
