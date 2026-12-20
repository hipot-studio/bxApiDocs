<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Messenger;

use Bitrix\Main\Application;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Messenger\Entity\AbstractMessage;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\Storage\VibecodeMessengerMessageTable;

class UserEventQueueCapacityGuard
{
	private const CAPACITY_LIMIT = 350000;
	private const RECONCILE_INTERVAL_SECONDS = 60;
	private const STORAGE_TTL_SECONDS = 86400;
	private const LOCK_WAIT_TIMEOUT_SECONDS = 1;

	private readonly StorageInterface $storage;
	private readonly string $stateKey;
	private readonly string $lockKey;

	public function __construct(
		?StorageInterface $storage = null,
		private readonly QueueId $queueId = QueueId::UserEvent,
		private readonly int $capacity = self::CAPACITY_LIMIT,
		string $namespace = 'user-event',
	) {
		$this->storage = $storage ?? ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
		$this->stateKey = 'vibecodeconnector.' . $namespace . '-capacity';
		$this->lockKey = 'vibecodeconnector:' . $namespace . '-capacity';
	}

	public function trySend(AbstractMessage $message): bool
	{
		if (!$this->acquireLock($this->lockKey, self::LOCK_WAIT_TIMEOUT_SECONDS))
		{
			return false;
		}

		try
		{
			$now = $this->getCurrentTime();
			$state = $this->readState();
			if ($state === null)
			{
				return false;
			}

			if (
				!isset($state['upperBound'], $state['reconciledAt'])
				|| !is_int($state['upperBound'])
				|| !is_int($state['reconciledAt'])
				|| $state['reconciledAt'] <= $now - self::RECONCILE_INTERVAL_SECONDS
			)
			{
				$state['upperBound'] = $this->countQueueRows();
				$state['reconciledAt'] = $now;
			}

			if ($state['upperBound'] >= $this->capacity)
			{
				return false;
			}

			$state['upperBound']++;
			if (!$this->saveState($state))
			{
				return false;
			}

			$this->sendMessage($message);

			return true;
		}
		finally
		{
			$this->releaseLock($this->lockKey);
		}
	}

	protected function acquireLock(string $lockName, int $timeout): bool
	{
		return Application::getConnection()->lock($lockName, $timeout);
	}

	protected function releaseLock(string $lockName): void
	{
		Application::getConnection()->unlock($lockName);
	}

	protected function getCurrentTime(): int
	{
		return time();
	}

	protected function countQueueRows(): int
	{
		return (int)VibecodeMessengerMessageTable::query()
			->where('QUEUE_ID', $this->queueId->value)
			->queryCountTotal()
		;
	}

	protected function sendMessage(AbstractMessage $message): void
	{
		$message->send($this->queueId->value);
	}

	private function readState(): ?array
	{
		try
		{
			$state = $this->storage->get($this->stateKey, []);
		}
		catch (\Throwable)
		{
			return null;
		}

		return is_array($state) ? $state : null;
	}

	private function saveState(array $state): bool
	{
		try
		{
			return $this->storage->set($this->stateKey, $state, self::STORAGE_TTL_SECONDS);
		}
		catch (\Throwable)
		{
			return false;
		}
	}
}
