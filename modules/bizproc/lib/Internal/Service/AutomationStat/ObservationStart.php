<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AutomationStat;

use Bitrix\Bizproc\Internal\Service\StartStat\PortalDate;
use Bitrix\Main\Config\Option;
use Bitrix\Main\ObjectException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

/**
 * The portal day the automation statistics is counted from, and the window of the metric measured
 * against it. A sum over days the portal was not yet counting would be a number lower than the truth
 * and indistinguishable from one, so the metric of runs is readable only while the whole window lies
 * inside the observation.
 *
 * The mark is written by the installation alone - install/migrations/tables.php and its mirror in
 * dev/updates/current/updater.php - and exactly once in the life of a portal: rewritten by a later
 * update it would keep pushing its own boundary forward and the window would never be covered. Those
 * two places repeat the name of the option and the calculation of the portal day as literals, because
 * migrations do not load classes of the module.
 *
 * An absent mark means the observation never started, which is an uncovered window and not an error:
 * that is the state of a portal between the update of the files and the update of the database.
 */
final class ObservationStart
{
	/**
	 * Width of the window of the metric in portal days, the current day included. The coverage of the
	 * observation and the bounds the buckets are summed over are taken from here alike - measured apart
	 * they would answer about windows of different width.
	 */
	public const WINDOW_DAYS = 7;

	private const MODULE_ID = 'bizproc';
	private const OPTION = 'automation_stat_observation_start';

	/**
	 * The window the runs are summed over: WINDOW_DAYS portal days ending on the portal day of the
	 * control moment, both bounds included.
	 *
	 * @return array{from: Date, to: Date}
	 */
	public static function window(DateTime $now): array
	{
		$to = PortalDate::of($now);
		$from = PortalDate::of($now)->add('-' . (self::WINDOW_DAYS - 1) . ' days');

		return ['from' => $from, 'to' => $to];
	}

	/**
	 * @return Date|null The day the observation started on, null when it never started. A stored value
	 * that cannot be read as a day is treated as an absent mark: the metric goes empty instead of
	 * summing over a boundary nobody knows.
	 */
	public static function getDate(): ?Date
	{
		$stored = trim((string)Option::get(self::MODULE_ID, self::OPTION, ''));
		if ($stored === '')
		{
			return null;
		}

		try
		{
			return new Date($stored, 'Y-m-d');
		}
		catch (ObjectException)
		{
			return null;
		}
	}

	/**
	 * Whether every day of the window has been observed: the observation must have started no later
	 * than the earliest day of the window. The days are compared as they are written, so no time of
	 * day and no zone of a viewer reaches the comparison.
	 */
	public static function isWindowCovered(DateTime $now): bool
	{
		$startedOn = self::getDate();
		if ($startedOn === null)
		{
			return false;
		}

		return $startedOn->format('Y-m-d') <= self::window($now)['from']->format('Y-m-d');
	}
}
