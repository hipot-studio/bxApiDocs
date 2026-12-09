<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Agent;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Integration\Im\Chat;
use Bitrix\Tasks\V2\Internal\Integration\Im\ChatAvatar;
use Bitrix\Tasks\V2\Internal\LoggerInterface;
use Bitrix\Tasks\V2\Internal\Model\TaskChatTable;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\TaskStatusMapper;
use Bitrix\Tasks\V2\Internal\Service\Task\TaskChatAvatarLock;
use Bitrix\Tasks\V2\Internal\Service\Task\TaskChatAvatarRetrySchedulerInterface;
use RuntimeException;
use Throwable;

class RetryTaskChatAvatar implements TaskChatAvatarRetrySchedulerInterface
{
	private const MAX_ATTEMPTS = 3;
	private const RETRY_INTERVAL = 60;
	private const FAILURE_MARKER = 'TASKS_CHAT_AVATAR_RETRY_FAILED';

	public function scheduleRetry(int $taskId, int $chatId): bool
	{
		return static::schedule($taskId, $chatId);
	}

	public static function schedule(int $taskId, int $chatId): bool
	{
		if ($taskId <= 0 || $chatId <= 0)
		{
			return false;
		}
		if (!static::isFeatureEnabled())
		{
			return false;
		}

		static::useMasterOnly(true);
		try
		{
			$connection = static::getConnection();
			$lockName = TaskChatAvatarLock::name($taskId);
			if (!$connection->lock($lockName, 5))
			{
				return false;
			}

			try
			{
				if (!static::isFeatureEnabled())
				{
					return false;
				}
				$hasCurrentAttempt = false;
				$currentPrefix = self::agentPrefix($taskId, $chatId);
				foreach (static::getScheduledAttempts($taskId) as $agentId => $agentName)
				{
					if (!$hasCurrentAttempt && str_starts_with($agentName, $currentPrefix))
					{
						$hasCurrentAttempt = true;
						continue;
					}

					if (!static::deleteAgentById($agentId))
					{
						return false;
					}
				}

				return $hasCurrentAttempt || static::addAgent(self::agentName($taskId, $chatId, 1));
			}
			finally
			{
				$connection->unlock($lockName);
			}
		}
		finally
		{
			static::useMasterOnly(false);
		}
	}

	public static function execute(int $taskId, int $chatId, int $attempt = 1): string
	{
		if ($taskId <= 0 || $chatId <= 0 || $attempt < 1 || $attempt > self::MAX_ATTEMPTS)
		{
			return '';
		}

		$nextName = self::agentName($taskId, $chatId, $attempt);
		$operationRolledBack = false;
		try
		{
			$acquired = static::getTaskLock()->run(
				$taskId,
				0,
				static function (bool $taskExists) use ($taskId, $chatId, $attempt, &$nextName): void {
					if (!$taskExists || !static::isFeatureEnabled() || static::getCurrentChatId($taskId) !== $chatId)
					{
						$nextName = '';

						return;
					}

					$taskData = static::getCurrentTaskData($taskId);
					if ($taskData === null)
					{
						$nextName = '';

						return;
					}

					$task = new Task(
						id: $taskId,
						chatId: $chatId,
						deadlineTs: $taskData['DEADLINE']?->getTimestamp(),
						status: (new TaskStatusMapper())->mapToEnum((int)$taskData['STATUS']),
					);
					$result = static::getChat()->updateChatAvatar($task, (new ChatAvatar())->getTypeByTask($task));
					if ($result->isSuccess() || !static::isFeatureEnabled())
					{
						$nextName = '';

						return;
					}

					$errors = [];
					foreach ($result->getErrors() as $error)
					{
						$errors[] = ['code' => $error->getCode(), 'message' => $error->getMessage()];
					}
					static::logFailure($taskId, $chatId, $attempt, $errors);
					$nextName = self::nextAgentName($taskId, $chatId, $attempt);
				},
				static function () use ($taskId, $chatId, $attempt, &$nextName): void {
					if ($nextName === '' && !static::deleteCurrentAgent($taskId, $chatId, $attempt))
					{
						throw new RuntimeException('Could not delete current task chat avatar retry agent');
					}
				},
				static function () use ($taskId, $chatId, $attempt, &$operationRolledBack): void {
					try
					{
						if ($attempt === self::MAX_ATTEMPTS && !static::deleteCurrentAgent($taskId, $chatId, $attempt))
						{
							throw new RuntimeException('Could not delete current task chat avatar retry agent');
						}

						$operationRolledBack = true;
					}
					catch (Throwable $exception)
					{
						static::logFailure($taskId, $chatId, $attempt, [
							['code' => $exception->getCode(), 'message' => $exception->getMessage()],
						]);
					}
				},
			);

			return $acquired ? $nextName : self::agentName($taskId, $chatId, $attempt);
		}
		catch (Throwable $exception)
		{
			static::logFailure($taskId, $chatId, $attempt, [
				['code' => $exception->getCode(), 'message' => $exception->getMessage()],
			]);

			return $operationRolledBack
				? self::nextAgentName($taskId, $chatId, $attempt)
				: self::agentName($taskId, $chatId, $attempt);
		}
	}

	protected static function getTaskLock(): TaskChatAvatarLock
	{
		return new TaskChatAvatarLock();
	}

	protected static function isFeatureEnabled(): bool
	{
		return (new ChatAvatar())->isEnabled();
	}

	protected static function getConnection(): Connection
	{
		return Application::getConnection();
	}

	protected static function useMasterOnly(bool $masterOnly): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($masterOnly);
	}

	private static function getScheduledAttempts(int $taskId): array
	{
		$prefix = self::taskAgentPrefix($taskId);
		$attempts = [];
		foreach (static::getAgentRows($taskId) as $agentId => $name)
		{
			if (preg_match('/^' . preg_quote($prefix, '/') . '[1-9][0-9]*, [1-3]\);$/D', $name))
			{
				$attempts[$agentId] = $name;
			}
		}

		return $attempts;
	}

	protected static function getAgentRows(int $taskId): array
	{
		$prefix = self::taskAgentPrefix($taskId);
		$agents = \CAgent::GetList(
			['ID' => 'ASC'],
			['MODULE_ID' => 'tasks', 'NAME' => $prefix . '%', 'USER_ID' => 0],
		);
		$rows = [];
		while ($agent = $agents->Fetch())
		{
			$rows[(int)$agent['ID']] = (string)$agent['NAME'];
		}

		return $rows;
	}

	protected static function deleteCurrentAgent(int $taskId, int $chatId, int $attempt): bool
	{
		$agentId = static::getCurrentAgentId(self::agentName($taskId, $chatId, $attempt));

		return $agentId === null || static::deleteAgentById($agentId);
	}

	protected static function getCurrentAgentId(string $agentName): ?int
	{
		$agents = \CAgent::GetList(
			['ID' => 'ASC'],
			['MODULE_ID' => 'tasks', '=NAME' => $agentName, 'USER_ID' => 0],
		);
		while ($agent = $agents->Fetch())
		{
			if ($agent['RUNNING'] === 'Y')
			{
				return (int)$agent['ID'];
			}
		}

		return null;
	}

	protected static function deleteAgentById(int $agentId): bool
	{
		return \CAgent::Delete($agentId);
	}

	protected static function addAgent(string $agentName): bool
	{
		return (bool)\CAgent::AddAgent($agentName, 'tasks', 'N', self::RETRY_INTERVAL);
	}

	protected static function getCurrentChatId(int $taskId): ?int
	{
		$chat = TaskChatTable::getRow([
			'select' => ['CHAT_ID'],
			'filter' => ['=TASK_ID' => $taskId],
		]);

		return $chat ? (int)$chat['CHAT_ID'] : null;
	}

	protected static function getCurrentTaskData(int $taskId): ?array
	{
		return TaskTable::getRow([
			'select' => ['STATUS', 'DEADLINE'],
			'filter' => ['=ID' => $taskId],
		]) ?: null;
	}

	protected static function getChat(): Chat
	{
		return new Chat();
	}

	protected static function getLogger(): LoggerInterface
	{
		return Container::getInstance()->getLogger();
	}

	private static function logFailure(int $taskId, int $chatId, int $attempt, array $errors): void
	{
		try
		{
			static::getLogger()->logWarning(
				['taskId' => $taskId, 'chatId' => $chatId, 'attempt' => $attempt, 'errors' => $errors],
				self::FAILURE_MARKER,
			);
		}
		catch (Throwable)
		{
		}
	}

	private static function agentPrefix(int $taskId, int $chatId): string
	{
		return self::taskAgentPrefix($taskId) . "{$chatId},";
	}

	private static function taskAgentPrefix(int $taskId): string
	{
		return self::class . "::execute({$taskId},";
	}

	private static function agentName(int $taskId, int $chatId, int $attempt): string
	{
		return self::agentPrefix($taskId, $chatId) . " {$attempt});";
	}

	private static function nextAgentName(int $taskId, int $chatId, int $attempt): string
	{
		return $attempt < self::MAX_ATTEMPTS ? self::agentName($taskId, $chatId, $attempt + 1) : '';
	}
}
