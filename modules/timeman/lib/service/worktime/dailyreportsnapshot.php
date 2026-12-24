<?php

declare(strict_types=1);

namespace Bitrix\Timeman\Service\Worktime;

use Bitrix\Main\Application;
use Bitrix\Main\Type\Date;
use Bitrix\Timeman\Repository\Worktime\WorktimeRepository;

final class DailyReportSnapshot
{
	public static function saveForClosedRecord(int $recordId, bool $updateText = false): bool
	{
		$connection = Application::getConnection();
		$lockName = 'timeman_daily_report_' . $recordId;
		if (!$connection->lock($lockName, 5))
		{
			return false;
		}

		$pool = Application::getInstance()->getConnectionPool();
		// Read the just-written data and snapshots saved by previous lock holders from the primary.
		$pool->useMasterOnly(true);
		try
		{
			$record = (new WorktimeRepository())->findByIdWith($recordId);
			if (!$record || !$record->isClosed())
			{
				return true;
			}

			$userId = (int)$record->get('USER_ID');
			$filter = ['ENTRY_ID' => $recordId, 'USER_ID' => $userId];
			$snapshot = \CTimeManReportDaily::GetList(
				['ID' => 'DESC'],
				$filter,
				false,
				['nTopCount' => 1],
				['ID', 'REPORT'],
			)->Fetch();
			if ($snapshot && !$updateText)
			{
				return true;
			}

			$report = \CTimeManReport::GetList(
				['ID' => 'DESC'],
				$filter + ['REPORT_TYPE' => 'REPORT'],
			)->Fetch();
			$text = trim((string)($report['REPORT'] ?? ''));

			if ($snapshot)
			{
				return !$report || $snapshot['REPORT'] === $text
					|| (bool)\CTimeManReportDaily::Update($snapshot['ID'], ['REPORT' => $text]);
			}

			$startDate = $record->get('DATE_START');
			if ($record->get('RECORDED_START_TIMESTAMP') > 0)
			{
				$start = $record->buildRecordedStartDateTime();
				$startDate = $start ? Date::createFromPhp($start) : $startDate;
			}
			if (!$startDate)
			{
				return false;
			}

			$user = \CTimeManUser::instance($userId);

			return (bool)\CTimeManReportDaily::Add($filter + [
				'ACTIVE' => 'N',
				'REPORT_DATE' => $startDate,
				'REPORT' => $text,
				'EVENTS' => $user->GetEvents($startDate->toString()) ?: [],
				'TASKS' => $user->GetTasks($record->get('TASKS') ?? []) ?? [],
			]);
		}
		finally
		{
			$pool->useMasterOnly(false);
			$connection->unlock($lockName);
		}
	}
}
