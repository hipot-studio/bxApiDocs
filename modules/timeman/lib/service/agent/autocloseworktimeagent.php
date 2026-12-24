<?php
namespace Bitrix\Timeman\Service\Agent;

use Bitrix\Main\Localization\Loc;
use Bitrix\Timeman\Form\Worktime\WorktimeRecordForm;
use Bitrix\Timeman\Helper\TimeHelper;
use Bitrix\Timeman\Integration\StaffTrack\CheckIn;
use Bitrix\Timeman\Repository\Worktime\WorktimeRepository;
use Bitrix\Timeman\Service\DependencyManager;
use Bitrix\Timeman\Service\Worktime\WorktimeService;

Loc::loadMessages(__FILE__);

class AutoCloseWorktimeAgent
{
	/** @var WorktimeRepository */
	private $worktimeRepository;
	private $worktimeService;

	public function __construct(WorktimeRepository $worktimeRepository, WorktimeService $worktimeService)
	{
		$this->worktimeRepository = $worktimeRepository;
		$this->worktimeService = $worktimeService;
	}

	public static function runCloseRecord($recordId)
	{
		return DependencyManager::getInstance()
			->getAutoCloseWorktimeAgent()
			->closeRecord($recordId);
	}

	public static function runPlannedCloseRecord(int $recordId): string
	{
		return DependencyManager::getInstance()
			->getAutoCloseWorktimeAgent()
			->closeRecord($recordId, true);
	}

	public function closeRecord($recordId, bool $hasPlan = false)
	{
		$record = $this->worktimeRepository->findByIdWith($recordId, ['SCHEDULE', 'SHIFT']);
		$schedule = $record?->obtainSchedule();
		if (!$record || $record->getRecordedStopTimestamp() > 0 || !$schedule?->isAutoClosing())
		{
			return '';
		}

		$checkInStartEnabled = CheckIn::isCheckInStartEnabled();
		$plan = null;
		if ($hasPlan)
		{
			$plan = $this->worktimeRepository->findAutoClosePlans([(int)$recordId])[(int)$recordId] ?? null;
			if ($plan === null)
			{
				return '';
			}
		}

		$recordedStart = (int)$record->get('RECORDED_START_TIMESTAMP');
		$recordStopUtcTimestamp = $plan->stopAt ?? null;
		// A manual start correction can move the start past the saved closing time.
		if ($plan !== null && $plan->stopAt <= $recordedStart)
		{
			$recordStopUtcTimestamp = $plan->shiftDuration !== null ? $recordedStart + $plan->shiftDuration : null;
		}
		if ($recordStopUtcTimestamp === null)
		{
			$recordStopUtcTimestamp = DependencyManager::getInstance()
				->buildWorktimeRecordManager($record, $schedule, $record->obtainShift())
				->buildStopTimestampForAutoClose();
		}
		if (
			$recordStopUtcTimestamp === null
			|| $recordStopUtcTimestamp <= $record->getActualStartTimestamp()
			|| ($plan !== null && $recordStopUtcTimestamp <= $recordedStart)
		)
		{
			return '';
		}

		$nextExec = max($recordStopUtcTimestamp, $plan->runAt ?? 0);
		$delay = $nextExec - TimeHelper::getInstance()->getUtcNowTimestamp();
		if (($plan !== null || !$checkInStartEnabled) && $delay > 0)
		{
			global $pPERIOD;
			$pPERIOD = $delay;
			$callback = $hasPlan ? 'runPlannedCloseRecord' : 'runCloseRecord';

			return self::class . '::' . $callback . "('" . (int)$recordId . "');";
		}

		// The exact stop instant is carried through recordedStopTimestamp on the trusted system path, so
		// StopCustomTimeWorktimeManager uses it verbatim WITHOUT a wall-time round-trip. The wall
		// seconds/date below are derived from the same instant for downstream display consumers, but they
		// must NOT redefine the stop moment: on a fall-back the local time is ambiguous and rebuilding from
		// wall-time could pick the other occurrence and shift the stop by an hour.
		$recordStop = (new \DateTime('@' . (int)$recordStopUtcTimestamp))
			->setTimezone($plan->timeZone ?? TimeHelper::getInstance()->getUserDateTimeZone($record->getUserId()));
		$recordForm = WorktimeRecordForm::createWithEventForm();
		$recordForm->recordedStopTimestamp = $recordStopUtcTimestamp;
		$recordForm->recordedStopSeconds = TimeHelper::getInstance()->getSecondsFromDateTime($recordStop);
		$recordForm->recordedStopDateFormatted = \Bitrix\Main\Type\Date::createFromPhp($recordStop)->toString();
		$recordForm->userId = $record->getUserId();
		$recordForm->isSystem = true;
		if ($plan !== null)
		{
			$recordForm->stopOffset = $recordStop->getOffset();
			$recordForm->isPlannedAutoClose = true;
		}

		if ($checkInStartEnabled)
		{
			$recordForm->getFirstEventForm()->reason = Loc::getMessage('TIMEMAN_CHECK_IN_CLOSE_DAY_REASON');
		}

		$result = $this->worktimeService->stopWorktime($recordForm);
		if ($checkInStartEnabled && $result->isSuccess())
		{
			$reportData = [];
			$queryObject = \CTimeManReport::getList(
				[],
				[
					'ENTRY_ID' => $record->getId(),
					'REPORT_TYPE' => 'REPORT',
				],
			);
			if ($report = $queryObject->fetch())
			{
				$reportData['REPORT'] = $report['REPORT'];
			}

			\CTimeManReportDaily::Add([
				'USER_ID' => $record->getUserId(),
				'ENTRY_ID' => $record->getId(),
				'REPORT_DATE' => $record->getDateStart()->setTime(0, 0),
				'ACTIVE' => $record->getActive() ? 'Y' : 'N',
				'REPORT' => $reportData['REPORT'] ?? '',
			], true);
		}

		return '';
	}

}
