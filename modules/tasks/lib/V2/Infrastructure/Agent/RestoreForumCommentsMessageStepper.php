<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Agent;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\Update\Stepper;
use Bitrix\Tasks\Internals\Registry\TaskRegistry;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Integration\Im\ForumCommentsMessageRetryLock;
use Bitrix\Tasks\V2\Internal\Integration\Im\ForumCommentsMessageRetrySchedulerInterface;
use Bitrix\Tasks\V2\Internal\Integration\Im\ForumCommentsMessageService;
use Bitrix\Tasks\V2\Internal\LoggerInterface;
use Bitrix\Tasks\V2\Internal\Model\TaskChatTable;
use Bitrix\Tasks\V2\Internal\Repository\ChatRepository;
use Throwable;

class RestoreForumCommentsMessageStepper extends Stepper
{
	protected static $moduleId = 'tasks';
	private const LIMIT = 20;
	private const TIME_BUDGET = 5.0;
	private const MIGRATION_LOCK = 'tasks_forum_comments_restore';
	private const MIGRATION_CONNECTION = 'tasks_forum_comments_restore_lock';
	private ForumCommentsMessageService $service;
	private ForumCommentsMessageRetrySchedulerInterface $scheduler;
	private ForumCommentsMessageRetryLock $lock;
	private LoggerInterface $logger;

	public function __construct(
		?ForumCommentsMessageService $service = null,
		?ForumCommentsMessageRetrySchedulerInterface $scheduler = null,
		?ForumCommentsMessageRetryLock $lock = null,
		?LoggerInterface $logger = null,
	)
	{
		$container = Container::getInstance();
		$this->service = $service ?? $container->get(ForumCommentsMessageService::class);
		$this->scheduler = $scheduler ?? $container->get(ForumCommentsMessageRetrySchedulerInterface::class);
		$this->lock = $lock ?? $container->get(ForumCommentsMessageRetryLock::class);
		$this->logger = $logger ?? $container->get(LoggerInterface::class);
	}

	public static function execAgent()
	{
		static::master(true);
		$locked = false;
		try
		{
			$connection = static::migrationConnection();
			$locked = $connection->lock(self::MIGRATION_LOCK, 0);
			if (!$locked)
			{
				global $pPERIOD;
				$pPERIOD = 60;

				return static::class . '::execAgent();';
			}

			return static::nativeStep();
		}
		finally
		{
			try
			{
				if ($locked)
				{
					$connection->unlock(self::MIGRATION_LOCK);
				}
			}
			finally
			{
				static::master(false);
			}
		}
	}

	protected static function nativeStep(): string
	{
		// A previous worker may have saved a newer cursor while this process cached the option.
		(new class() extends Option {
			public function refresh(): void
			{
				parent::clearCache('main.stepper.tasks');
			}
		})->refresh();

		return parent::execAgent();
	}

	public function execute(array &$option): bool
	{
		$option += [
			'lastTaskId' => 0, 'currentTaskId' => 0, 'scanState' => [],
			'deferredCount' => 0, 'schedulingFailures' => 0,
		];
		$deadline = $this->now() + self::TIME_BUDGET;
		$rows = null;
		for ($processed = 0; $processed < self::LIMIT && $this->now() < $deadline; $processed++)
		{
			$taskId = (int)$option['currentTaskId'];
			if ($taskId > 0)
			{
				$row = $this->currentPair($taskId);
				if ($row === null)
				{
					$this->advance($option, $taskId);

					continue;
				}
			}
			else
			{
				$rows ??= $this->findPairs((int)$option['lastTaskId']);
				if (!$rows)
				{
					$this->log([
						'lastTaskId' => (int)$option['lastTaskId'],
						'deferredCount' => (int)$option['deferredCount'],
						'schedulingFailures' => (int)$option['schedulingFailures'],
					], 'TASKS_FORUM_COMMENTS_RESTORE_SCAN_FINISHED');

					return self::FINISH_EXECUTION;
				}
				$row = array_shift($rows);
				$taskId = (int)$row['TASK_ID'];
				$option['currentTaskId'] = $taskId;
			}

			$chatId = (int)$row['CHAT_ID'];
			if (isset($option['scanState']['chatId']) && $option['scanState']['chatId'] !== $chatId)
			{
				$option['scanState'] = [];
			}
			$advance = false;
			try
			{
				$this->lock->run($taskId, $chatId, function () use ($taskId, $chatId, &$option, &$advance): void {
					$task = $this->freshTask($taskId, $chatId);
					if ($task === null)
					{
						// Keep the cursor: the linkage may have changed between selecting and locking the pair.
						return;
					}

					$result = $this->service->ensure($task, $option['scanState']);
					$status = $result->getDataByKey('status');
					if ($result->isSuccess() && ($status === 'skipped'
						|| (in_array($status, ['present', 'sent'], true) && (int)$result->getId() > 0)))
					{
						$advance = true;

						return;
					}

					if ($this->scheduler->scheduleLocked($taskId, $chatId, $option['scanState']))
					{
						$option['deferredCount']++;
						$advance = true;
					}
					else
					{
						$option['schedulingFailures']++;
						$this->log(['taskId' => $taskId, 'chatId' => $chatId, 'reasonCode' => 7],
							'TASKS_FORUM_COMMENTS_RESTORE_SCHEDULING_FAILED');
					}
				});
			}
			catch (Throwable)
			{
				$option['schedulingFailures']++;
				$this->log(['taskId' => $taskId, 'chatId' => $chatId, 'reasonCode' => 7],
					'TASKS_FORUM_COMMENTS_RESTORE_SCHEDULING_FAILED');
			}
			if (!$advance)
			{
				return self::CONTINUE_EXECUTION;
			}
			$this->advance($option, $taskId);
		}

		return self::CONTINUE_EXECUTION;
	}

	protected function findPairs(int $lastTaskId): array
	{
		return TaskChatTable::query()
			->setSelect(['TASK_ID', 'CHAT_ID'])
			->registerRuntimeField((new Reference('TASK', TaskTable::class, ['=this.TASK_ID' => 'ref.ID']))
				->configureJoinType('inner'))
			->where('TASK_ID', '>', $lastTaskId)
			->setOrder(['TASK_ID' => 'ASC'])->setLimit(self::LIMIT)->fetchAll()
		;
	}

	protected function currentPair(int $taskId): ?array
	{
		$row = TaskChatTable::getById($taskId)->fetch();
		if (!$row || !TaskRegistry::getInstance()->drop($taskId)->getObject($taskId))
		{
			return null;
		}

		return $row;
	}

	protected function freshTask(int $taskId, int $chatId): ?Entity\Task
	{
		$registry = TaskRegistry::getInstance()->drop($taskId);
		if (!$registry->getObject($taskId)
			|| Container::getInstance()->get(ChatRepository::class)->getByTaskId($taskId)?->getId() !== $chatId)
		{
			return null;
		}

		return new Entity\Task(id: $taskId, chatId: $chatId);
	}

	protected function now(): float
	{
		return microtime(true);
	}

	protected static function migrationConnection(): Connection
	{
		// MySQL before 5.7.5 releases a session's named lock when the session takes another one.
		// Pair and chat locks are taken while the option is processed, so the migration lock owns a separate session.
		$pool = Application::getInstance()->getConnectionPool();

		return $pool->getConnection(self::MIGRATION_CONNECTION)
			?? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, self::MIGRATION_CONNECTION)
		;
	}

	protected static function master(bool $mode): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($mode);
	}

	private function advance(array &$option, int $taskId): void
	{
		$option['lastTaskId'] = $taskId;
		$option['currentTaskId'] = 0;
		$option['scanState'] = [];
	}

	private function log(array $data, string $marker): void
	{
		try
		{
			$this->logger->logWarning($data, $marker);
		}
		catch (Throwable)
		{
		}
	}
}
