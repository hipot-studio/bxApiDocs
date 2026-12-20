<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Sync;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Event;

/**
 * Server-side retention boundary for b_im_log.
 *
 * log_incomplete_before is the timestamp up to which (inclusive) log rows are
 * not guaranteed to survive. It is read with a narrow query straight from the
 * primary: Option::get keeps the module's values in a per-process static
 * cache, and both SyncService::getChangesFromDate()'s final read and the
 * read-compare-write in raiseTo() need to see a value a concurrent writer
 * just published. The clock half of the state is PHP's (time()), the same
 * clock b_im_log.DATE_CREATE is stamped with. It only ever moves forward:
 * raiseTo() takes max(old, candidate), and every writer holds LOCK_NAME while
 * doing so, or a "read - compare - write" race could move it backwards.
 */
class LogBoundary
{
	public const LOCK_NAME = 'im_log_cleanup';
	public const OPTION_NAME = 'log_incomplete_before';
	public const PAUSED_OPTION_NAME = 'sync_logger_paused';

	private const MODULE_ID = 'im';
	private const ENABLE_OPTION_NAME = 'sync_logger_enable';

	// The lock must outlive one LogCleanupAgent pass: its time budget
	// (LogCleanupAgent::DEFAULT_TIME_BUDGET, 20 s) plus one portion delete.
	private const LOCK_TIMEOUT = 60;

	/**
	 * Reads the boundary from the primary.
	 *
	 * @return array{boundary: ?int, dbNow: int, resumePending: bool, loggerEnabled: bool}
	 * @throws LogBoundaryException
	 */
	public static function readFromPrimary(): array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			$connection = Application::getConnection();
			$helper = $connection->getSqlHelper();

			try
			{
				$rows = $connection->query(
					'SELECT NAME, VALUE FROM b_option'
					. ' WHERE MODULE_ID = \'' . $helper->forSql(self::MODULE_ID) . '\''
					. ' AND NAME IN ('
					. '\'' . $helper->forSql(self::OPTION_NAME) . '\', '
					. '\'' . $helper->forSql(self::PAUSED_OPTION_NAME) . '\', '
					. '\'' . $helper->forSql(self::ENABLE_OPTION_NAME) . '\')'
					. ' AND SITE_ID IS NULL',
				);

				$boundaryValue = false;
				$resumePending = false;
				$loggerEnabled = true;
				while ($row = $rows->fetch())
				{
					if ($row['NAME'] === self::OPTION_NAME)
					{
						$boundaryValue = $row['VALUE'];
					}
					elseif ($row['NAME'] === self::PAUSED_OPTION_NAME)
					{
						$resumePending = $row['VALUE'] === 'Y';
					}
					elseif ($row['NAME'] === self::ENABLE_OPTION_NAME)
					{
						$loggerEnabled = $row['VALUE'] === 'Y';
					}
				}
			}
			catch (SqlQueryException $exception)
			{
				// Wrapped so the controller can tell this apart from other errors and
				// answer LOG_BOUNDARY_UNAVAILABLE instead of a generic error code.
				throw new LogBoundaryException('Cannot read the log boundary: query failed', 0, '', 0, $exception);
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return static::parseRow($boundaryValue) + [
			'resumePending' => $resumePending,
			'loggerEnabled' => $loggerEnabled,
		];
	}

	/**
	 * Raises the boundary to at least $timestamp. Never decreases it.
	 *
	 * Caller must hold LOCK_NAME.
	 *
	 * @throws LogBoundaryException
	 */
	public static function raiseTo(int $timestamp): void
	{
		$state = self::readFromPrimary();

		if ($state['boundary'] !== null && $state['boundary'] >= $timestamp)
		{
			return;
		}

		Option::set(self::MODULE_ID, self::OPTION_NAME, (string)$timestamp);
	}

	/**
	 * Acquires LOCK_NAME and raises the boundary to now().
	 *
	 * @throws LogBoundaryException
	 */
	public static function raiseToNow(): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			$connection = Application::getConnection();

			if (!$connection->lock(self::LOCK_NAME, self::LOCK_TIMEOUT))
			{
				throw new LogBoundaryException('Cannot acquire the log cleanup lock to raise the boundary');
			}

			try
			{
				self::raiseTo(time());
			}
			finally
			{
				$connection->unlock(self::LOCK_NAME);
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public static function isResumePending(): bool
	{
		$state = self::readFromPrimary();

		return $state['loggerEnabled'] && $state['resumePending'];
	}

	private static function isLoggerEnabledOnConnection(Connection $connection): bool
	{
		$helper = $connection->getSqlHelper();

		try
		{
			$row = $connection->query(
				'SELECT VALUE FROM b_option'
				. ' WHERE MODULE_ID = \'' . $helper->forSql(self::MODULE_ID) . '\''
				. ' AND NAME = \'' . $helper->forSql(self::ENABLE_OPTION_NAME) . '\''
				. ' AND SITE_ID IS NULL',
			)->fetch();
		}
		catch (SqlQueryException $exception)
		{
			throw new LogBoundaryException('Cannot read the sync logger enable option', 0, '', 0, $exception);
		}

		return $row === false || $row['VALUE'] === 'Y';
	}

	private static function isPausedOnConnection(Connection $connection): bool
	{
		$helper = $connection->getSqlHelper();

		try
		{
			$row = $connection->query(
				'SELECT VALUE FROM b_option'
				. ' WHERE MODULE_ID = \'' . $helper->forSql(self::MODULE_ID) . '\''
				. ' AND NAME = \'' . $helper->forSql(self::PAUSED_OPTION_NAME) . '\''
				. ' AND SITE_ID IS NULL',
			)->fetch();
		}
		catch (SqlQueryException $exception)
		{
			throw new LogBoundaryException('Cannot read the sync logger pause marker', 0, '', 0, $exception);
		}

		return $row !== false && $row['VALUE'] === 'Y';
	}

	public static function recoverPendingResume(): void
	{
		if (self::isResumePending())
		{
			self::applySyncLoggerOptionState();
		}
	}

	/**
	 * OnAfterSetOption_sync_logger_enable handler.
	 *
	 * main:OnAfterSetOption_<name> fires for that option name regardless of
	 * which module or site wrote it, so the event's "value" parameter cannot
	 * be trusted: rereading the option from primary makes the handler a no-op
	 * for anyone else's option of the same name.
	 *
	 * The journal only pauses/resumes through this option, never through a
	 * direct b_option edit or Option::delete - those are excluded by the
	 * operational contract, not handled here.
	 *
	 * The marker check, the raise, and the marker removal all run under
	 * LOCK_NAME so a concurrent enable/disable pair cannot interleave and
	 * leave the marker cleared without the boundary actually raised.
	 *
	 * A raise failure is not swallowed: the paused marker stays set, so
	 * the next enable attempt or agent run retries the raise instead of leaving
	 * a gap uncovered.
	 *
	 * @throws LogBoundaryException
	 */
	public static function onSyncLoggerOptionChanged(Event $event): void
	{
		self::applySyncLoggerOptionState();
	}

	private static function applySyncLoggerOptionState(): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			$connection = Application::getConnection();

			if (!$connection->lock(self::LOCK_NAME, self::LOCK_TIMEOUT))
			{
				throw new LogBoundaryException('Cannot acquire the log cleanup lock to handle the sync logger option change');
			}

			try
			{
				if (!self::isLoggerEnabledOnConnection($connection))
				{
					Option::set(self::MODULE_ID, self::PAUSED_OPTION_NAME, 'Y');

					return;
				}

				if (self::isPausedOnConnection($connection))
				{
					self::raiseTo(time());
					Option::delete(self::MODULE_ID, ['name' => self::PAUSED_OPTION_NAME]);
				}
			}
			finally
			{
				$connection->unlock(self::LOCK_NAME);
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * @param string|false|null $value b_option.VALUE, or false when no row matched.
	 * @return array{boundary: ?int, dbNow: int}
	 * @throws LogBoundaryException
	 */
	protected static function parseRow(string|false|null $value): array
	{
		if ($value === false)
		{
			// No row in b_option: the boundary was never published, no gap for anyone.
			return ['boundary' => null, 'dbNow' => time()];
		}

		$boundary = filter_var($value, FILTER_VALIDATE_INT);
		if ($boundary === false || $boundary <= 0)
		{
			// A stored but unreadable value is an unknown state, never "no gap".
			throw new LogBoundaryException('The log boundary value is unreadable');
		}

		return ['boundary' => $boundary, 'dbNow' => time()];
	}
}
