<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\WorkdayStart;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;

/**
 * A named database lock of the start of the user's work day. The auto start holds it while it checks its target and
 * starts the day, every start of the day holds it from its check to the write of the day, so parallel starts from
 * several tabs, browsers, computers or devices start the day once. The lock belongs to the database, so it holds
 * between the nodes a portal runs on.
 *
 * The lock is taken on a connection of its own: in MySQL 5.6 a new GET_LOCK of a session releases the lock the
 * session held before, so the lock must not share the session of the code it runs around. In PostgreSQL the lock
 * is a session advisory lock (bx_get_lock) and is released explicitly as well.
 *
 * A hit holding the lock of the user takes it again without the database, as the start inside the auto start does,
 * and the lock is released with the last release of the hit: in MySQL 5.6 a repeated GET_LOCK of the same name does
 * not nest, so the inner release would free the lock of the outer holder.
 */
class AutoStartLock
{
	private const CONNECTION_NAME = 'timeman_auto_start_lock';
	private const NAME_PREFIX = 'timeman.autostart.';

	/** @var array<int, int> the user id => how many times the hit holds the lock of the user */
	private static array $holds = [];

	/**
	 * @param int $timeoutSeconds how long to wait for another hit to release the lock, no waiting by default
	 * @return bool false when another hit holds the lock of the user
	 */
	public function acquire(int $userId, int $timeoutSeconds = 0): bool
	{
		if (isset(self::$holds[$userId]))
		{
			self::$holds[$userId]++;

			return true;
		}

		if (!$this->connection()->lock($this->getName($userId), max(0, $timeoutSeconds)))
		{
			return false;
		}

		self::$holds[$userId] = 1;

		return true;
	}

	public function release(int $userId): void
	{
		if (!isset(self::$holds[$userId]))
		{
			return;
		}

		self::$holds[$userId]--;
		if (self::$holds[$userId] > 0)
		{
			return;
		}

		unset(self::$holds[$userId]);
		$this->connection()->unlock($this->getName($userId));
	}

	private function connection(): Connection
	{
		$pool = Application::getInstance()->getConnectionPool();
		/** @var Connection $connection */
		$connection = $pool->getConnection(self::CONNECTION_NAME)
			?? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, self::CONNECTION_NAME)
		;

		return $connection;
	}

	private function getName(int $userId): string
	{
		return self::NAME_PREFIX . $userId;
	}
}
