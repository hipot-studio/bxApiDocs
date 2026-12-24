<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage sender
 * @copyright 2001-2012 Bitrix
 */
namespace Bitrix\Sender\Dispatch;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sender\Entity;
use Bitrix\Sender\Internals\Model\LetterTable;
use Bitrix\Sender\MailingChainTable;

Loc::loadMessages(__FILE__);

class MethodSchedule implements iMethod
{
	public const REVOKED_FIELDS = [
		'MONTHS_OF_YEAR' => null,
		'DAYS_OF_MONTH' => null,
		'DAYS_OF_WEEK' => null,
		'TIMES_OF_DAY' => null,
		'REITERATE' => 'N',
	];

	/** @var integer[] $monthsOfYear Months. */
	protected $monthsOfYear = array();

	/** @var integer[] $daysOfMonth Days. */
	protected $daysOfMonth = array();

	/** @var integer[] $daysOfWeek Week days. */
	protected $daysOfWeek = array();

	/** @var integer $hours Hour. */
	protected $hours = 0;

	/** @var integer $minutes Minutes. */
	protected $minutes = 0;

	/** @var Entity\Letter $letter Letter. */
	private $letter;

	private ?ScheduleClock $clock = null;

	/**
	 * Constructor.
	 *
	 * @param Entity\Letter $letter Letter.
	 */
	public function __construct(Entity\Letter $letter)
	{
		$this->letter = $letter;
	}

	/**
	 * Set days of month.
	 *
	 * @param integer[] $days Days.
	 * @return $this
	 */
	public function setDaysOfMonth(array $days)
	{
		$this->daysOfMonth = $days;
		return $this;
	}

	/**
	 * Set days of week.
	 *
	 * @param integer[] $days Days.
	 * @return $this
	 */
	public function setDaysOfWeek(array $days)
	{
		$this->daysOfWeek = $days;
		return $this;
	}

	/**
	 * Set month of year.
	 *
	 * @param integer[] $months Months.
	 * @return $this
	 */
	public function setMonthsOfYear(array $months)
	{
		$this->monthsOfYear = $months;
		return $this;
	}

	/**
	 * Set time.
	 *
	 * @param string $hours Hours.
	 * @param string $minutes Minutes.
	 * @return $this
	 */
	public function setTime($hours, $minutes)
	{
		$this->hours = $hours;
		$this->minutes = $minutes;
		return $this;
	}

	/**
	 * Set offset of the schedule author time zone from the server one.
	 *
	 * @param int $seconds Offset in seconds.
	 * @return $this
	 */
	public function setTimeOffset(int $seconds)
	{
		return $this->setClock(ScheduleClock::createByOffset($seconds));
	}

	/**
	 * Set clock of the schedule author.
	 *
	 * @param ScheduleClock $clock Clock.
	 * @return $this
	 */
	public function setClock(ScheduleClock $clock)
	{
		$this->clock = $clock;
		return $this;
	}

	/**
	 * Get offset of the user time zone from the server one, the schedule time is entered in it.
	 *
	 * @param int|null $userId User ID.
	 * @param DateTime|null $date Moment to take the offset for, now by default.
	 * @return int
	 */
	public static function getUserTimeOffset(?int $userId, ?DateTime $date = null): int
	{
		if (!$userId)
		{
			return 0;
		}

		return ScheduleClock::createForUser($userId)->getOffset($date ? $date->getTimestamp() : time());
	}

	protected function getCurrentTimestamp(): int
	{
		return time();
	}

	private function getClock(): ScheduleClock
	{
		if ($this->clock === null)
		{
			$authorId = (int)$this->letter->get('CREATED_BY');
			$this->clock = $authorId ? ScheduleClock::createForUser($authorId) : ScheduleClock::createByOffset(0);
		}

		return $this->clock;
	}

	private function getSearchStart(): \DateTime
	{
		$clock = $this->getClock();
		$now = $clock->getWallClock($this->getCurrentTimestamp());
		$lastExecuted = $this->letter->get('LAST_EXECUTED');
		if ($lastExecuted instanceof DateTime)
		{
			// The agent runs a recurring letter at most once per calendar day of its author.
			$lastDayEnd = $clock->getWallClock($lastExecuted->getTimestamp())->setTime(23, 59, 59);
			if ($lastDayEnd > $now)
			{
				return $lastDayEnd;
			}
		}

		return $now;
	}

	private function getDateTimeByData(array $months = [], array $days = []): ?\DateTime
	{
		$months = $months ? array_intersect(range(1, 12), $months) : range(1, 12);
		$days = $days ? array_intersect(range(1, 31), $days) : range(1, 31);
		$weekDays = array_fill_keys($this->daysOfWeek, true);

		$now = $this->getSearchStart();
		$year = (int)$now->format('Y');
		$date = (clone $now)->setTime((int)$this->hours, (int)$this->minutes);
		// The Gregorian calendar repeats after 400 years, including leap days and weekdays.
		for ($lastYear = $year + 400; $year <= $lastYear; $year++)
		{
			foreach ($months as $month)
			{
				foreach ($days as $day)
				{
					if (!checkdate($month, $day, $year))
					{
						continue;
					}

					$date->setDate($year, $month, $day);
					if ($date > $now && (!$weekDays || isset($weekDays[(int)$date->format('N')])))
					{
						return $date;
					}
				}
			}
		}

		return null;
	}

	/**
	 * Get next date.
	 *
	 * @return DateTime
	 * @throws NotImplementedException
	 */
	public function getNextDate()
	{
		if (empty($this->daysOfWeek) && empty($this->monthsOfYear) && empty($this->daysOfMonth))
		{
			return null;
		}

		if (!empty($this->monthsOfYear) || !empty($this->daysOfMonth))
		{
			$date = $this->getDateTimeByData($this->monthsOfYear, $this->daysOfMonth);
		}
		else
		{
			$now = $this->getSearchStart();
			$date = (clone $now)->setTime((int)$this->hours, (int)$this->minutes);
			// today's slot may have passed: the same week day a week later is the eighth candidate
			for($i = 0; $i <= 7; $i++)
			{
				if ($i > 0)
				{
					$date->modify('+1 day');
				}

				if ($date <= $now)
				{
					continue;
				}

				$day = (int) $date->format('N');
				if (in_array($day, $this->daysOfWeek))
				{
					break;
				}
			}
		}

		if (!$date)
		{
			return null;
		}

		return DateTime::createFromTimestamp($this->getClock()->getTimestamp($date));
	}

	/**
	 * Apply method.
	 *
	 * @return void
	 */
	public function apply()
	{
		$this->letter->set('MONTHS_OF_YEAR', implode(',', $this->monthsOfYear));
		$this->letter->set('DAYS_OF_MONTH', implode(',', $this->daysOfMonth));
		$this->letter->set('DAYS_OF_WEEK', implode(',', $this->daysOfWeek));
		$this->letter->set('TIMES_OF_DAY', $this->hours ? ($this->hours . ':' . $this->minutes) : null);
		$this->letter->set('REITERATE', 'Y');
		$state = $this->letter->getState();
		if (!$this->letter->isTrigger() && ($state->isWaiting() || $state->isSending() || $state->isPaused()))
		{
			$this->updateReiteratedSchedule();
			return;
		}

		$this->letter->set('AUTO_SEND_TIME', $this->getNextDate());
		$this->letter->save();
		$this->letter->getState()->wait($this);
	}

	private function updateReiteratedSchedule(): void
	{
		$id = $this->letter->getId();
		$statuses = [LetterTable::STATUS_WAIT, LetterTable::STATUS_SEND, LetterTable::STATUS_PAUSE];
		$saved = MailingChainTable::updateReiteratedSchedule($id, $statuses, function (array $row) use ($id) {
			$fields = array_intersect_key($this->letter->getData(), self::REVOKED_FIELDS);
			if ($row['STATUS'] === LetterTable::STATUS_WAIT)
			{
				$this->letter->set('LAST_EXECUTED', $row['LAST_EXECUTED']);
				$fields['AUTO_SEND_TIME'] = $this->getNextDate();
			}
			if ($updatedBy = $this->letter->get('UPDATED_BY'))
			{
				$fields['UPDATED_BY'] = $updatedBy;
			}

			\CTimeZone::disable();
			try
			{
				$result = LetterTable::update($id, $fields);
			}
			finally
			{
				\CTimeZone::enable();
			}
			if (!$result->isSuccess())
			{
				$this->letter->getErrorCollection()->add($result->getErrors());
			}
			elseif (array_key_exists('AUTO_SEND_TIME', $fields))
			{
				$this->letter->set('AUTO_SEND_TIME', $fields['AUTO_SEND_TIME']);
			}

			return $result->isSuccess();
		});
		if ($saved === null)
		{
			$name = $this->letter->getState()->getName();
			$message = Loc::getMessage('SENDER_DISPATCH_STATE_ERROR_CHANGE', ['%old%' => $name, '%new%' => $name]);
			$this->letter->getErrorCollection()->setError(new Error($message));
		}
	}

	/**
	 * Revoke method.
	 *
	 * @return void
	 */
	public function revoke()
	{
		foreach (self::REVOKED_FIELDS as $field => $value)
		{
			$this->letter->set($field, $value);
		}
	}

	/**
	 * Get code.
	 *
	 * @return string
	 */
	public function getCode()
	{
		return Method::SCHEDULE;
	}

	/**
	 * Parse days of month.
	 *
	 * @param string $daysOfMonth Days of month.
	 * @return array|null
	 */
	public static function parseDaysOfMonth($daysOfMonth)
	{
		$result = [];
		if ($daysOfMonth <> '')
		{
			$days = explode(",", $daysOfMonth);
			$found = [];
			foreach ($days as $day)
			{
				$day = trim($day);
				if (preg_match("/^(\d{1,2})$/", $day, $found))
				{
					if (intval($found[1]) < 1 || intval($found[1]) > 31)
					{
						return [];
					}
					else
					{
						$result[] = intval($found[1]);
					}
				}
				elseif (preg_match("/^(\d{1,2})-(\d{1,2})$/", $day, $found))
				{
					if (intval($found[1]) < 1 || intval($found[1]) > 31 || intval($found[2]) < 1 || intval($found[2]) > 31 || intval($found[1]) >= intval($found[2]))
					{
						return [];
					}
					else
					{
						for ($i = intval($found[1]); $i <= intval($found[2]); $i++)
						{
							$result[] = intval($i);
						}
					}
				}
				else
				{
					return [];
				}
			}
		}
		else
		{
			return [];
		}

		return $result;
	}

	/**
	 * Parse days of week.
	 *
	 * @param string $daysOfWeek Days of week.
	 * @return array|null
	 */
	public static function parseDaysOfWeek($daysOfWeek)
	{
		if($daysOfWeek == '')
		{
			return [];
		}

		$result = [];
		$days = explode(",", $daysOfWeek);
		foreach($days as $day)
		{
			$day = trim($day);
			$found = [];
			if(
				preg_match("/^(\d)$/", $day, $found)
				&& $found[1] >= 1
				&& $found[1] <= 7
			)
			{
				$result[]=intval($found[1]);
			}
			else
			{
				return [];
			}
		}

		return $result;
	}

	/**
	 * Parse months of year.
	 *
	 * @param string $monthsOfYear Months of year.
	 * @return array|null
	 */
	public static function parseMonthsOfYear($monthsOfYear)
	{
		if($monthsOfYear == '')
		{
			return [];
		}

		$result = [];
		$months = explode(",", $monthsOfYear);
		foreach($months as $month)
		{
			$month = trim($month);
			$found = [];
			if(
				preg_match("/^(\d{1,2})$/", $month, $found)
				&& $found[1] >= 1
				&& $found[1] <= 12
			)
			{
				$result[]=intval($found[1]);
			}
			else
			{
				return [];
			}
		}

		return $result;
	}

	/**
	 * Parse times of day.
	 *
	 * @param string $time Time.
	 * @return array|null
	 */
	public static function parseTimesOfDay($time)
	{
		if($time == '')
		{
			return null;
		}

		$time = trim($time);
		$found = [];
		if(
			preg_match("/^(\d{1,2}):(\d{1,2})$/", $time, $found)
			&& $found[1] <= 23
			&& $found[2] <= 59
		)
		{
			return [$found[1], $found[2]];
		}
		else
		{
			return null;
		}
	}

	/**
	 * Get time list.
	 *
	 * @return array
	 */
	public static function getTimeList()
	{
		$list = [];
		$timesOfDayHours = ['00', '30'];
		for ($hour = 0; $hour < 24; $hour++)
		{
			$hourPrint = str_pad($hour, 2, "0", STR_PAD_LEFT);
			foreach ($timesOfDayHours as $timePartHour)
			{
				$list[] = $hourPrint . ":" . $timePartHour;
			}
		}

		return $list;
	}
}