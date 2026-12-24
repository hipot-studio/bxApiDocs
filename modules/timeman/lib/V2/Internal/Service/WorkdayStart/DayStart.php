<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Service\WorkdayStart;

/**
 * The start of the user's day as the time of day, without any lead, and the source it comes from.
 */
final class DayStart
{
	public const BASIS_HISTORY = 'history';
	public const BASIS_SCHEDULE = 'schedule';
	public const BASIS_DATA_COLLECTION = 'dataCollection';
	public const BASIS_DEFAULT = 'default';

	/**
	 * @param string $basis one of BASIS_*
	 * @param int $secondsOfDay the wall-clock time of day in seconds (H * 3600 + M * 60 + S)
	 */
	public function __construct(
		public readonly string $basis,
		public readonly int $secondsOfDay,
	)
	{
	}
}
