<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Agent;

use Bitrix\Main\Error;
use Bitrix\Tasks\Internals\Registry\TaskRegistry;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Integration\Im\ForumCommentsMessageRetryLock;
use Bitrix\Tasks\V2\Internal\Integration\Im\ForumCommentsMessageRetrySchedulerInterface;
use Bitrix\Tasks\V2\Internal\Integration\Im\ForumCommentsMessageService;
use Bitrix\Tasks\V2\Internal\LoggerInterface;
use Bitrix\Tasks\V2\Internal\Repository\ChatRepository;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\TaskLegacyFeatureService;
use CAgent;
use Throwable;

class RetryForumCommentsMessage implements ForumCommentsMessageRetrySchedulerInterface
{
	private const MAX_ERRORS = 3;
	private const STALL_TIMEOUT = 86400;
	private const RETRY_INTERVAL = 60;
	private const FAILURE_MARKER = 'TASKS_FORUM_COMMENTS_RETRY_FAILED';

	public function __construct(
		private readonly ForumCommentsMessageRetryLock $lock,
		private readonly ForumCommentsMessageService $service,
		private readonly ChatRepository $chatRepository,
		private readonly TaskLegacyFeatureService $legacyFeatureService,
		private readonly LoggerInterface $logger,
	)
	{
	}

	public function notifyNewChat(Entity\Task $task): Result
	{
		$taskId = $task->getId();
		$chatId = $task->chatId ?? 0;
		$result = $this->result('deferred');
		try
		{
			$this->lock->run($taskId, $chatId, function () use ($taskId, $chatId, &$result): void {
				$freshTask = $this->currentTask($taskId, $chatId);
				if ($freshTask === null)
				{
					$result = $this->result('skipped');

					return;
				}

				if ($this->findLocked($taskId, $chatId) !== null)
				{
					return;
				}

				$id = $this->addAgent(self::agentName($this->arguments($taskId, $chatId)));
				if (!$id)
				{
					$result = $this->result('retry', 7);
					$this->log($taskId, $chatId, [], 7);

					return;
				}

				$state = [];
				$result = $this->service->ensure($freshTask, $state);
				if ($this->terminal($result) && !$this->deleteAgent($id))
				{
					$this->log($taskId, $chatId, [], 7);
				}
			});
		}
		catch (Throwable)
		{
			$this->log($taskId, $chatId, [], 7);
			$result = $this->result('retry', 7);
		}

		return $result;
	}

	public function schedule(int $taskId, int $chatId, array $scanState = []): bool
	{
		$scheduled = false;
		try
		{
			$this->lock->run($taskId, $chatId, function () use ($taskId, $chatId, $scanState, &$scheduled): void {
				$scheduled = $this->scheduleLocked($taskId, $chatId, $scanState);
			});
		}
		catch (Throwable)
		{
			$this->log($taskId, $chatId, [], 7);
		}

		return $scheduled;
	}

	public function scheduleLocked(int $taskId, int $chatId, array $scanState = []): bool
	{
		if (isset($scanState['chatId']) && $scanState['chatId'] !== $chatId)
		{
			return false;
		}

		$name = self::agentName($this->arguments($taskId, $chatId, $scanState));
		if ($name === '')
		{
			return false;
		}
		if ($this->currentTask($taskId, $chatId) === null)
		{
			return false;
		}

		return $this->findLocked($taskId, $chatId) !== null || (bool)$this->addAgent($name);
	}

	public static function execute(
		int $taskId,
		int $chatId,
		int $phase = 0,
		int $start = 1,
		int $end = 0,
		int $probe = 0,
		int $lastId = 0,
		int $lastDate = 0,
		int $errors = 0,
		int $firstExecutionAt = 0,
		int $lastProgressAt = 0,
		int $reason = 0,
	): string
	{
		$arguments = [
			$taskId, $chatId, $phase, $start, $end, $probe, $lastId, $lastDate,
			$errors, $firstExecutionAt, $lastProgressAt, $reason,
		];
		$name = self::agentName($arguments);
		if ($name === '')
		{
			return '';
		}

		try
		{
			$scheduler = Container::getInstance()->get(ForumCommentsMessageRetrySchedulerInterface::class);

			return $scheduler instanceof self ? $scheduler->continueLocked($arguments) : $name;
		}
		catch (Throwable)
		{
			$next = self::failureArguments($arguments, time(), 7);
			try
			{
				Container::getInstance()->get(LoggerInterface::class)->logWarning([
					'taskId' => $taskId, 'chatId' => $chatId, 'reasonCode' => 7, 'errors' => $next[8],
					'state' => array_slice($arguments, 1, 7),
				], self::FAILURE_MARKER);
			}
			catch (Throwable)
			{
			}

			return self::exhausted($next, time()) ? '' : self::agentName($next);
		}
	}

	private function continueLocked(array $arguments): string
	{
		[$taskId, $chatId] = $arguments;
		$nextName = self::agentName($arguments);
		try
		{
			$this->lock->run($taskId, $chatId, function () use ($taskId, $chatId, $arguments, &$nextName): void {
				$task = $this->currentTask($taskId, $chatId);
				if ($task === null)
				{
					$nextName = '';

					return;
				}

				$state = $this->state($arguments);
				$before = $state;
				$result = $this->service->ensure($task, $state);
				if ($this->terminal($result))
				{
					$nextName = '';

					return;
				}

				$now = $this->now();
				$errors = $arguments[8];
				$first = $arguments[9] ?: $now;
				$progress = $state !== $before ? $now : $arguments[10];
				$reason = (int)($result->getDataByKey('reasonCode') ?? 0);
				if ($reason === 6 || $state['chatId'] !== $chatId)
				{
					$nextName = '';

					return;
				}
				if ($result->getDataByKey('status') === 'retry' && !in_array($reason, [1, 6], true))
				{
					$errors++;
				}

				if ($errors >= self::MAX_ERRORS || $now - ($progress ?: $first) >= self::STALL_TIMEOUT)
				{
					$this->log($taskId, $chatId, $state, $reason, $errors);
					$nextName = '';

					return;
				}

				$nextArguments = $this->arguments($taskId, $chatId, $state, $errors, $first, $progress, $reason);
				$nextName = self::agentName($nextArguments);
			});
		}
		catch (Throwable)
		{
			$next = self::failureArguments($arguments, $this->now(), 3);
			$this->log($taskId, $chatId, $this->state($arguments), 3, $next[8]);
			$nextName = self::exhausted($next, $this->now()) ? '' : self::agentName($next);
		}

		return $nextName;
	}

	protected function currentTask(int $taskId, int $chatId): ?Entity\Task
	{
		$task = TaskRegistry::getInstance()->drop($taskId)->getObject($taskId);
		if (!$task || $this->chatRepository->getByTaskId($taskId)?->getId() !== $chatId
			|| !$this->legacyFeatureService->hasForumComments($taskId))
		{
			return null;
		}

		return new Entity\Task(id: $taskId, chatId: $chatId);
	}

	protected function findLocked(int $taskId, int $chatId): ?int
	{
		$prefix = self::class . "::execute({$taskId}, {$chatId}, ";
		$agents = CAgent::GetList(['ID' => 'ASC'], ['MODULE_ID' => 'tasks', 'NAME' => $prefix . '%', 'USER_ID' => 0]);
		while ($row = $agents->Fetch())
		{
			if (preg_match('/^' . preg_quote($prefix, '/') . '[0-9]+(?:, [0-9]+){9}\);$/D', $row['NAME']))
			{
				return (int)$row['ID'];
			}
		}

		return null;
	}

	protected function addAgent(string $name): int|false
	{
		$id = (int)CAgent::AddAgent($name, 'tasks', 'N', self::RETRY_INTERVAL);

		return $id > 0 ? $id : false;
	}

	protected function deleteAgent(int $id): bool
	{
		return CAgent::Delete($id);
	}

	protected function now(): int
	{
		return time();
	}

	private function arguments(
		int $taskId,
		int $chatId,
		array $state = [],
		int $errors = 0,
		int $first = 0,
		int $progress = 0,
		int $reason = 0,
	): array
	{
		if (!$state)
		{
			return [$taskId, $chatId, 0, 1, 0, 0, 0, 0, $errors, $first, $progress, $reason];
		}

		return [
			$taskId, $state['chatId'] ?? null,
			match ($state['phase'] ?? null) { 'probe' => 0, 'scan' => 1, default => null },
			$state['windowStartId'] ?? null, $state['windowEndId'] ?? null, $state['probeId'] ?? null,
			$state['lastMessageId'] ?? null, $state['lastMessageDate'] ?? null,
			$errors, $first, $progress, $reason,
		];
	}

	private function state(array $args): array
	{
		return [
			'chatId' => $args[1], 'phase' => $args[2] === 0 ? 'probe' : 'scan',
			'windowStartId' => $args[3], 'windowEndId' => $args[4], 'probeId' => $args[5],
			'lastMessageId' => $args[6], 'lastMessageDate' => $args[7],
		];
	}

	private static function agentName(array $arguments): string
	{
		if (count($arguments) !== 12)
		{
			return '';
		}
		foreach ($arguments as $value)
		{
			if (!is_int($value) || $value < 0)
			{
				return '';
			}
		}
		if ($arguments[0] === 0 || $arguments[1] === 0 || $arguments[2] > 1 || $arguments[3] === 0
			|| $arguments[8] > self::MAX_ERRORS || $arguments[11] > 7)
		{
			return '';
		}

		return self::class . '::execute(' . implode(', ', $arguments) . ');';
	}

	private function terminal(Result $result): bool
	{
		return $result->isSuccess() && match ($result->getDataByKey('status')) {
			'present', 'sent' => (int)$result->getId() > 0,
			'skipped' => true,
			default => false,
		};
	}

	private function result(string $status, int $reason = 0): Result
	{
		$result = (new Result())->setDataValues(['status' => $status, 'reasonCode' => $reason]);
		if ($status === 'retry')
		{
			$result->addError(new Error('Could not schedule forum comments message'));
		}

		return $result;
	}

	private static function failureArguments(array $arguments, int $now, int $reason): array
	{
		$arguments[8]++;
		$arguments[9] = $arguments[9] ?: $now;
		$arguments[11] = $reason;

		return $arguments;
	}

	private static function exhausted(array $arguments, int $now): bool
	{
		return $arguments[8] >= self::MAX_ERRORS
			|| $now - ($arguments[10] ?: $arguments[9]) >= self::STALL_TIMEOUT;
	}

	private function log(int $taskId, int $chatId, array $state, int $reason, int $errors = 0): void
	{
		try
		{
			$this->logger->logWarning([
				'taskId' => $taskId, 'chatId' => $chatId,
				'state' => self::agentName($this->arguments($taskId, $chatId, $state)) !== ''
					? array_slice($this->arguments($taskId, $chatId, $state), 1, 7) : [],
				'errors' => $errors, 'reasonCode' => $reason,
			], self::FAILURE_MARKER);
		}
		catch (Throwable)
		{
		}
	}
}
