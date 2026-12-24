<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage sender
 * @copyright 2001-2012 Bitrix
 */
namespace Bitrix\Sender\Internals;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

Loc::loadMessages(__FILE__);

/**
 * Class PrettyDate
 * @package Bitrix\Sender\Internals
 */
class PrettyDate
{
	/**
	 * Get datetime format.
	 *
	 * @return string
	 */
	public static function getDateTimeFormat()
	{
		$isAmPm = IsAmPmMode(true);
		switch ($isAmPm)
		{
			case AM_PM_LOWER:
				return Loc::getMessage('SENDER_PRETTY_DATE_FORMAT_DATETIME_PM_LOWER');

			case AM_PM_UPPER:
				return Loc::getMessage('SENDER_PRETTY_DATE_FORMAT_DATETIME_PM_UPPER');
		}

		return Loc::getMessage('SENDER_PRETTY_DATE_FORMAT_DATETIME');
	}

	/**
	 * Get date format.
	 *
	 * @return string
	 */
	public static function getDateFormat()
	{
		return Loc::getMessage('SENDER_PRETTY_DATE_FORMAT_DATE');
	}

	/**
	 * Format datetime.
	 *
	 * @param DateTime|null $date Date.
	 * @return string
	 */
	public static function formatDateTime(DateTime $date = null)
	{
		$date = $date ?: new DateTime();
		return \FormatDate(self::getDateTimeFormat(), MakeTimeStamp($date));
	}

	/**
	 * Format sending time on the user clock, relative to now ("5 minutes ago", "today, 10:15").
	 *
	 * @param DateTime $date Sending time.
	 * @param int|null $now Current timestamp, the current time if not set.
	 * @return string
	 */
	public static function formatSentDateTime(DateTime $date, ?int $now = null): string
	{
		global $DB;

		$sent = $date->getTimestamp();
		$now ??= time();

		if ($now >= $sent && $now - $sent < 3600)
		{
			return \FormatDate($now - $sent < 60 ? 'sago' : 'iago', $sent, $now);
		}

		$sentLocal = self::getLocalClockTimestamp($date);
		$nowLocal = self::getLocalClockTimestamp(DateTime::createFromTimestamp($now));
		$ampm = IsAmPmMode(true);
		$timeFormat = ($ampm === AM_PM_LOWER ? 'g:i a' : ($ampm === AM_PM_UPPER ? 'g:i A' : 'H:i'));
		$fullFormat = preg_replace('/:s/', '', $DB::DateFormatToPHP(\CSite::GetDateFormat('FULL')));
		$calendarFormats = $sent > $now
			? ['tomorrow' => 'tomorrow, ' . $timeFormat]
			: ['today' => 'today, ' . $timeFormat, 'yesterday' => 'yesterday, ' . $timeFormat]
		;
		$calendarFormats[''] = $fullFormat;

		// FormatDate uses the PHP timezone. The local clock timestamps must be read without a second DST adjustment.
		$serverTimeZone = date_default_timezone_get();
		date_default_timezone_set('UTC');
		try
		{
			return \FormatDate($calendarFormats, $sentLocal, $nowLocal);
		}
		finally
		{
			date_default_timezone_set($serverTimeZone);
		}
	}

	private static function getLocalClockTimestamp(DateTime $date): int
	{
		$date = (clone $date)->setDefaultTimeZone();

		return $date->getTimestamp() + $date->getOffset() + \CTimeZone::GetOffset(null, false, $date);
	}

	/**
	 * Format date.
	 *
	 * @param Date|null $date Date.
	 * @return string
	 */
	public static function formatDate(Date $date = null)
	{
		$date = $date ?: new Date();
		return \FormatDate(self::getDateFormat(), DateTime::createFromTimestamp(MakeTimeStamp($date)));
	}
}
