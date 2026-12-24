<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\OAuth;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\MysqlCommonConnection;
use Bitrix\Main\DB\PgsqlConnection;

/**
 * The named database lock of the OAuth token of one UID.
 *
 * The statements are issued here and not through Connection::lock(): the base driver answers true
 * without locking anything, and the MySQL driver leaves its master-only scope open when the
 * statement throws. While the lock is held, the pool stays in the master-only mode, so the token
 * is read, written and the lock is released on the same master connection that took it.
 *
 * The lock belongs to the database session, so a process that dies releases it.
 */
class TokenLock
{
	public const RESULT_ACQUIRED = 'acquired';
	public const RESULT_TIMEOUT = 'timeout';
	public const RESULT_UNSUPPORTED = 'unsupported';
	public const RESULT_ERROR = 'error';
	public const RESULT_RELEASED = 'released';
	public const RESULT_RELEASE_FAILED = 'release_failed';

	public const DEFAULT_TIMEOUT_SECONDS = 5;

	/**
	 * The ceiling of any wait: a waiter occupies a worker and a database connection for its
	 * whole length. A service whose holder talks to its provider under the lock asks for a wait
	 * that covers the worst case of that exchange (Helper\OAuth::getTokenLockTimeoutSeconds()),
	 * and the ceiling must leave room for it: the Office 365 hold, by a refresh or by a callback,
	 * is bounded at 60 seconds of the token endpoint, the longest wait asked for today is 65.
	 */
	public const MAX_TIMEOUT_SECONDS = 90;

	private const NAME_PREFIX = 'mail_oauth_token|';
	private const DRIVER_MYSQL = 'mysql';
	private const DRIVER_PGSQL = 'pgsql';

	private readonly Connection $connection;
	private readonly ConnectionPool $pool;
	private ?string $heldKey = null;
	private ?string $lastResultCode = null;

	public function __construct(
		?Connection $connection = null,
		?ConnectionPool $pool = null,
		private readonly ?string $serverIdentity = null,
	)
	{
		$this->connection = $connection ?? Application::getConnection();
		$this->pool = $pool ?? Application::getInstance()->getConnectionPool();
	}

	/**
	 * @param int $timeoutSeconds Bounded by MAX_TIMEOUT_SECONDS; a negative value does not wait.
	 */
	public function acquire(string $uid, int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS): bool
	{
		if ($this->heldKey !== null || $uid === '')
		{
			$this->lastResultCode = self::RESULT_ERROR;

			return false;
		}

		$driver = $this->getDriver();
		if ($driver === null)
		{
			$this->lastResultCode = self::RESULT_UNSUPPORTED;

			return false;
		}

		$timeout = max(0, min($timeoutSeconds, self::MAX_TIMEOUT_SECONDS));
		$resultCode = self::RESULT_ERROR;
		$key = null;
		$this->pool->useMasterOnly(true);
		try
		{
			$key = $this->buildKey($driver, $uid);
			$value = $this->fetchValue(
				$driver === self::DRIVER_MYSQL
					? "SELECT GET_LOCK('{$key}', {$timeout}) as L"
					: "SELECT bx_get_lock({$key}, {$timeout}) as L"
			);
			$resultCode = $this->interpretAcquireValue($driver, $value);
		}
		catch (\Throwable)
		{
			$resultCode = self::RESULT_ERROR;
		}
		finally
		{
			if ($resultCode !== self::RESULT_ACQUIRED)
			{
				$this->pool->useMasterOnly(false);
			}
		}

		$this->lastResultCode = $resultCode;
		if ($resultCode !== self::RESULT_ACQUIRED)
		{
			return false;
		}

		$this->heldKey = $key;

		return true;
	}

	/**
	 * Releases only the lock this instance holds, at most once, and never throws: the outcome is
	 * left in the result code.
	 */
	public function release(): void
	{
		if ($this->heldKey === null)
		{
			return;
		}

		$key = $this->heldKey;
		$this->heldKey = null;
		$released = false;
		try
		{
			if ($this->getDriver() === self::DRIVER_MYSQL)
			{
				$released = (string)$this->fetchValue("SELECT RELEASE_LOCK('{$key}') as L") === '1';
			}
			else
			{
				$released = (string)$this->fetchValue("SELECT bx_release_lock({$key}) as L") === '0';
			}
		}
		catch (\Throwable)
		{
			$released = false;
		}
		finally
		{
			$this->pool->useMasterOnly(false);
		}

		$this->lastResultCode = $released ? self::RESULT_RELEASED : self::RESULT_RELEASE_FAILED;
	}

	public function isAcquired(): bool
	{
		return $this->heldKey !== null;
	}

	/**
	 * One of the RESULT_* codes of the last acquire or release, null before the first call.
	 */
	public function getLastResultCode(): ?string
	{
		return $this->lastResultCode;
	}

	/**
	 * The connection the lock is taken on; reads and writes under the lock go through it.
	 */
	public function getConnection(): Connection
	{
		return $this->connection;
	}

	private function getDriver(): ?string
	{
		if ($this->connection instanceof MysqlCommonConnection)
		{
			return self::DRIVER_MYSQL;
		}

		if ($this->connection instanceof PgsqlConnection)
		{
			return self::DRIVER_PGSQL;
		}

		return null;
	}

	/**
	 * Neither the UID nor the server identity reaches the statement as is: MySQL gets two hashes
	 * within its 64 characters of a name, PostgreSQL gets an integer key the way its driver does.
	 */
	private function buildKey(string $driver, string $uid): string
	{
		$serverIdentity = $this->serverIdentity ?? (string)\CMain::GetServerUniqID();
		$name = self::NAME_PREFIX . $uid;

		if ($driver === self::DRIVER_MYSQL)
		{
			return md5($serverIdentity) . md5($name);
		}

		return (string)crc32($serverIdentity . '|' . $name);
	}

	private function fetchValue(string $sql): mixed
	{
		$row = $this->connection->query($sql)->fetch();

		return is_array($row) ? ($row['L'] ?? null) : null;
	}

	private function interpretAcquireValue(string $driver, mixed $value): string
	{
		if ($value === null)
		{
			return self::RESULT_ERROR;
		}

		$value = (string)$value;
		[$acquired, $timedOut] = $driver === self::DRIVER_MYSQL ? ['1', '0'] : ['0', '1'];

		return match ($value)
		{
			$acquired => self::RESULT_ACQUIRED,
			$timedOut => self::RESULT_TIMEOUT,
			default => self::RESULT_ERROR,
		};
	}
}
