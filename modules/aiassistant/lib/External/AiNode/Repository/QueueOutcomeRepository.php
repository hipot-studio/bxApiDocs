<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Repository;

use Bitrix\AiAssistant\External\AiNode\Enum\QueueOutcomeClaim;
use Bitrix\AiAssistant\External\AiNode\Enum\QueueOutcomeKind;
use Bitrix\Main\Application;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\DB\Connection;
use Closure;
use RuntimeException;

/**
 * The first recorded outcome of an AI node request wins: repeated or late callbacks of the same
 * request are recognised as duplicates, and an activity can pick up an error that came before it
 * subscribed. A redelivery of the recorded outcome whose events were not dispatched dispatches them
 * again; a dispatch lease keeps parallel redeliveries from doing it twice.
 */
class QueueOutcomeRepository
{
	// Covers the queue redelivery window.
	public const RETENTION = 259200;
	// Not shorter than the queue delivery attempt timeout.
	public const DISPATCH_LEASE = 120;

	private const LOCK_TIMEOUT = 5;
	private const STORAGE_KEY_PREFIX = 'aiassistant.node.queue_outcome.';

	private StorageInterface|Closure $storage;
	private ?Connection $connection;
	private Closure $clock;

	public function __construct(StorageInterface|Closure $storage, ?Connection $connection = null, ?Closure $clock = null)
	{
		$this->storage = $storage;
		$this->connection = $connection;
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Dispatch: the outcome is recorded now, or a redelivery of the same outcome finds its events not
	 * dispatched and no dispatch in progress. Dispatching: the same outcome is being dispatched under
	 * an active lease. Duplicate: the request has another outcome or its events are dispatched.
	 *
	 * @throws RuntimeException When the lock cannot be taken or the record cannot be saved.
	 */
	public function claim(string $requestId, QueueOutcomeKind $kind, array $errorPayload = []): QueueOutcomeClaim
	{
		return $this->withLock($requestId, function () use ($requestId, $kind, $errorPayload): QueueOutcomeClaim {
			$now = ($this->clock)();
			$record = $this->getRecord($requestId);
			if ($record === null)
			{
				$record = ['kind' => $kind->value, 'claimedAt' => $now, 'dispatched' => false];
				if ($kind === QueueOutcomeKind::Error)
				{
					$record['payload'] = $errorPayload;
				}
			}
			elseif (!$this->isAwaitingDispatch($record, $kind))
			{
				return QueueOutcomeClaim::Duplicate;
			}
			elseif ((int)($record['dispatchingUntil'] ?? 0) > $now)
			{
				return QueueOutcomeClaim::Dispatching;
			}

			$record['dispatchingUntil'] = $now + self::DISPATCH_LEASE;
			$this->saveRecord($requestId, $record, $now);

			return QueueOutcomeClaim::Dispatch;
		});
	}

	/**
	 * @throws RuntimeException When the lock cannot be taken or the record cannot be saved.
	 */
	public function markDispatched(string $requestId): void
	{
		$this->updateRecord($requestId, static function (array $record): array {
			$record['dispatched'] = true;
			unset($record['dispatchingUntil']);

			return $record;
		});
	}

	/**
	 * Ends a failed dispatch, so a redelivery does not wait for the lease to expire.
	 *
	 * @throws RuntimeException When the lock cannot be taken or the record cannot be saved.
	 */
	public function cancelDispatch(string $requestId): void
	{
		$this->updateRecord($requestId, static function (array $record): array {
			unset($record['dispatchingUntil']);

			return $record;
		});
	}

	public function findError(string $requestId): ?array
	{
		$record = $this->getRecord($requestId);
		if (($record['kind'] ?? null) !== QueueOutcomeKind::Error->value)
		{
			return null;
		}

		return is_array($record['payload'] ?? null) ? $record['payload'] : [];
	}

	private function withLock(string $requestId, Closure $callback): mixed
	{
		$lockName = self::STORAGE_KEY_PREFIX . hash('sha256', $requestId);
		$connection = $this->getConnection();
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			throw new RuntimeException('Queue outcome record is busy.');
		}

		try
		{
			return $callback();
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private function isAwaitingDispatch(array $record, QueueOutcomeKind $kind): bool
	{
		// A record without the flag counts as dispatched.
		return ($record['kind'] ?? null) === $kind->value
			&& ($record['dispatched'] ?? true) === false;
	}

	private function updateRecord(string $requestId, Closure $change): void
	{
		$this->withLock($requestId, function () use ($requestId, $change): void {
			$record = $this->getRecord($requestId);
			if ($record !== null)
			{
				$this->saveRecord($requestId, $change($record), ($this->clock)());
			}
		});
	}

	private function saveRecord(string $requestId, array $record, int $now): void
	{
		$ttl = max(1, (int)($record['claimedAt'] ?? $now) + self::RETENTION - $now);
		if (!$this->getStorage()->set($this->storageKey($requestId), $record, $ttl))
		{
			throw new RuntimeException('Queue outcome record could not be saved.');
		}
	}

	private function getRecord(string $requestId): ?array
	{
		$record = $this->getStorage()->get($this->storageKey($requestId));

		return is_array($record) ? $record : null;
	}

	private function storageKey(string $requestId): string
	{
		return self::STORAGE_KEY_PREFIX . $requestId;
	}

	private function getConnection(): Connection
	{
		return $this->connection ??= Application::getConnection();
	}

	private function getStorage(): StorageInterface
	{
		return $this->storage instanceof Closure
			? $this->storage = ($this->storage)()
			: $this->storage;
	}
}
