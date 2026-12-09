<?php

namespace Bitrix\Tasks\Integration\Recyclebin;

use Bitrix\Main\ObjectException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Internals\TaskTable;

/**
 * A task number is not reserved: moving a task to the recycle bin deletes its row from b_tasks, and the auto
 * increment can hand the very same number to a new task. Tells whether the number a recycle bin record points at
 * now belongs to another task, so that the purge and the restore leave that task alone.
 */
final class TaskIdCollision
{
	/**
	 * @param array|null $snapshot task fields kept in the recycle bin record
	 */
	public static function detected(int $taskId, ?array $snapshot): bool
	{
		$liveTask = TaskTable::getByPrimary(
			$taskId,
			[
				'select' => ['ID', 'GUID', 'TITLE', 'CREATED_DATE', 'CREATED_BY'],
			],
		)->fetch();

		if (!$liveTask)
		{
			return false;
		}

		// an interrupted restore leaves a row of its own: it must never be taken for someone else's task
		if (self::isRestorationStub($liveTask))
		{
			return false;
		}

		$snapshotGuid = self::asString($snapshot['GUID'] ?? null);
		if ($snapshotGuid !== '')
		{
			return $snapshotGuid !== self::asString($liveTask['GUID']);
		}

		return !self::sharesOrigin($liveTask, $snapshot);
	}

	/**
	 * insert() writes (ID, SITE_ID) first and fills the rest afterwards, so a restore broken in between leaves
	 * a row with no fields of its own.
	 */
	private static function isRestorationStub(array $liveTask): bool
	{
		return self::asString($liveTask['GUID']) === ''
			&& self::asString($liveTask['TITLE']) === ''
			&& self::asTimestamp($liveTask['CREATED_DATE']) === null
			&& (int)$liveTask['CREATED_BY'] === 0;
	}

	/**
	 * Fallback for snapshots of tasks created before the GUID became mandatory: an empty snapshot GUID matches
	 * the empty GUID of any such task, so the origin of the row is compared instead.
	 */
	private static function sharesOrigin(array $liveTask, ?array $snapshot): bool
	{
		if ($snapshot === null)
		{
			return false;
		}

		return self::asTimestamp($snapshot['CREATED_DATE'] ?? null) === self::asTimestamp($liveTask['CREATED_DATE'])
			&& (int)($snapshot['CREATED_BY'] ?? 0) === (int)$liveTask['CREATED_BY']
			&& self::asString($snapshot['TITLE'] ?? null) === self::asString($liveTask['TITLE']);
	}

	private static function asString(mixed $value): string
	{
		return is_string($value) ? trim($value) : '';
	}

	/**
	 * The snapshot is taken under one user and the check runs under another, so dates are compared as absolute
	 * moments; a legacy snapshot keeps the date as a GMT timestamp.
	 */
	private static function asTimestamp(mixed $value): ?int
	{
		if ($value instanceof DateTime)
		{
			return $value->getTimestamp();
		}

		if (is_numeric($value))
		{
			return (int)$value;
		}

		if (is_string($value) && $value !== '')
		{
			try
			{
				return (new DateTime($value))->getTimestamp();
			}
			catch (ObjectException)
			{
				return null;
			}
		}

		return null;
	}
}
