<?php

namespace Bitrix\StaffTrack\Integration\Timeman;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\StaffTrack\Internal\Service\CheckIn\CheckInBacklogService;
use Bitrix\StaffTrackMobile\Public\Features\CheckInFeature;
use Bitrix\Timeman\Model\Schedule\ScheduleTable;
use Bitrix\Timeman\Model\Worktime\Record\WorktimeRecordTable;

class WorkDayService
{
	/**
	 * The path runs in the hit that starts the work day, after its answer, so it takes one day of the
	 * stale tail and leaves the rest to the agent, for which such work is the normal one.
	 */
	private const AGGREGATED_DAYS_PER_START = 1;

	private ?\CTimeManUser $timeManUser = null;

	/**
	 * @return void
	 * @throws LoaderException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function handleWorkDayAfterShiftStart(): void
	{
		if (!$this->isAvailable())
		{
			return;
		}

		$timeManUser = \CTimeManUser::instance();
		$this->timeManUser = $timeManUser;

		if (!$timeManUser->isDayOpen())
		{
			$timeManUser->openDay(false, '', [
				'DEVICE' => ScheduleTable::ALLOWED_DEVICES_MOBILE,
			]);
		}
	}

	/**
	 * @return bool
	 * @throws LoaderException
	 */
	public function isDayOpened(): bool
	{
		if (!$this->isAvailable())
		{
			return false;
		}

		$timeManUser = $this->timeManUser ??= \CTimeManUser::instance();

		return $timeManUser->isDayOpenedToday();
	}

	/**
	 * @return bool
	 * @throws LoaderException
	 */
	public function isDayExpired(): bool
	{
		if (!$this->isAvailable())
		{
			return false;
		}

		$timeManUser = $this->timeManUser ??= \CTimeManUser::instance();

		return $timeManUser->isDayOpen() && $timeManUser->isDayExpired();
	}

	/**
	 * @return bool
	 * @throws \Bitrix\Main\LoaderException
	 */
	public function isAvailable(): bool
	{
		return Loader::includeModule('timeman');
	}

	/**
	 * @param mixed $params
	 * @return void
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\LoaderException
	 * @throws \Bitrix\Main\ObjectException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public static function onAfterTmDayStart(mixed $params): void
	{
		if (!isset($params['DATE_START'], $params['START_OFFSET'], $params['USER_ID'], $params['ID']))
		{
			return;
		}

		if (!Loader::includeModule('stafftrackmobile') || !(new CheckInFeature())->isEnabled())
		{
			return;
		}

		$userId = (int)$params['USER_ID'];
		$recordId = (int)$params['ID'];

		// Behind the answer rather than inside it. The fold of one day is a single read and rewrite that no
		// limit cuts - REQUEST_TIME_LIMIT bounds the loop of chunks, and a day below REQUEST_MAX_DAY_ROWS
		// never enters that loop - while a day of an employee who keeps the app open is thousands of points.
		// The start of a work day is a request somebody is waiting on, so the fold is paid after they have
		// their answer, as the expensive half of the address queue already is.
		Application::getInstance()->addBackgroundJob(
			static fn() => (new self())->aggregatePreviousDayCheckIns($userId, $recordId),
		);
	}

	/**
	 * A push for the employee whose stale tail has piled up - days spent without opening a work day. What
	 * is due for aggregation and how much of it goes in one call is decided by CheckInBacklogService
	 * alone; the earlier work day record only tells that the employee has worked before, it no longer
	 * bounds the aggregation.
	 *
	 * One day per call, and that day is bounded by the limit of a hit rather than by the limit of an agent
	 * run: what the push does not reach is taken by the agent. Called from a background job of the hit, so
	 * the limit is measured against a worker of the portal and not against the wait of a person.
	 *
	 * @param int $userId
	 * @return void
	 */
	protected function aggregatePreviousDayCheckIns(int $userId, int $currentRecordId): void
	{
		if (!Loader::includeModule('timeman'))
		{
			return;
		}

		if (!$this->hasEarlierClosedWorkDay($userId, $currentRecordId))
		{
			return;
		}

		$this->getCheckInBacklogService()->aggregateUserStaleCheckIns(
			$userId,
			time(),
			self::AGGREGATED_DAYS_PER_START,
			CheckInBacklogService::REQUEST_TIME_LIMIT,
		);
	}

	protected function hasEarlierClosedWorkDay(int $userId, int $currentRecordId): bool
	{
		$previousRecord = WorktimeRecordTable::query()
			->setSelect(['ID'])
			->where('USER_ID', $userId)
			->where('ID', '<', $currentRecordId)
			->where('RECORDED_STOP_TIMESTAMP', '>', 0)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->exec()
			->fetch();

		return (bool)$previousRecord;
	}

	protected function getCheckInBacklogService(): CheckInBacklogService
	{
		return new CheckInBacklogService();
	}
}
