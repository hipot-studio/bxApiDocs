<?php

namespace Bitrix\StaffTrack\Internal\Repository;

use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Model\CheckInDailyStatsTable;

class AnnualCheckInCountRepository
{
	private const USERS_PER_PORTION = 500;

	/**
	 * @param int[] $userIds
	 * @return array<int, int>
	 */
	public function countByUsers(array $userIds, Date $from, Date $to): array
	{
		$userIds = array_values(array_unique(array_map('intval', $userIds)));
		if ($userIds === [])
		{
			return [];
		}

		$totals = [];
		foreach (array_chunk($userIds, self::USERS_PER_PORTION) as $portion)
		{
			$rows = CheckInDailyStatsTable::query()
				->registerRuntimeField(new ExpressionField('TOTAL', 'SUM(%s)', ['MANUAL_CNT']))
				->setSelect(['USER_ID', 'TOTAL'])
				->whereIn('USER_ID', $portion)
				->where('LOCAL_DATE', '>=', $from)
				->where('LOCAL_DATE', '<', $to)
				->setGroup(['USER_ID'])
				->exec()
			;

			while ($row = $rows->fetch())
			{
				$totals[(int)$row['USER_ID']] = (int)$row['TOTAL'];
			}
		}

		return $totals;
	}
}
