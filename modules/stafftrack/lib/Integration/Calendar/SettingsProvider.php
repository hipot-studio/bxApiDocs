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
		$calendarSettings = $this->findCalendarSettings();
		if ($calendarSettings === null)
		{
			return [];
		}

		$weekHolidays = [];
		foreach ($calendarSettings['week_holidays'] ?? [] as $weekHoliday)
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
		$calendarSettings = $this->findCalendarSettings();
		if ($calendarSettings === null)
		{
			return [];
		}

		return explode(',', (string)($calendarSettings['year_holidays'] ?? ''));
	}

	/**
	 * @return string[]
	 * @throws LoaderException
	 */
	public function getYearWorkdays(): array
	{
		$calendarSettings = $this->findCalendarSettings();
		if ($calendarSettings === null || !isset($calendarSettings['year_workdays']))
		{
			return [];
		}

		return explode(',', (string)$calendarSettings['year_workdays']);
	}

	/**
	 * @return array{weekDaysOff: int[], holidays: string[], workdays: string[]}
	 * @throws LoaderException
	 */
	public function getWorkCalendar(): array
	{
		return [
			'weekDaysOff' => array_values(array_unique(array_map('intval', $this->getWeekHolidays()))),
			'holidays' => self::normalizeYearDays($this->getYearHolidays()),
			'workdays' => self::normalizeYearDays($this->getYearWorkdays()),
		];
	}

	/**
	 * @param array $days
	 * @return string[]
	 */
	public static function normalizeYearDays(array $days): array
	{
		$normalized = [];
		foreach ($days as $day)
		{
			if (!preg_match('/^\s*(\d{1,2})\.(\d{1,2})\s*$/', (string)$day, $matches))
			{
				continue;
			}

			$dayOfMonth = (int)$matches[1];
			$month = (int)$matches[2];
			if ($dayOfMonth < 1 || $dayOfMonth > 31 || $month < 1 || $month > 12)
			{
				continue;
			}

			$normalized[] = sprintf('%d.%02d', $dayOfMonth, $month);
		}

		return array_values(array_unique($normalized));
	}

	/**
	 * @return array|null
	 * @throws LoaderException
	 */
	protected function findCalendarSettings(): ?array
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		return [
			'week_holidays' => array_filter(
				explode('|', Main\Config\Option::get('calendar', 'week_holidays', 'SA|SU')),
			),
			'year_holidays' => $this->readYearDaysOption('year_holidays', 'EC_YEAR_HOLIDAYS_DEFAULT'),
			'year_workdays' => $this->readYearDaysOption('year_workdays', 'EC_YEAR_WORKDAYS_DEFAULT'),
		];
	}

	private function readYearDaysOption(string $name, string $defaultMessageCode): string
	{
		$value = Main\Config\Option::getRealValue('calendar', $name)
			?? Main\Config\Option::getRealValue('calendar', $name, '');
		if ($value !== null)
		{
			return (string)$value;
		}

		$calendarClassFile = Loader::getLocal('modules/calendar/classes/general/calendar.php');
		if (is_string($calendarClassFile))
		{
			Main\Localization\Loc::loadLanguageFile($calendarClassFile);
		}

		return (string)Main\Localization\Loc::getMessage($defaultMessageCode);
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
