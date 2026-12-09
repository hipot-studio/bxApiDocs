<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\Model\TestRun\TestRunSavedTable;
use Bitrix\Bizproc\Public\Service\TestRun\SavedRunStorage;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Update\Stepper;
use Bitrix\Main\UserTable;

final class TestRunSavedCleanupAgent extends Stepper
{
	public const RECORD_LIMIT = 100;
	public const RETENTION_DAYS = 30;

	protected static $moduleId = 'bizproc';

	public static function runAgent(): string
	{
		self::bind(0);

		return __METHOD__ . '();';
	}

	public function execute(array &$option): bool
	{
		$walkedRowCount = self::clearExpired($option);
		$checkedUserCount = self::deleteOfDeletedUsers($option);

		return max($walkedRowCount, $checkedUserCount) < self::RECORD_LIMIT
			? self::FINISH_EXECUTION
			: self::CONTINUE_EXECUTION
		;
	}

	private static function clearExpired(array &$option): int
	{
		$cursor = $option['expiredCursor'] ?? null;
		$walkedRowCount = (new SavedRunStorage())->clearExpiredRuns(
			(new DateTime())->add('-' . self::RETENTION_DAYS . ' days'),
			self::RECORD_LIMIT,
			$cursor,
		);
		$option['expiredCursor'] = $cursor;

		return $walkedRowCount;
	}

	/**
	 * The users of the rows are walked by the index on USER_ID, a portion a step, from where the last step stopped.
	 *
	 * @return int the number of the users checked
	 */
	private static function deleteOfDeletedUsers(array &$option): int
	{
		$userIds = array_map('intval', array_column(
			TestRunSavedTable::query()
				->setSelect(['USER_ID'])
				->setDistinct()
				->where('USER_ID', '>', (int)($option['lastUserId'] ?? 0))
				->setOrder(['USER_ID' => 'ASC'])
				->setLimit(self::RECORD_LIMIT)
				->fetchAll(),
			'USER_ID',
		));

		if ($userIds === [])
		{
			return 0;
		}

		$option['lastUserId'] = end($userIds);

		$existingUserIds = array_map('intval', array_column(
			UserTable::query()->setSelect(['ID'])->whereIn('ID', $userIds)->fetchAll(),
			'ID',
		));
		$deletedUserIds = array_diff($userIds, $existingUserIds);
		if ($deletedUserIds !== [])
		{
			TestRunSavedTable::deleteByFilter(['@USER_ID' => array_values($deletedUserIds)]);
		}

		return count($userIds);
	}
}
