<?php
namespace Bitrix\Timeman\Service\Worktime;

use Bitrix\Bizproc\BaseType\Value;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\TimemanStartWorktimeTrigger;
use Bitrix\Bizproc\Starter\Dto\ContextDto;
use Bitrix\Bizproc\Starter\Enum\Scenario;
use Bitrix\Bizproc\Starter\Result\StartResult;
use Bitrix\Bizproc\Starter\Starter;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ObjectException;
use Bitrix\Main\ORM\Objectify\Values;
use Bitrix\Main\Result;
use Bitrix\Timeman\Form\Worktime\WorktimeRecordForm;
use Bitrix\Timeman\Helper\TimeHelper;
use Bitrix\Timeman\Integration\Bizproc\StopWorktimeTrigger;
use Bitrix\Timeman\Integration\Pull\PushEvent;
use Bitrix\Timeman\Integration\Pull\PushService;
use Bitrix\Timeman\Integration\StaffTrack\CheckIn;
use Bitrix\Timeman\Model\Schedule\Schedule;
use Bitrix\Timeman\Model\Schedule\Shift\Shift;
use Bitrix\Timeman\Model\Worktime\Contract\WorktimeRecordIdStorable;
use Bitrix\Timeman\Model\Worktime\EventLog\WorktimeEvent;
use Bitrix\Timeman\Model\Worktime\EventLog\WorktimeEventTable;
use Bitrix\Timeman\Model\Worktime\Record\AutoClosePlan;
use Bitrix\Timeman\Model\Worktime\Record\WorktimeRecord;
use Bitrix\Timeman\Repository\Worktime\WorktimeRepository;
use Bitrix\Timeman\Service\Agent\WorktimeAgentManager;
use Bitrix\Timeman\Service\BaseService;
use Bitrix\Timeman\Service\BaseServiceResult;
use Bitrix\Timeman\Service\Worktime\Action\WorktimeAction;
use Bitrix\Timeman\Service\Worktime\Action\WorktimeActionList;
use Bitrix\Timeman\Service\Worktime\Action\WorktimeRecordManager;
use Bitrix\Timeman\Service\Worktime\Notification\WorktimeNotificationService;
use Bitrix\Timeman\Service\Worktime\Record\WorktimeManagerFactory;
use Bitrix\Timeman\Service\Worktime\Result\WorktimeServiceResult;
use Bitrix\Timeman\V2\Internal\Repository\RecordStartRepository;
use Bitrix\Timeman\V2\Internal\Service\WorkdayStart\AutoStartLock;
use Bitrix\Timeman\V2\Public\Event\OnBeforeWorkdayStartEvent;

Loc::loadMessages(__FILE__);

class WorktimeService extends BaseService
{
	/** How long a start waits for another start of the same user to finish. */
	private const START_LOCK_TIMEOUT_SECONDS = 10;

	/** @var WorktimeActionList */
	private $actionList;
	/** @var WorktimeRepository */
	private $worktimeRepository;
	/** @var WorktimeNotificationService */
	private $notificationService;
	/** @var WorktimeManagerFactory */
	private $worktimeManagerFactory;
	/** @var WorktimeRecordForm */
	private $recordForm;
	private $worktimeAgentManager;
	private $liveFeedManager;
	/** @var Record\WorktimeManager|null */
	private $worktimeManager;
	private RecordStartRepository $recordStartRepository;
	private AutoStartLock $startLock;

	public function __construct(
		WorktimeManagerFactory $recordFactory,
		WorktimeAgentManager $worktimeAgentManager,
		WorktimeActionList $actionList,
		WorktimeRepository $worktimeRepository,
		WorktimeNotificationService $notificationService,
		WorktimeLiveFeedManager $liveFeedManager,
		?RecordStartRepository $recordStartRepository = null,
		?AutoStartLock $startLock = null,
	)
	{
		$this->worktimeManagerFactory = $recordFactory;
		$this->worktimeAgentManager = $worktimeAgentManager;
		$this->actionList = $actionList;
		$this->worktimeRepository = $worktimeRepository;
		$this->notificationService = $notificationService;
		$this->liveFeedManager = $liveFeedManager;
		$this->recordStartRepository = $recordStartRepository ?? new RecordStartRepository();
		$this->startLock = $startLock ?? new AutoStartLock();
	}

	/**
	 * The start holds the lock of the user's start from the check to the write of the day, so it never runs beside
	 * another start of the user: the auto start, another tab, device or request. It waits for another start to
	 * finish and is refused when that one keeps the lock; a failure of the lock itself lets the day start without it.
	 *
	 * @param WorktimeRecordForm $recordForm
	 * @return Result|WorktimeServiceResult
	 */
	public function startWorktime($recordForm)
	{
		$userId = (int)$recordForm->userId;
		$isLocked = $this->lockStart($userId);
		if ($isLocked === false)
		{
			return (new WorktimeServiceResult())->addProhibitedActionError(WorktimeServiceResult::ERROR_FOR_USER);
		}

		try
		{
			return $this->processStart($recordForm);
		}
		finally
		{
			if ($isLocked)
			{
				$this->unlockStart($userId);
			}
		}
	}

	/**
	 * @return bool|null true when the lock is taken, false when another start keeps it, null when there is no lock
	 * to take: no user or a failure of the lock
	 */
	private function lockStart(int $userId): ?bool
	{
		if ($userId <= 0)
		{
			return null;
		}

		try
		{
			if (!$this->startLock->acquire($userId, self::START_LOCK_TIMEOUT_SECONDS))
			{
				return false;
			}
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return null;
		}

		// A replica behind the master would hide the day the start before has just written.
		Application::getInstance()->getConnectionPool()->useMasterOnly(true);

		return true;
	}

	/**
	 * The lock is released while the pool still reads the master: a release sent to a replica frees nothing.
	 */
	private function unlockStart(int $userId): void
	{
		try
		{
			$this->startLock->release($userId);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		Application::getInstance()->getConnectionPool()->useMasterOnly(false);
	}

	/**
	 * @param WorktimeRecordForm $recordForm
	 * @return Result|WorktimeServiceResult
	 */
	private function processStart($recordForm)
	{
		$this->recordForm = clone $recordForm;
		if ($this->recordForm->getFirstEventName() === null)
		{
			$this->recordForm->getFirstEventForm()->eventName = WorktimeEventTable::EVENT_TYPE_START;
			if ($this->recordForm->recordedStartSeconds !== null ||
				$this->recordForm->recordedStartTimestamp !== null ||
				$this->recordForm->recordedStartTime !== null
			)
			{
				$this->recordForm->getFirstEventForm()->eventName = WorktimeEventTable::EVENT_TYPE_START_WITH_ANOTHER_TIME;
			}
		}
		return $this->processWorktimeAction($this->recordForm,
			function () {
				$recordStartDate = null;
				if ($this->recordForm->userId > 0 &&
					$this->recordForm->getFirstEventName() === WorktimeEventTable::EVENT_TYPE_START_WITH_ANOTHER_TIME)
				{
					$recordStartTimestamp = $this->recordForm->buildStartTimestampBySecondsAndDate($this->recordForm->userId);
					if ($recordStartTimestamp > 0)
					{
						// Date-aware (P5.T2): place the absolute start instant into the employee's REAL IANA
						// zone (DST-correct on the start date), so the calendar date / day-of-week used for
						// shift selection in buildActionList() is right — replacing the legacy synthetic
						// "+HH:MM as of now" zone (createUserDateTimeFromFormat).
						$recordStartDate = (new \DateTime('@' . $recordStartTimestamp))
							->setTimezone(TimeHelper::getInstance()->getUserDateTimeZone((int)$this->recordForm->userId));
					}
				}
				return $this->checkActionEligibility(
					$this->filterAutoStartShiftActions(
						$this->buildActionList($this->recordForm->userId, $recordStartDate)->getStartActions()
					)
				);
			}
		);
	}

	/**
	 * An auto start of a shift names the schedule and the shift of its period: the day is started by that shift
	 * only, never by another one the user could start right now.
	 *
	 * @param WorktimeAction[] $startActions
	 * @return WorktimeAction[]
	 */
	private function filterAutoStartShiftActions(array $startActions): array
	{
		if ($this->recordForm->autoStartPeriodKey === null || $this->recordForm->shiftId === null)
		{
			return $startActions;
		}

		$scheduleId = (int)$this->recordForm->scheduleId;
		$shiftId = (int)$this->recordForm->shiftId;

		return array_values(array_filter(
			$startActions,
			static fn (WorktimeAction $action): bool =>
				(int)$action->getSchedule()?->getId() === $scheduleId
				&& (int)$action->getShift()?->getId() === $shiftId
		));
	}

	public function continueWork($recordForm)
	{
		$this->recordForm = clone $recordForm;
		if ($this->recordForm->getFirstEventName() === null)
		{
			$this->recordForm->getFirstEventForm()->eventName = WorktimeEventTable::EVENT_TYPE_CONTINUE;
		}
		return $this->processWorktimeAction($this->recordForm,
			function () use ($recordForm) {
				$actionList = $this->buildActionList($recordForm->userId);

				return $this->checkActionEligibility(
					array_merge(
						$actionList->getContinueActions(),
						$actionList->getReopenActions()
					)
				);
			}
		);
	}

	public function pauseWork($recordForm)
	{
		$this->recordForm = clone $recordForm;
		if ($this->recordForm->getFirstEventName() === null)
		{
			$this->recordForm->getFirstEventForm()->eventName = WorktimeEventTable::EVENT_TYPE_PAUSE;
		}
		return $this->processWorktimeAction($this->recordForm,
			function () use ($recordForm) {
				return $this->checkActionEligibility(
					$this->buildActionList($recordForm->userId)->getPauseActions()
				);
			}
		);
	}

	public function stopWorktime($recordForm)
	{
		$this->recordForm = clone $recordForm;
		if ($this->recordForm->getFirstEventName() === null)
		{
			$this->recordForm->getFirstEventForm()->eventName = WorktimeEventTable::EVENT_TYPE_STOP;
			if ($this->recordForm->recordedStopSeconds !== null ||
				$this->recordForm->recordedStopTimestamp !== null ||
				$this->recordForm->recordedStopTime !== null
			)
			{
				$this->recordForm->getFirstEventForm()->eventName = WorktimeEventTable::EVENT_TYPE_STOP_WITH_ANOTHER_TIME;
			}
		}
		return $this->processWorktimeAction($this->recordForm,
			function () use ($recordForm) {
				return $this->checkActionEligibility(
					$this->buildActionList($recordForm->userId)->getStopActions()
				);
			}
		);
	}

	/**
	 * @param WorktimeRecordForm $recordForm
	 * @return WorktimeServiceResult
	 */
	public function editWorktime($recordForm)
	{
		$this->recordForm = clone $recordForm;
		if ($this->recordForm->getFirstEventName() === null)
		{
			$this->recordForm->getFirstEventForm()->eventName = WorktimeEventTable::EVENT_TYPE_EDIT_WORKTIME;
		}
		return $this->processWorktimeAction($this->recordForm,
			function () use ($recordForm) {
				return $this->checkActionEligibility(
					$this->buildActionList($recordForm->editedBy)->getEditActions()
				);
			}
		);
	}

	/**
	 * @param WorktimeRecordForm $recordForm
	 * @return BaseServiceResult|WorktimeServiceResult
	 */
	public function approveWorktimeRecord($recordForm)
	{
		$this->recordForm = $recordForm;
		$record = $this->worktimeRepository->findByIdWith($recordForm->id, ['SCHEDULE', 'SCHEDULE.SCHEDULE_VIOLATION_RULES', 'SHIFT']);
		if (!$record)
		{
			return WorktimeServiceResult::createWithErrorText(
				Loc::getMessage('TM_BASE_SERVICE_RESULT_ERROR_WORKTIME_RECORD_NOT_FOUND')
			);
		}

		return $this->processWorktimeAction($this->recordForm,
			function () use ($recordForm, $record) {
				return $this->checkActionEligibility(
					[
						$this->actionList->buildApproveAction(
							$record,
							$record->obtainSchedule(),
							$record->obtainShift(),
							TimeHelper::getInstance()->getUserDateTimeNow($record->getUserId())
						),
					]
				);
			}
		);
	}

	/**
	 * @param WorktimeRecordForm $recordForm
	 * @param $checkActionCallback
	 * @return WorktimeServiceResult|BaseServiceResult
	 */
	private function processWorktimeAction($recordForm, $checkActionCallback)
	{
		// One service may serve several actions, as the service kept by the V2 record service does:
		// every action gets the manager of its own form.
		$this->worktimeManager = null;

		return $this->wrapAction(function () use ($recordForm, $checkActionCallback) {
			/** @var WorktimeServiceResult $actionListResult */
			$this->safeRun($actionListResult = $checkActionCallback());

			$this->safeRun(
				$buildingRecordResult = $this->getWorktimeManager()
					->buildActualRecord($actionListResult->getWorktimeAction(), $this->worktimeRepository)
			);

			$actualRecord = $buildingRecordResult->getWorktimeRecord();
			if (empty($actualRecord->collectValues(Values::CURRENT)))
			{
				return (new WorktimeServiceResult())
					->setSchedule($actionListResult->getSchedule())
					->setShift($actionListResult->getShift())
					->setWorktimeRecord($actualRecord);
			}

			$startData = null;
			if ($actionListResult->getWorktimeAction()->isStart())
			{
				$userId = (int)$recordForm->userId;
				$startCheck = OnBeforeWorkdayStartEvent::dispatch(
					$userId,
					is_string($recordForm->device) && $recordForm->device !== '' ? $recordForm->device : null,
					$recordForm->startContext,
					$recordForm->autoStartPeriodKey !== null,
				);
				if ($startCheck['blocked'])
				{
					$message = (string)$startCheck['message'];
					$blocked = new WorktimeServiceResult();

					return ($startCheck['errorId'] ?? null) === OnBeforeWorkdayStartEvent::START_LOCATION_REQUIRED
						? $blocked->addStartLocationRequiredError($message)
						: $blocked->addStartBlockedError($message)
					;
				}

				$startData = $this->buildStartData(
					$userId,
					$recordForm->autoStartPeriodKey,
					$startCheck['locationStatus'],
				);
			}

			$worktimeEvents = $this->getWorktimeManager()->buildEvents($actualRecord);
			$this->runBeforeRecordSave($actualRecord);

			$schedule = $actionListResult->getSchedule();
			$shift = $actionListResult->getShift();
			$autoClosePlan = null;
			$eventsToSave = $worktimeEvents;
			if (
				$actionListResult->getWorktimeAction()->isStart()
				&& $schedule?->isAutoClosingAtShiftEnd()
				&& CheckIn::isCheckInStartEnabled()
			)
			{
				$autoClosePlan = WorktimeRecordManager::planClosingAtShiftEnd($actualRecord, $schedule, $shift);
				if ($autoClosePlan !== null)
				{
					$eventsToSave[] = WorktimeEvent::create(
						WorktimeEventTable::INTERNAL_AUTO_CLOSE_PLAN,
						(int)$actualRecord->get('USER_ID'),
						0,
						$autoClosePlan->stopAt,
						$autoClosePlan->encodeDetails(),
						WorktimeEventTable::SYSTEM_EVENT_SOURCE,
					);
				}
			}
			$this->safeRun($this->save($actualRecord, $eventsToSave, $startData));
			$this->runAfterRecordSave($actualRecord, $schedule, $shift, $recordForm->getFirstEventName(), $autoClosePlan);

			if ($actionListResult->getWorktimeAction()->isStart()) {
				$this->addStartWorkTimeTrigger(
					$actualRecord->getUserId(),
					$actualRecord->getId(),
					$actualRecord->buildRecordedStartDateTime(),
				);
			}

			if ($actionListResult->getWorktimeAction()->isStop()) {
				$this->addStopWorkTimeTrigger(
					$actualRecord->getUserId(),
					$actualRecord->getId(),
					$actualRecord->isFirstStop(),
					$actualRecord->buildRecordedStartDateTime(),
					$actualRecord->buildRecordedStopDateTime() ?: null,
				);
			}

			if (
				$actionListResult->getWorktimeAction()->isEdit()
				&& $actualRecord->isClosed()
				&& $actualRecord->isFirstStop()
			) {
				$this->addStopWorkTimeTrigger(
					$actualRecord->getUserId(),
					$actualRecord->getId(),
					true,
					$actualRecord->buildRecordedStartDateTime(),
					$actualRecord->buildRecordedStopDateTime() ?: null,
				);
			}

			if ($actionListResult->getSchedule())
			{
				$this->sendNotifications($actualRecord, $actionListResult->getSchedule());
			}

			$tmUserObject = new \CTimeManUser($actualRecord->getUserId());
			$workTimeState = $tmUserObject->state();
			$workTimeAction = '';
			if ($workTimeState === 'CLOSED')
			{
				$workTimeAction = $tmUserObject->openAction();
				$workTimeAction = ($workTimeAction === false) ? '' : $workTimeAction;
			}
			$currentInfo = $tmUserObject->GetCurrentInfo();

			// Absolute UTC instants come straight from the record (date-aware source of truth), instead
			// of reparsing the legacy formatted DATE_* strings via MakeTimeStamp() - CTimeZone::GetOffset()
			// (call-moment, date-unaware offset arithmetic).
			$pushDateStart = (int)$actualRecord->getRecordedStartTimestamp();
			// DATE_FINISH holds the DISPLAYED finish instant for every state: normal close (equals
			// RECORDED_STOP_TIMESTAMP), pause (the pause moment), and future-stop-while-paused (actualNow,
			// deliberately NOT the future RECORDED_STOP_TIMESTAMP that the record keeps). Client timers consume the
			// displayed finish, so DATE_FINISH is the primary source; RECORDED_STOP_TIMESTAMP is only a fallback.
			$pushDateFinish = (int)(
				$actualRecord->getDateFinish()?->getTimestamp()
				?? (int)$actualRecord->getRecordedStopTimestamp()
			);

			(new PushService())->sendEvent(
				new PushEvent(
					command: mb_strtolower($actionListResult->getWorktimeAction()->getType()),
					recipients: [$actualRecord->getUserId()],
					params: [
						'info' => [
							'state' => $workTimeState,
							'action' => $workTimeAction,
							'dateStart' => ($currentInfo['DATE_START'] && $pushDateStart > 0) ? $pushDateStart : '',
							'dateFinish' => ($currentInfo['DATE_FINISH'] && $pushDateFinish > 0) ? $pushDateFinish : '',
							'timeLeaks' => $currentInfo['TIME_LEAKS'] ?? null,
							'lastPause' => $currentInfo['LAST_PAUSE'] ?? null,
							'duration' => $currentInfo['DURATION'] ?? null,
							'canOpen' => $tmUserObject->OpenAction(),
						],
					],
					entityId: $actualRecord->getId(),
				)
			);

			(new \CPHPCache)->cleanDir('/timeman/work-time-data/' . $actualRecord->getUserId());

			return (new WorktimeServiceResult())
				->setWorktimeRecord($actualRecord)
				->setSchedule($actionListResult->getSchedule())
				->setShift($actionListResult->getShift())
				->setWorktimeEvents($worktimeEvents);
		});
	}

	/**
	 * @param int $userId
	 * @return WorktimeActionList
	 */
	private function buildActionList($userId, $userDate = null)
	{
		return $this->actionList->buildPossibleActionsListForUser($userId, $userDate);
	}

	protected function wrapResultOnException($result)
	{
		return WorktimeServiceResult::createByResult($result);
	}

	/**
	 * @param WorktimeRecord $record
	 * @param WorktimeEvent[] $worktimeEvents
	 * @param array{userId: int, isAutoStart: bool, periodKey: ?string, locationStatus: ?string}|null $startData
	 * start data of a new record, written together with it
	 * @return Result
	 */
	protected function save($record, $worktimeEvents, ?array $startData = null)
	{
		$connection = \Bitrix\Main\Application::getConnection();
		$connection->startTransaction();
		
		try
		{
			$res = $this->worktimeRepository->save($record);
			if (!$res->isSuccess())
			{
				foreach ($res->getErrors() as $error)
				{
					if ($error->getCode() === WorktimeEventsManager::ERROR_CODE_CANCEL)
					{
						$connection->rollbackTransaction();

						return WorktimeServiceResult::createWithErrorText(
							'cannot perform this action because it has been canceled by event handler'
						);
					}
				}

				$connection->rollbackTransaction();

				return WorktimeServiceResult::createByResult($res);
			}
			
			foreach ($worktimeEvents as $worktimeEvent)
			{
				/** @var WorktimeRecordIdStorable $worktimeEvent */
				$worktimeEvent->setRecordId($record->getId());
				$res = $this->worktimeRepository->save($worktimeEvent);
				if (!$res->isSuccess())
				{
					$connection->rollbackTransaction();

					return WorktimeServiceResult::createByResult($res);
				}
			}
			
			if ($startData !== null)
			{
				$this->recordStartRepository->save(
					(int)$record->getId(),
					$startData['userId'],
					$startData['isAutoStart'],
					$startData['periodKey'],
					$startData['locationStatus'],
				);
			}

			$connection->commitTransaction();

			return new WorktimeServiceResult();
		}
		catch (\Exception $e)
		{
			$connection->rollbackTransaction();

			return WorktimeServiceResult::createWithErrorText('Database error: ' . $e->getMessage());
		}
	}

	private function sendNotifications(WorktimeRecord $worktimeRecord, Schedule $schedule)
	{
		$this->getWorktimeManager()->notifyOfActionOldStyle($worktimeRecord, $schedule);

		$violations = $this->getWorktimeManager()->buildRecordViolations($worktimeRecord, $schedule);
		$this->notificationService->sendViolationsNotifications(
			$schedule,
			$violations,
			$worktimeRecord
		);
	}

	/**
	 * @param $recordForm
	 * @param $actions
	 * @return WorktimeServiceResult
	 */
	private function checkActionEligibility($actions)
	{
		$result = new WorktimeServiceResult();
		if (empty($actions))
		{
			return $result->addProhibitedActionError(
				WorktimeServiceResult::ERROR_FOR_USER,
				WorktimeServiceResult::ERROR_EMPTY_ACTIONS
			);
		}

		/** @var WorktimeAction $action */
		$action = end($actions);
		if (count($actions) > 1)
		{
			if ($this->recordForm->id)
			{
				/** @var WorktimeAction $availableAction */
				foreach ($actions as $availableAction)
				{
					$actionRecord = $availableAction->getRecord();
					if ($actionRecord->getId() == $this->recordForm->id)
					{
						$action = $availableAction;
					}
				}
			}
		}

		if ($action->getRecord() && !$action->getRecordManager())
		{
			return $result->addError(new Error('WorktimeAction must have WorktimeRecordManager instance ' . __FILE__ . ':' . __LINE__));
		}

		$result->setShift($action->getShift());
		$result->setSchedule($action->getSchedule());
		$result->setWorktimeRecord($action->getRecord());
		$result->setWorktimeAction($action);
		return $result;
	}

	/**
	 * @return Record\WorktimeManager
	 */
	private function getWorktimeManager()
	{
		if ($this->worktimeManager === null)
		{
			if (!$this->recordForm)
			{
				throw new ObjectException(WorktimeRecordForm::class . ' is required');
			}
			$this->worktimeManager = $this->worktimeManagerFactory->buildManager($this->recordForm);
		}
		return $this->worktimeManager;
	}

	private function runAfterRecordSave(
		WorktimeRecord $record,
		?Schedule $schedule,
		?Shift $shift,
		$eventType,
		?AutoClosePlan $autoClosePlan,
	)
	{
		if (
			$schedule
			&& $schedule->isAutoClosing()
			&& $record->getRecordedStopTimestamp() === 0
			&& $record->getAutoClosingAgentId() === 0
		)
		{
			switch ($eventType)
			{
				case WorktimeEventTable::EVENT_TYPE_EDIT_START:
					$recordId = (int)$record->get('ID');
					$autoClosePlan = $this->worktimeRepository->findAutoClosePlans([$recordId])[$recordId] ?? null;
					$this->worktimeAgentManager->createAutoClosingAgent($record, $schedule, $shift, $autoClosePlan);
					break;
				case WorktimeEventTable::EVENT_TYPE_START:
				case WorktimeEventTable::EVENT_TYPE_START_WITH_ANOTHER_TIME:
					$this->worktimeAgentManager->createAutoClosingAgent($record, $schedule, $shift, $autoClosePlan);
					break;
				default:
					break;
			}
		}
		if (!empty($record->collectValues(Values::CURRENT)))
		{
			$this->worktimeRepository->save($record);
		}
	}

	private function runBeforeRecordSave(WorktimeRecord $actualRecord)
	{
		$this->getWorktimeManager()->onBeforeRecordSave($actualRecord, $this->liveFeedManager);
	}

	/**
	 * A start is kept in the start data only when it is an auto start or its place got a status.
	 *
	 * @return array{userId: int, isAutoStart: bool, periodKey: ?string, locationStatus: ?string}|null
	 */
	private function buildStartData(int $userId, ?string $autoStartPeriodKey, ?string $locationStatus): ?array
	{
		$isAutoStart = $autoStartPeriodKey !== null;
		if (!$isAutoStart && $locationStatus === null)
		{
			return null;
		}

		return [
			'userId' => $userId,
			'isAutoStart' => $isAutoStart,
			'periodKey' => $autoStartPeriodKey,
			'locationStatus' => $locationStatus,
		];
	}

	private function addStartWorkTimeTrigger(int $userId, int $recordId, ?\DateTime $workdayStart): ?StartResult
	{
		if (
			!Loader::includeModule('bizproc')
			|| !class_exists(\Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\TimemanStartWorktimeTrigger::class)
		)
		{
			return null;
		}

		$fields = [
			TimemanStartWorktimeTrigger::FIELD_USER_ID => $userId,
		];
		if ($recordId > 0 && defined(TimemanStartWorktimeTrigger::class . '::FIELD_RECORD_ID'))
		{
			$fields[TimemanStartWorktimeTrigger::FIELD_RECORD_ID] = $recordId;
		}

		// Modules are updated independently, so the installed bizproc may not know this field yet.
		if (defined(TimemanStartWorktimeTrigger::class . '::FIELD_WORKDAY_START'))
		{
			$fields[TimemanStartWorktimeTrigger::FIELD_WORKDAY_START] = $this->serializeTriggerDateTime($workdayStart);
		}

		return Starter::getByScenario(Scenario::onEvent)
			->setContext(new ContextDto('timeman'))
			->addEvent('StartWorkTimeTrigger', [], $fields)
			->start()
		;
	}

	private function addStopWorkTimeTrigger(
		int $userId,
		int $recordId,
		bool $isFirstStop,
		?\DateTime $workdayStart,
		?\DateTime $workdayEnd,
	): ?StartResult
	{
		if (!Loader::includeModule('bizproc'))
		{
			return null;
		}

		$fields = [
			StopWorktimeTrigger::FIELD_USER_ID => $userId,
			StopWorktimeTrigger::FIELD_RECORD_ID => $recordId,
			StopWorktimeTrigger::FIELD_IS_FIRST_STOP => $isFirstStop,
			StopWorktimeTrigger::FIELD_WORKDAY_START => $this->serializeTriggerDateTime($workdayStart),
			StopWorktimeTrigger::FIELD_WORKDAY_END => $this->serializeTriggerDateTime($workdayEnd),
		];

		return Starter::getByScenario(Scenario::onEvent)
			->setContext(new ContextDto('timeman'))
			->addEvent('StopWorkTimeTrigger', [], $fields)
			->start()
		;
	}

	/**
	 * Bizproc datetime scalar, i.e. `31.07.2026 09:00:00 [10800]`. A scalar survives the storage channel the start
	 * parameters cross, and the trailing offset keeps the employee's instant from being reread in the server timezone.
	 */
	private function serializeTriggerDateTime(?\DateTime $dateTime): ?string
	{
		if ($dateTime === null)
		{
			return null;
		}

		return (new Value\DateTime($dateTime->getTimestamp(), $dateTime->getOffset()))->serialize();
	}
}
