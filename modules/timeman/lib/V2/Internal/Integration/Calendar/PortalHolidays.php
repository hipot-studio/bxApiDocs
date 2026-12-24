<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Integration\Calendar;

use Bitrix\Calendar\Public\Dto\PortalSetting\MonthDay;
use Bitrix\Calendar\Public\Dto\PortalSetting\PortalSettingsDto;
use Bitrix\Calendar\Public\Dto\PortalSetting\Weekday;
use Bitrix\Calendar\Public\Mapper\PortalSettingsDtoMapper;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

/**
 * Weekly and annual holidays of the portal from the settings of the calendar module, read once per hit. A day of
 * a weekly holiday is a working one when a working day is transferred to its date; an annual holiday is a holiday on
 * any day of the week. Without the calendar module, or with holidays the calendar does not take, the portal has no
 * holidays.
 *
 * The holidays are read from the options of the calendar with its defaults and typed by its public mapper: the full
 * settings of the calendar would write the forum of its comments on every read where the portal has none.
 */
class PortalHolidays
{
	// Codes of the calendar weekdays by the ISO day of the week. Not the enum cases themselves: a constant
	// holding them would load the calendar classes along with this class, even without the module.
	private const WEEKDAY_CODES = [1 => 'MO', 2 => 'TU', 3 => 'WE', 4 => 'TH', 5 => 'FR', 6 => 'SA', 7 => 'SU'];

	private const CALENDAR_MODULE = 'calendar';
	private const CALENDAR_LANG_FILE = 'modules/calendar/classes/general/calendar.php';

	// The settings the holidays do not depend on: the mapper of the calendar asks for them all.
	private const UNUSED_SETTINGS = [
		'work_time_start' => '9',
		'work_time_end' => '19',
		'week_start' => 'MO',
		'user_name_template' => '',
	];

	private bool $isLoaded = false;
	private ?PortalSettingsDto $settings = null;

	/**
	 * @param \DateTimeImmutable $day a moment of the local day, in the zone the day is local to
	 */
	public function isHoliday(\DateTimeImmutable $day): bool
	{
		$settings = $this->getSettings();
		if ($settings === null)
		{
			return false;
		}

		$monthDay = new MonthDay((int)$day->format('j'), (int)$day->format('n'));
		if ($settings->yearHolidays->contains($monthDay))
		{
			return true;
		}

		return
			$settings->weekHolidays->contains(Weekday::from(self::WEEKDAY_CODES[(int)$day->format('N')]))
			&& !$settings->yearWorkdays->contains($monthDay)
		;
	}

	protected function isCalendarAvailable(): bool
	{
		return Loader::includeModule(self::CALENDAR_MODULE) && class_exists(PortalSettingsDtoMapper::class);
	}

	/**
	 * @throws \InvalidArgumentException holidays of the calendar its mapper does not take
	 */
	protected function loadSettings(): PortalSettingsDto
	{
		return (new PortalSettingsDtoMapper())->convertFromLegacyValues([
			...self::UNUSED_SETTINGS,
			'week_holidays' => array_filter(explode('|', Option::get(self::CALENDAR_MODULE, 'week_holidays', 'SA|SU'))),
			'year_holidays' => $this->readYearDays('year_holidays', 'EC_YEAR_HOLIDAYS_DEFAULT'),
			'year_workdays' => $this->readYearDays('year_workdays', 'EC_YEAR_WORKDAYS_DEFAULT'),
		]);
	}

	protected function logFailure(\Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}

	private function getSettings(): ?PortalSettingsDto
	{
		if (!$this->isLoaded)
		{
			$this->isLoaded = true;
			$this->settings = $this->isCalendarAvailable() ? $this->loadSettingsOrNone() : null;
		}

		return $this->settings;
	}

	/**
	 * Holidays the calendar does not take are no holidays: the days of the portal stay working ones.
	 */
	private function loadSettingsOrNone(): ?PortalSettingsDto
	{
		try
		{
			return $this->loadSettings();
		}
		catch (\InvalidArgumentException $exception)
		{
			$this->logFailure($exception);

			return null;
		}
	}

	/**
	 * The annual days of the option of the site or of the portal, and without either the default of the calendar in
	 * the language of the hit, the way the calendar reads them.
	 */
	private function readYearDays(string $name, string $defaultMessageCode): string
	{
		$value = Option::getRealValue(self::CALENDAR_MODULE, $name)
			?? Option::getRealValue(self::CALENDAR_MODULE, $name, '')
		;
		if ($value !== null)
		{
			return (string)$value;
		}

		$calendarLangFile = Loader::getLocal(self::CALENDAR_LANG_FILE);
		if (is_string($calendarLangFile))
		{
			Loc::loadLanguageFile($calendarLangFile);
		}

		return (string)Loc::getMessage($defaultMessageCode);
	}
}
