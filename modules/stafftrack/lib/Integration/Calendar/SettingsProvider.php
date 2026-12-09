<?php

namespace Bitrix\Stafftrack\Integration\Calendar;

use Bitrix\Main;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\StaffTrack\Trait\Singleton;

class SettingsProvider
{
	use Singleton;

	private const ISO_WEEK_DAY_BY_CODE = [
		'MO' => 1,
		'TU' => 2,
		'WE' => 3,
		'TH' => 4,
		'FR' => 5,
		'SA' => 6,
		'SU' => 7,
	];
	private const MONDAY = 1;

	/**
	 * @return array|int[]
	 * @throws LoaderException
	 */
	public function getSettings(): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		$calendarSettings = \CCalendar::GetSettings();
		$weekStart = $calendarSettings['week_start'] ?? '';

		return [
			'firstWeekday' => \CCalendar::IndByWeekDay($weekStart) + 1,
		];
	}

	/**
	 * Returns the ISO number of the first day of the week of the portal: Monday is 1, Sunday is 7.
	 * Without the calendar, or with an empty or unknown week start, the week starts on Monday.
	 *
	 * @return int
	 * @throws LoaderException
	 */
	public function getFirstIsoWeekDay(): int
	{
		return self::toIsoWeekDay($this->findWeekStart());
	}

	/**
	 * Returns the ISO number of a day code of the calendar (MO ... SU); Monday for null, an empty or unknown code.
	 *
	 * @param string|null $code
	 * @return int
	 */
	public static function toIsoWeekDay(?string $code): int
	{
		return self::ISO_WEEK_DAY_BY_CODE[$code ?? ''] ?? self::MONDAY;
	}

	/**
	 * Reads the option of the calendar directly: the full settings of the calendar may write a missing forum.
	 *
	 * @return string|null The week start of the calendar (the site value, then the portal one, MO by default),
	 *     null without the calendar.
	 * @throws LoaderException
	 */
	protected function findWeekStart(): ?string
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		return Main\Config\Option::get('calendar', 'week_start', 'MO');
	}

	/**
	 * @return array
	 * @throws LoaderException
	 */
	public function getWeekHolidays(): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		$calendarSettings = \CCalendar::GetSettings();
		$weekHolidays = [];
		foreach ($calendarSettings['week_holidays'] as $weekHoliday)
		{
			$weekHolidays[] = \CCalendar::IndByWeekDay($weekHoliday);
		}

		return $weekHolidays;
	}

	/**
	 * @return array
	 * @throws LoaderException
	 */
	public function getYearHolidays(): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		$calendarSettings = \CCalendar::GetSettings();

		return explode(',', $calendarSettings['year_holidays']);
	}

	/**
	 * @return bool
	 * @throws Main\LoaderException
	 */
	private function isAvailable(): bool
	{
		return Loader::includeModule('calendar');
	}
}
