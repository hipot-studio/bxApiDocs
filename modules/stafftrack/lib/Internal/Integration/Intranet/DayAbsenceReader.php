<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Intranet;

use Bitrix\Intranet\Public\Provider\User\AbsenceProvider;
use Bitrix\Intranet\UserAbsence;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Entity\EntityCollection;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\Date;

/**
 * Whether an employee is absent on a day, by an absence of any type, asked of the intranet by its public provider. The
 * day is a calendar date: an absence is kept in dates and has no zone of its own, so the read goes with the zones of
 * the request switched off, as {@see AbsenceBatchService} reads them.
 *
 * The answer has three values and the third is the point of it. A portal without a schedule of absences - no intranet,
 * the absences switched off among its tools or without their information block - has nobody absent; a schedule that
 * failed to answer leaves the day unknown, and the caller decides what an unknown day means for it.
 */
class DayAbsenceReader
{
	private ToolAvailabilityService $tools;

	public function __construct(?ToolAvailabilityService $tools = null)
	{
		$this->tools = $tools ?? ServiceLocator::getInstance()->get(ToolAvailabilityService::class);
	}

	/**
	 * @return bool|null whether the employee has an absence on the day, null when it could not be read
	 */
	public function hasAbsence(int $userId, Date $day): ?bool
	{
		try
		{
			if (!$this->hasAbsenceSchedule())
			{
				return false;
			}

			$absences = self::withoutTimeZones(fn (): ?EntityCollection => $this->readAbsencesOfTheDay($userId, $day));
		}
		catch (\Throwable)
		{
			return null;
		}

		return $absences === null ? null : !$absences->isEmpty();
	}

	/**
	 * The portal keeps a schedule of absences to ask: the intranet is there, its absences are switched on and have
	 * their information block.
	 */
	protected function hasAbsenceSchedule(): bool
	{
		return Loader::includeModule('intranet')
			&& $this->tools->isToolAvailable('absence')
			&& (int)UserAbsence::getIblockId() > 0
		;
	}

	protected function readAbsencesOfTheDay(int $userId, Date $day): ?EntityCollection
	{
		return (new AbsenceProvider())->getUserAbsencesByDay($userId, $day);
	}

	private static function withoutTimeZones(callable $read): mixed
	{
		$zonesWereOn = \CTimeZone::Enabled();
		if ($zonesWereOn)
		{
			\CTimeZone::Disable();
		}

		try
		{
			return $read();
		}
		finally
		{
			if ($zonesWereOn)
			{
				\CTimeZone::Enable();
			}
		}
	}
}
