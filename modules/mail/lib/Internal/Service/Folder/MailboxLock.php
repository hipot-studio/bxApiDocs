<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Folder;

use Bitrix\Mail\Helper\Mailbox;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Application;

/**
 * The sync lock of a mailbox (b_mail_mailbox.SYNC_LOCK) taken for a folder action, the same lease the
 * synchronization takes: while one holds it, the other refuses.
 *
 * The lock is reentrant within the process. Released, it gives the column back the value it had before, the way
 * the hand-over of a mailbox does, so the mark a finished synchronization left there survives.
 */
final class MailboxLock
{
	private const POLL_MICROSECONDS = 200000;

	/** @var array<int, array{acquired: int, previous: int, depth: int}> */
	private static array $held = [];

	public static function acquire(int $mailboxId, int $waitSec = 5): bool
	{
		if (isset(self::$held[$mailboxId]))
		{
			self::$held[$mailboxId]['depth']++;

			return true;
		}

		$waitUntil = microtime(true) + max(0, $waitSec);
		while (true)
		{
			$lease = self::take($mailboxId);
			if ($lease !== null)
			{
				self::$held[$mailboxId] = $lease + ['depth' => 1];

				return true;
			}

			if (microtime(true) >= $waitUntil)
			{
				return false;
			}

			usleep(self::POLL_MICROSECONDS);
		}
	}

	public static function release(int $mailboxId): void
	{
		if (!isset(self::$held[$mailboxId]))
		{
			return;
		}

		if (--self::$held[$mailboxId]['depth'] > 0)
		{
			return;
		}

		$lease = self::$held[$mailboxId];
		unset(self::$held[$mailboxId]);

		Application::getConnection()->queryExecute(sprintf(
			'UPDATE %s SET SYNC_LOCK = %d WHERE ID = %u AND SYNC_LOCK = %d',
			MailboxTable::getTableName(),
			$lease['previous'],
			$mailboxId,
			$lease['acquired'],
		));
	}

	public static function isHeld(int $mailboxId): bool
	{
		return isset(self::$held[$mailboxId]);
	}

	/**
	 * @return array{acquired: int, previous: int}|null
	 */
	private static function take(int $mailboxId): ?array
	{
		$connection = Application::getConnection();
		$timeout = Mailbox::getSyncLockLease();
		$now = time();

		$row = $connection->query(sprintf(
			'SELECT SYNC_LOCK FROM %s WHERE ID = %u',
			MailboxTable::getTableName(),
			$mailboxId,
		))->fetch();

		$previous = (int)($row['SYNC_LOCK'] ?? 0);
		if ($row === false || $now - $previous < $timeout)
		{
			return null;
		}

		$connection->queryExecute(sprintf(
			'UPDATE %s SET SYNC_LOCK = %u WHERE ID = %u AND (SYNC_LOCK IS NULL OR SYNC_LOCK < %d)',
			MailboxTable::getTableName(),
			$now,
			$mailboxId,
			$now - $timeout,
		));

		return $connection->getAffectedRowsCount() > 0
			? ['acquired' => $now, 'previous' => $previous]
			: null;
	}
}
