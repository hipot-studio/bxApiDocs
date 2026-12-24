<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\User;

use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Bitrix\Timeman\V2\Public\Provider\RecordProvider;

final class PortalUserStateProvider implements UserStateProvider
{
	private const WORKING_STATUSES = ['OPENED', 'PAUSED'];

	// The longest list of users the batch read of timeman accepts at once.
	private const WORK_DAY_BATCH_SIZE = 300;

	/** Both vocabularies of the same statuses are accepted: CTimeManUser writes them upper case, the DTO lower. */
	public static function isWorkingStatus(string $status): bool
	{
		return in_array(mb_strtoupper($status), self::WORKING_STATUSES, true);
	}

	/**
	 * Unlike getuseractivity, bots and other technical accounts (IS_REAL_USER=N) are dropped as well: the
	 * node selects acting employees only.
	 */
	public function filterActive(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$rows = UserTable::getList([
			'select' => ['ID'],
			'filter' => [
				'=ACTIVE' => 'Y',
				'=IS_REAL_USER' => 'Y',
				'=ID' => $userIds,
			],
		]);

		$activeUserIds = [];
		while ($row = $rows->fetch())
		{
			$activeUserIds[(int)$row['ID']] = true;
		}

		return array_values(array_filter(
			$userIds,
			static fn (int $userId): bool => isset($activeUserIds[$userId]),
		));
	}

	public function isAbsent(int $userId): bool
	{
		return Loader::includeModule('intranet') && (bool)\CIntranetUtils::IsUserAbsent($userId);
	}

	public function filterWorking(array $userIds): array
	{
		if ($userIds === [] || !$this->canCheckWorkDay())
		{
			return $userIds;
		}

		// Not CBPRuntime::getUserService()->getUserSchedule(): it builds a CTimeManUser and reads the last
		// record of the work day per user, while the provider of timeman answers for the whole list at once.
		$provider = new RecordProvider();
		$at = time();

		$working = [];
		foreach (array_chunk(array_unique($userIds), self::WORK_DAY_BATCH_SIZE) as $chunk)
		{
			foreach ($provider->getCurrentStates($chunk, $at) as $state)
			{
				if (self::isWorkingStatus($state->status))
				{
					$working[(int)$state->userId] = true;
				}
			}
		}

		return array_values(array_filter(
			$userIds,
			static fn (int $userId): bool => isset($working[$userId]),
		));
	}

	/**
	 * Asked once before a batch of {@see self::isAbsent()}: the snapshot of absences intranet keeps for the
	 * whole hit is dropped here, so an absence created earlier in the same hit (an absence node in the body
	 * of a loop) is seen. intranet has no API to reset it; the cache of intranet is cleared by the absence.
	 */
	public function canCheckAbsence(): bool
	{
		if (!Loader::includeModule('intranet'))
		{
			return false;
		}

		$GLOBALS['CACHE_ABSENCE'] = null;

		return true;
	}

	public function canCheckWorkDay(): bool
	{
		return Loader::includeModule('timeman');
	}
}
