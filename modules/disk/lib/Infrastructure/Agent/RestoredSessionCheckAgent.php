<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent;

use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Main\Application;

/**
 * Checks the file of a session record brought back after a failed drop without the lock of the row of the file
 * (Bitrix24 task 798628), see {@see \Bitrix\Disk\Document\Models\DocumentSession::restoreAsDropPending()}.
 *
 * The lock is held by a restore or by a deletion of the file. A deletion takes the sessions of the file before the
 * row of the file, in one transaction under that lock, so a record brought back meanwhile may outlive the file. The
 * agent takes the lock itself: once it is given, the transaction which held it has ended, and a deletion coming later
 * takes the lock before the sessions, the record with them. A file gone by then takes its record with it; a file
 * which is there keeps it. The agent asks again while the lock is held, and it carries no key of the record.
 */
final class RestoredSessionCheckAgent
{
	/**
	 * Seconds before the check and between its tries.
	 */
	public const DELAY = 60;

	public static function schedule(int $sessionId, int $objectId): void
	{
		if ($sessionId <= 0 || $objectId <= 0)
		{
			return;
		}

		\CAgent::AddAgent(
			self::getName($sessionId, $objectId),
			'disk',
			'N',
			self::DELAY,
			next_exec: \ConvertTimeStamp(time() + \CTimeZone::GetOffset() + self::DELAY, 'FULL'),
			existError: false,
		);
	}

	public static function getName(int $sessionId, int $objectId): string
	{
		return self::class . "::run({$sessionId}, {$objectId});";
	}

	public static function run(int $sessionId, int $objectId): string
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$hasObject = DocumentSessionTable::lockObjectRow($objectId);
			if ($hasObject === null)
			{
				$connection->rollbackTransaction();

				return self::getName($sessionId, $objectId);
			}
			if (!$hasObject)
			{
				DocumentSessionTable::deleteBatch(['ID' => $sessionId, 'OBJECT_ID' => $objectId]);
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return '';
	}
}
