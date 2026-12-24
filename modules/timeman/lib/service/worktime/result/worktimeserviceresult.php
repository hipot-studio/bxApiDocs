<?php
namespace Bitrix\Timeman\Service\Worktime\Result;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Timeman\Model\Schedule\Schedule;
use Bitrix\Timeman\Model\Schedule\Shift\Shift;
use Bitrix\Timeman\Model\Worktime\EventLog\WorktimeEvent;
use Bitrix\Timeman\Model\Worktime\Record\WorktimeRecord;
use Bitrix\Timeman\Service\BaseServiceResult;
use Bitrix\Timeman\Service\Worktime\Action\WorktimeAction;
use Bitrix\Timeman\V2\Public\Event\OnBeforeWorkdayStartEvent;


class WorktimeServiceResult extends BaseServiceResult
{
	const ERROR_FOR_USER = 'ERROR_FOR_USER';
	const ERROR_REASON_NEEDED = 'ERROR_REPORT_NEEDED';
	const ERROR_EXPIRED_REASON_NEEDED = 'ERROR_EXPIRED_REASON_NEEDED';
	const ERROR_EMPTY_ACTIONS = 'ERROR_EMPTY_ACTIONS';
	const ERROR_MULTI_ACTIONS = 'ERROR_MULTI_ACTIONS';
	/** The id of a start cancelled by a subscriber of timeman:OnBeforeWorkdayStart. */
	const START_BLOCKED = 'START_BLOCKED';
	public const START_LOCATION_REQUIRED = OnBeforeWorkdayStartEvent::START_LOCATION_REQUIRED;

	/** @var WorktimeEvent[] */
	private $worktimeEvents;
	/** @var WorktimeRecord */
	private $worktimeRecord;
	/** @var Schedule */
	private $schedule;
	/** @var Shift */
	private $shift;
	/** @var WorktimeAction */
	private $worktimeAction;

	/**
	 * @return WorktimeRecord
	 */
	public function getWorktimeRecord()
	{
		return $this->worktimeRecord;
	}

	/**
	 * @param mixed $worktimeRecord
	 * @return WorktimeServiceResult
	 */
	public function setWorktimeRecord($worktimeRecord)
	{
		$this->worktimeRecord = $worktimeRecord;
		return $this;
	}

	/**
	 * @param $worktimeEvents
	 * @return WorktimeServiceResult
	 */
	public function setWorktimeEvents($worktimeEvents)
	{
		$this->worktimeEvents = $worktimeEvents;
		return $this;
	}

	public function getWorktimeEvent()
	{
		return reset($this->worktimeEvents);
	}

	/**
	 * @param WorktimeEvent $worktimeEvent
	 * @return WorktimeServiceResult
	 */
	public function setWorktimeEvent($worktimeEvent)
	{
		$this->worktimeEvents[] = $worktimeEvent;
		return $this;
	}

	public function addRecordNotFoundError()
	{
		$this->addError(new Error(Loc::getMessage('TM_BASE_SERVICE_RESULT_ERROR_WORKTIME_RECORD_NOT_FOUND')));
		return $this;
	}

	public function addScheduleNotFoundError($code = 0)
	{
		$this->addError(new Error(Loc::getMessage('TM_BASE_SERVICE_RESULT_ERROR_SCHEDULE_NOT_FOUND'), $code));
		return $this;
	}

	public function addReasonNeededError()
	{
		$this->addError(new Error(Loc::getMessage('TM_BASE_SERVICE_RESULT_ERROR_REASON_IS_REQUIRED'), static::ERROR_REASON_NEEDED));
		return $this;
	}

	public function addProhibitedActionError($code = 0, $reasonCode = null)
	{
		$data = null;
		if ($reasonCode !== null)
		{
			$data = ['reasonCode' => $reasonCode];
		}
		$this->addError(new Error(Loc::getMessage('TM_BASE_SERVICE_RESULT_ERROR_PROHIBITED_ACTION'), $code, $data));
		return $this;
	}

	/**
	 * A subscriber of timeman:OnBeforeWorkdayStart cancels the start with its text for the employee. The error keeps
	 * the code of an error for the user the clients already show; only its custom data tells the cancel apart.
	 * The key is not `reasonCode`: the worktime controller would replace the text of the subscriber by an empty one.
	 */
	public function addStartBlockedError(string $message): static
	{
		$this->addError(new Error($message, static::ERROR_FOR_USER, ['errorId' => static::START_BLOCKED]));
		return $this;
	}

	public static function isStartBlockedError(?Error $error): bool
	{
		return $error !== null
			&& $error->getCode() === static::ERROR_FOR_USER
			&& ($error->getCustomData()['errorId'] ?? null) === static::START_BLOCKED;
	}

	public function addStartLocationRequiredError(string $message): static
	{
		$this->addError(new Error($message, static::ERROR_FOR_USER, ['errorId' => static::START_LOCATION_REQUIRED]));

		return $this;
	}

	public static function isStartLocationRequiredError(Error $error): bool
	{
		$customData = $error->getCustomData();

		return $error->getCode() === static::ERROR_FOR_USER
			&& is_array($customData)
			&& ($customData['errorId'] ?? null) === static::START_LOCATION_REQUIRED
		;
	}

	/**
	 * @return WorktimeEvent[]
	 */
	public function getWorktimeEvents()
	{
		return $this->worktimeEvents;
	}

	/**
	 * @return Schedule
	 */
	public function getSchedule()
	{
		return $this->schedule;
	}

	/**
	 * @param Schedule $schedule
	 * @return $this
	 */
	public function setSchedule($schedule)
	{
		$this->schedule = $schedule;
		return $this;
	}

	/**
	 * @param Shift $shift
	 * @return $this
	 */
	public function setShift($shift)
	{
		$this->shift = $shift;
		return $this;
	}

	/**
	 * @return Shift|null
	 */
	public function getShift()
	{
		return $this->shift;
	}

	/**
	 * @return WorktimeAction
	 */
	public function getWorktimeAction(): WorktimeAction
	{
		return $this->worktimeAction;
	}

	/**
	 * @param WorktimeAction $worktimeAction
	 * @return WorktimeServiceResult
	 */
	public function setWorktimeAction(WorktimeAction $worktimeAction): WorktimeServiceResult
	{
		$this->worktimeAction = $worktimeAction;
		return $this;
	}
}